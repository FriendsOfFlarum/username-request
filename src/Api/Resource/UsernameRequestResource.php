<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\UserRequest\Api\Resource;

use Carbon\Carbon;
use Flarum\Api\Context as FlarumContext;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Foundation\ValidationException;
use Flarum\Notification\NotificationSyncer;
use Flarum\User\Exception\NotAuthenticatedException;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Flarum\User\UserRepository;
use Flarum\User\UserValidator;
use FoF\UserRequest\Notification\RequestApprovedBlueprint;
use FoF\UserRequest\Notification\RequestRejectedBlueprint;
use FoF\UserRequest\UsernameRequest;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Exception\ResourceNotFoundException;

class UsernameRequestResource extends AbstractDatabaseResource
{
    public function __construct(
        protected UserValidator $validator,
        protected UserRepository $users,
        protected NotificationSyncer $notifications,
        protected Dispatcher $events,
        protected TranslatorInterface $translator
    ) {
    }

    public function type(): string
    {
        return 'username-requests';
    }

    public function model(): string
    {
        return UsernameRequest::class;
    }

    /**
     * Moderators can reach their own decided requests outside the queue, so they can read and dismiss the outcome.
     *
     * @param Builder<\Illuminate\Database\Eloquent\Model> $query
     * @param FlarumContext                                $context
     */
    public function scope(Builder $query, Context $context): void
    {
        $actor = $context->getActor();
        $canModerate = $actor->can('user.viewUsernameRequests');

        if ($canModerate && $context->listing(self::class)) {
            $query->where('status', 'Sent');

            return;
        }

        $query->where(function (Builder $query) use ($actor, $canModerate) {
            $query->where('user_id', $actor->id);

            if ($canModerate) {
                $query->orWhere('status', 'Sent');
            }
        });
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can('user.viewUsernameRequests')
                ->paginate(20, 50)
                ->defaultInclude(['user'])
                ->defaultSort('-createdAt')
                ->eagerLoad(['user']),
            Endpoint\Create::make()
                ->authenticated()
                ->can(fn (FlarumContext $context) => $this->isNicknameRequest($context) ? 'user.requestNickname' : 'user.requestUsername')
                ->defaultInclude(['user']),
            Endpoint\Update::make()
                ->authenticated()
                ->visible(fn (UsernameRequest $request, FlarumContext $context) => $request->status === 'Sent' && $context->getActor()->can('user.viewUsernameRequests')),
            Endpoint\Delete::make()
                ->authenticated()
                ->visible(
                    fn (UsernameRequest $request, FlarumContext $context) => $context->getActor()->can('user.processUsernameRequests') ||
                    $request->user_id === $context->getActor()->id
                ),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('requestedUsername')
                ->property('requested_username')
                ->requiredOnCreate()
                ->writable()
                ->set(function (UsernameRequest $usernameRequest, ?string $username, FlarumContext $context) {
                    $actor = $context->getActor();
                    $forNickname = $this->isNicknameRequest($context);

                    $attr = $forNickname ? 'nickname' : 'username';

                    // Setting nickname to username by making nickname null so
                    // it falls back to username.
                    if ($forNickname && $username === $actor->username) {
                        $username = null;
                    }

                    // Allow for simply changing the case of a username, ie `user1` to `User1`
                    // The UserValidator will respond by saying `this username has already been taken`, so we bypass if the username is the same
                    if (Str::lower($actor->username) !== Str::lower((string) $username)) {
                        $this->validator->assertValid([$attr => $username]);
                    }

                    $usernameRequest->requested_username = $username;
                }),

            Schema\Str::make('status')
                ->writableOnUpdate()
                ->rule('filled')
                ->in(['Approved', 'Rejected']),

            Schema\Str::make('reason')
                ->nullable()
                ->writableOnUpdate(),

            Schema\Boolean::make('forNickname')
                ->property('for_nickname')
                ->writable(fn () => true)
                ->set(function (UsernameRequest $usernameRequest, bool $forNickname, FlarumContext $context) {
                    $usernameRequest->for_nickname = $forNickname;
                }),

            Schema\DateTime::make('createdAt')
                ->property('created_at'),

            Schema\Relationship\ToOne::make('user')
                ->type('users')
                ->includable()
                ->inverse('nameChangeRequests'),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('createdAt')
                ->column('created_at'),
        ];
    }

    /**
     * Return existing or new model for this user+type so setValues runs on the correct model.
     * The Create endpoint calls newModel before setValues - we must return our firstOrNew
     * model here, not in creating(), otherwise the populated model would be discarded.
     *
     * @param FlarumContext $context
     */
    public function newModel(Context $context): object
    {
        $actor = $context->getActor();

        // Password check and firstOrNew only for Create; Index/Update/Delete use newModel() for query building
        if (!$context->creating(self::class)) {
            return parent::newModel($context);
        }

        if ($actor->loginProviders()->count() === 0) {
            $password = $context->body()['meta']['password'] ?? null;
            if (!is_string($password) || !$actor->checkPassword($password)) {
                throw new NotAuthenticatedException();
            }
        }

        $forNickname = $this->isNicknameRequest($context);

        // Find or create username request for this user and type
        $model = UsernameRequest::firstOrNew([
            'user_id'      => $actor->id,
            'for_nickname' => $forNickname,
        ]);

        $model->user_id = $actor->id;
        $model->status = 'Sent';
        $model->reason = null;
        $model->created_at = Carbon::now();

        return $model;
    }

    /**
     * Context::body() falls back to the raw body when a non-JSON content type leaves the parsed body empty,
     * and the saved attributes come from it, so the checks must read it too.
     *
     * @param FlarumContext $context
     */
    protected function isNicknameRequest(Context $context): bool
    {
        return (bool) ($context->body()['data']['attributes']['forNickname'] ?? false);
    }

    /**
     * The account may have been anonymized since the actor was loaded.
     *
     * @param UsernameRequest $model
     * @param FlarumContext   $context
     */
    public function create(object $model, Context $context): object
    {
        return $model->getConnection()->transaction(function () use ($model, $context) {
            if (User::query()->lockForUpdate()->findOrFail($model->user_id)->getAttribute('anonymized')) {
                throw new PermissionDeniedException();
            }

            return parent::create($model, $context);
        });
    }

    /**
     * The account may be anonymized, or the request changed, after the endpoint loaded it. The user is locked before
     * the request, as flarum/gdpr's erasure does, so the two can't deadlock.
     *
     * @param UsernameRequest $model
     * @param FlarumContext   $context
     */
    public function update(object $model, Context $context): object
    {
        $user = $model->getConnection()->transaction(function () use ($model, $context) {
            $user = User::query()->lockForUpdate()->find($model->user_id);
            $current = UsernameRequest::query()->lockForUpdate()->find($model->id);

            if (!$user
                || $current?->status !== 'Sent'
                || $current->requested_username !== $model->getOriginal('requested_username')
                || (bool) $current->for_nickname !== (bool) $model->getOriginal('for_nickname')
            ) {
                throw new ResourceNotFoundException($this->type(), (string) $model->id);
            }

            if ($model->status === 'Approved') {
                $this->applyName($user, $model);
            }

            parent::update($model, $context);

            return $user;
        });

        $this->dispatchEventsFor($user, $context->getActor());

        return $model;
    }

    protected function applyName(User $user, UsernameRequest $request): void
    {
        if ($user->getAttribute('anonymized')) {
            throw new ValidationException([
                'status' => $this->translator->trans('fof-username-request.api.account_anonymized'),
            ]);
        }

        $attr = $request->for_nickname ? 'nickname' : 'username';

        // Allow for simply changing the case of a username, ie `user1` to `User1`
        // The UserValidator will respond by saying `this username has already been taken`, so we bypass if the username is the same
        if (Str::lower($user->username) !== Str::lower((string) $request->requested_username)) {
            $this->validator->assertValid([$attr => $request->requested_username]);
        }

        if ($request->for_nickname) {
            $user->setAttribute('nickname', $request->requested_username);
        } else {
            $usernameHistory = json_decode($user->username_history ?? '[]', true) ?: [];

            array_push($usernameHistory, [$user->username => time()]);
            $user->username_history = json_encode($usernameHistory);
            $user->rename((string) $request->requested_username);
        }

        $user->save();
    }

    /**
     * Send notifications after the model has been persisted.
     *
     * @param FlarumContext $context
     */
    public function updated(object $model, Context $context): ?object
    {
        /** @var UsernameRequest $model */
        $actor = $context->getActor();
        $user = $this->users->findOrFail($model->user_id);

        if ($model->status === 'Approved') {
            $this->notifications->sync(new RequestApprovedBlueprint($model, $actor), [$user]);
        } elseif ($model->status === 'Rejected') {
            $this->notifications->sync(new RequestRejectedBlueprint($model, $actor), [$user]);
        }

        return $model;
    }
}
