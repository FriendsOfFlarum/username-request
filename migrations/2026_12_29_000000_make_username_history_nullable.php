<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    // Flarum 1 created the column as NOT NULL, and flarum/gdpr only clears columns that can hold null.
    'up' => function (Builder $schema) {
        $columns = array_column($schema->getColumns('users'), 'nullable', 'name');

        if ($columns['username_history']) {
            return;
        }

        $schema->table('users', function (Blueprint $table) {
            $table->binary('username_history')->nullable()->change();
        });
    },
    'down' => function (Builder $schema) {
    },
];
