<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        // flarum/gdpr adds this column.
        if (!$schema->hasColumn('users', 'anonymized')) {
            return;
        }

        $db = $schema->getConnection();

        $db->table('username_requests')
            ->whereIn('user_id', $db->table('users')->select('id')->where('anonymized', true))
            ->delete();

        $db->table('users')
            ->where('anonymized', true)
            ->whereNotNull('username_history')
            ->update(['username_history' => null]);
    },
    'down' => function (Builder $schema) {
    },
];
