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

use Carbon\Carbon;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Flarum\User\UserValidator;
use FoF\UserRequest\UsernameRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class CreateRequestHandler
{
    /**
     * @var UserValidator
     */
    protected $validator;

    /**
     * CreateRequestHandler constructor.
     *
     * @param UserValidator $validator
     */
    public function __construct(UserValidator $validator)
    {
        $this->validator = $validator;
    }

    /**
     * @param CreateRequest $command
     *
     * @throws \Flarum\User\Exception\PermissionDeniedException
     * @throws \Illuminate\Validation\ValidationException'
     *
     * @return mixed
     */
    public function handle(CreateRequest $command)
    {
        $actor = $command->actor;

        $username = Arr::get($command->data, 'attributes.username');
        $forNickname = (bool) Arr::get($command->data, 'attributes.forNickname', false);

        $actor->assertCan($forNickname ? 'user.requestNickname' : 'user.requestUsername');

        $attr = $forNickname ? 'nickname' : 'username';

        // Setting nickname to username by making nickname null so
        // it falls back to username.
        if ($forNickname && $username === $actor->username) {
            $username = null;
        }

        // Allow for simply changing the case of a username, ie `user1` to `User1`
        // The UserValidator will respond by saying `this username has already been taken`, so we bypass if the username is the same
        if (Str::lower($actor->username) !== Str::lower($username)) {
            $this->validator->assertValid([$attr => $username]);
        }

        $usernameRequest = new UsernameRequest();
        $usernameRequest->user_id = $actor->id;
        $usernameRequest->requested_username = $username;
        $usernameRequest->for_nickname = $forNickname;
        $usernameRequest->status = 'Sent';
        $usernameRequest->created_at = Carbon::now();

        $usernameRequest->getConnection()->transaction(function () use ($actor, $usernameRequest) {
            // The account may have been anonymized since the actor was loaded.
            if (User::query()->lockForUpdate()->findOrFail($actor->id)->getAttribute('anonymized')) {
                throw new PermissionDeniedException();
            }

            // A new request replaces the previous one under a new ID, so that a decision always applies to the name the
            // moderator was shown. Deleted by key: a DELETE by user_id could deadlock two members' first requests.
            UsernameRequest::query()
                ->where('user_id', $actor->id)
                ->where('for_nickname', $usernameRequest->for_nickname)
                ->get()
                ->each
                ->delete();

            $usernameRequest->save();
        });

        return $usernameRequest;
    }
}
