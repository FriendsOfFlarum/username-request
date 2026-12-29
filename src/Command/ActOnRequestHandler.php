<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\UserRequest\Command;

use Flarum\Foundation\ValidationException;
use Flarum\Notification\NotificationSyncer;
use Flarum\User\Event\Renamed;
use Flarum\User\User;
use Flarum\User\UserRepository;
use Flarum\User\UserValidator;
use FoF\UserRequest\Notification\RequestApprovedBlueprint;
use FoF\UserRequest\Notification\RequestRejectedBlueprint;
use FoF\UserRequest\UsernameRequest;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use Symfony\Contracts\Translation\TranslatorInterface;

class ActOnRequestHandler
{
    /**
     * @var UserValidator
     */
    protected $validator;

    /**
     * @var UserRepository
     */
    protected $users;

    /**
     * @var NotificationSyncer
     */
    protected $notificatons;

    /**
     * @var Dispatcher
     */
    protected $events;

    /**
     * @var TranslatorInterface
     */
    protected $translator;

    /**
     * CreateRequestHandler constructor.
     *
     * @param UserValidator $validator
     */
    public function __construct(UserValidator $validator, UserRepository $users, NotificationSyncer $notifications, Dispatcher $events, TranslatorInterface $translator)
    {
        $this->validator = $validator;
        $this->users = $users;
        $this->notificatons = $notifications;
        $this->events = $events;
        $this->translator = $translator;
    }

    /**
     * @param ActOnRequest $command
     *
     * @throws \Flarum\User\Exception\PermissionDeniedException
     * @throws \Illuminate\Validation\ValidationException
     *
     * @return mixed
     */
    public function handle(ActOnRequest $command)
    {
        $actor = $command->actor;
        $data = $command->data;

        $usernameRequest = UsernameRequest::findOrFail($command->requestId);
        $user = $this->users->findOrFail($usernameRequest->user_id);

        if (isset($data['attributes']['delete']) && $actor->id === $user->id) {
            return $usernameRequest->delete();
        }

        $actor->assertCan('user.viewUsernameRequests');

        $oldUsername = null;

        // The account may have been anonymized since the moderator opened the request, so check and save under a lock.
        $usernameRequest->getConnection()->transaction(function () use ($data, &$usernameRequest, &$user, &$oldUsername) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $usernameRequest = UsernameRequest::query()->lockForUpdate()->findOrFail($usernameRequest->id);

            $usernameRequest->status = $data['attributes']['action'];

            if ($usernameRequest->status === 'Approved') {
                $oldUsername = $this->applyName($user, $usernameRequest);
            } else {
                $usernameRequest->reason = $data['attributes']['reason'];
            }

            $usernameRequest->save();
        });

        if ($oldUsername) {
            $this->events->dispatch(new Renamed($user, $oldUsername, $actor));
        }

        if ($usernameRequest->status === 'Approved') {
            $this->notificatons->sync(new RequestApprovedBlueprint($usernameRequest, $actor), [$user]);
        } else {
            $this->notificatons->sync(new RequestRejectedBlueprint($usernameRequest, $actor), [$user]);
        }

        return $usernameRequest;
    }

    /**
     * @throws \Illuminate\Validation\ValidationException
     *
     * @return string|null The old username, if it was changed.
     */
    protected function applyName(User $user, UsernameRequest $usernameRequest): ?string
    {
        if ($user->getAttribute('anonymized')) {
            throw new ValidationException([
                'status' => $this->translator->trans('fof-username-request.api.account_anonymized'),
            ]);
        }

        $attr = $usernameRequest->for_nickname ? 'nickname' : 'username';

        // Allow for simply changing the case of a username, ie `user1` to `User1`
        // The UserValidator will respond by saying `this username has already been taken`, so we bypass if the username is the same
        if (Str::lower($user->username) !== Str::lower((string) $usernameRequest->requested_username)) {
            $this->validator->assertValid([$attr => $usernameRequest->requested_username]);
        }

        $oldUsername = $user->username;

        if ($attr === 'username') {
            $usernameHistory = json_decode((string) $user->username_history, true) ?: [];

            array_push($usernameHistory, [$oldUsername => time()]);
            $user->username_history = json_encode($usernameHistory);
        }

        /** @phpstan-ignore-next-line */
        $user->$attr = $usernameRequest->requested_username;
        $user->save();

        return $attr === 'username' ? $oldUsername : null;
    }
}
