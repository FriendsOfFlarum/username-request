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

class DeleteRequestHandler
{
    /**
     * @param DeleteRequest $command
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     *
     * @return mixed
     */
    public function handle(DeleteRequest $command)
    {
        $usernameRequest = $command->actor->nameChangeRequests()->findOrFail($command->requestId);

        $usernameRequest->delete();

        return $usernameRequest;
    }
}
