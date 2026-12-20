<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\UserRequest\Access;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;

class UserPolicy extends AbstractPolicy
{
    public function clearUsernameHistory(User $actor, User $user): ?string
    {
        // Checked first so actors without the permission never load the target's groups.
        if (! $actor->hasPermission('user.clearUsernameHistory') || $actor->isAdmin()) {
            return null;
        }

        // Like core's credential edits, admins are off limits; and a moderator mustn't erase their own record.
        if ($actor->id === $user->id || $user->isAdmin()) {
            return $this->deny();
        }

        return null;
    }
}
