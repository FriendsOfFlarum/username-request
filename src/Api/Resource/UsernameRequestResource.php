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
use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Foundation\ValidationException;
use Flarum\Notification\NotificationSyncer;
use Flarum\User\Exception\NotAuthenticatedException;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Flarum\User\UserRepository;
use FoF\UserRequest\Notification\RequestApprovedBlueprint;
use FoF\UserRequest\Notification\RequestRejectedBlueprint;
use FoF\UserRequest\UsernameRequest;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Exception\ResourceNotFoundException;

class UsernameRequestResource extends AbstractDatabaseResource
{
    public function __construct(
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
                ->eagerLoad(['user.groups']),
            Endpoint\Create::make()
                ->authenticated()
                ->can(fn (FlarumContext $context) => $this->isNicknameRequest($context) ? 'user.requestNickname' : 'user.requestUsername')
                ->defaultInclude(['user']),
            Endpoint\Update::make()
                ->authenticated()
                ->visible(fn (UsernameRequest $request, FlarumContext $context) => $context->getActor()->can('user.viewUsernameRequests')),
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
                ->writableOnCreate()
                ->set(function (UsernameRequest $usernameRequest, ?string $username, FlarumContext $context) {
                    $actor = $context->getActor();
                    $forNickname = $this->isNicknameRequest($context);

                    $username = $this->resetsNickname($actor, $forNickname, $username) ? null : $username;

                    $userContext = $this->userContext($actor, $context);
                    $this->assertNameValid($this->nameField($forNickname, $userContext), $username, $userContext);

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
                ->writableOnCreate()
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
     * @param FlarumContext $context
     */
    public function newModel(Context $context): object
    {
        $actor = $context->getActor();

        // Password check and defaults only for Create; Index/Update/Delete use newModel() for query building
        if (!$context->creating(self::class)) {
            return parent::newModel($context);
        }

        if ($actor->loginProviders()->count() === 0) {
            $password = $context->body()['meta']['password'] ?? null;
            if (!is_string($password) || !$actor->checkPassword($password)) {
                throw new NotAuthenticatedException();
            }
        }

        $model = parent::newModel($context);
        $model->user_id = $actor->id;
        $model->for_nickname = $this->isNicknameRequest($context);
        $model->status = 'Sent';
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
     * A new request replaces the member's previous one of the same type under a new ID, so that a decision always
     * applies to the name the moderator was shown.
     *
     * @param UsernameRequest $model
     * @param FlarumContext   $context
     */
    public function create(object $model, Context $context): object
    {
        return $model->getConnection()->transaction(function () use ($model, $context) {
            // The account may have been anonymized since the actor was loaded.
            if (User::query()->lockForUpdate()->findOrFail($model->user_id)->getAttribute('anonymized')) {
                throw new PermissionDeniedException();
            }

            // Deleted by key: a DELETE by user_id locks the gap around it, so two members' first requests could deadlock.
            UsernameRequest::query()
                ->where('user_id', $model->user_id)
                ->where('for_nickname', $model->for_nickname)
                ->get()
                ->each
                ->delete();

            return parent::create($model, $context);
        });
    }

    /**
     * The account may be anonymized, or the request decided or replaced, after the endpoint loaded it. The user is
     * locked before the request, as flarum/gdpr's erasure does, so the two can't deadlock.
     *
     * @param UsernameRequest $model
     * @param FlarumContext   $context
     */
    public function update(object $model, Context $context): object
    {
        $user = $model->getConnection()->transaction(function () use ($model, $context) {
            $user = User::query()->lockForUpdate()->find($model->user_id);
            $current = UsernameRequest::query()->lockForUpdate()->find($model->id);

            if (!$user || $current?->status !== 'Sent') {
                throw new ResourceNotFoundException($this->type(), (string) $model->id);
            }

            if ($model->status === 'Approved') {
                $this->applyName($user, $model, $context);
            }

            parent::update($model, $context);

            return $user;
        });

        $this->dispatchEventsFor($user, $context->getActor());

        return $model;
    }

    /**
     * A nickname of null falls back to the username, so requesting the username as nickname resets it.
     */
    protected function resetsNickname(User $user, bool $forNickname, ?string $name): bool
    {
        return $forNickname && $name === $user->username;
    }

    /**
     * Requested names are validated and set by the user API's own fields, including what extensions add to them.
     */
    protected function userContext(User $user, FlarumContext $context): FlarumContext
    {
        /** @var UserResource $resource */
        $resource = $this->api->getResource(UserResource::class);

        return $context
            ->withCollection($resource)
            ->withResource($resource)
            ->withEndpoint(Endpoint\Update::make())
            ->withModel($user);
    }

    protected function nameField(bool $forNickname, FlarumContext $userContext): Schema\Str
    {
        /** @var UserResource $resource */
        $resource = $userContext->resource;
        $name = $forNickname ? 'nickname' : 'username';
        /** @var Schema\Str|null $field */
        $field = $userContext->fields($resource)[$name] ?? null;

        if (!$field) {
            throw new ValidationException([
                $name => $this->translator->trans('fof-username-request.api.nicknames_disabled'),
            ]);
        }

        return $field;
    }

    protected function assertNameValid(Schema\Str $field, ?string $name, FlarumContext $userContext): void
    {
        /** @var UserResource $resource */
        $resource = $userContext->resource;
        $rules = $field->getValidationRules($userContext)[$field->name];

        // Null resets a nickname; validation would skip the other rules for a blank name.
        if ($name !== null || !$field->nullable) {
            array_unshift($rules, 'required');
        }

        $resource->validationFactory()->make(
            [$field->name => $name],
            [$field->name => $rules],
            $field->getValidationMessages($userContext),
            $field->getValidationAttributes($userContext)
        )->validate();
    }

    protected function applyName(User $user, UsernameRequest $request, FlarumContext $context): void
    {
        if ($user->getAttribute('anonymized')) {
            throw new ValidationException([
                'status' => $this->translator->trans('fof-username-request.api.account_anonymized'),
            ]);
        }

        // The member may have been renamed since the request was made.
        if ($this->resetsNickname($user, $request->for_nickname, $request->requested_username)) {
            $request->requested_username = null;
        }

        $userContext = $this->userContext($user, $context);
        $field = $this->nameField($request->for_nickname, $userContext);
        $this->assertNameValid($field, $request->requested_username, $userContext);

        if (!$request->for_nickname) {
            $usernameHistory = json_decode($user->username_history ?? '[]', true) ?: [];

            array_push($usernameHistory, [$user->username => time()]);
            $user->username_history = json_encode($usernameHistory);
        }

        $field->setValue($user, $request->requested_username, $userContext);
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
