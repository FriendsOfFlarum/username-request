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

        // The column can't hold null on Flarum 1.
        $db->table('users')
            ->where('anonymized', true)
            ->update(['username_history' => '']);
    },
    'down' => function (Builder $schema) {
    },
];
