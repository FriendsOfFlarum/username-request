<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace FoF\UserRequest\Data;

use Flarum\Gdpr\Data\Type;
use FoF\UserRequest\UsernameRequest;

/**
 * A member's username and nickname requests, for flarum/gdpr.
 */
class UsernameRequests extends Type
{
    public static function piiFields(): array
    {
        // Not `reason`: consumers match on the key alone, and other models have one that isn't personal.
        return ['requested_username'];
    }

    public function export(): ?array
    {
        $requests = UsernameRequest::query()
            ->where('user_id', $this->user->id)
            ->orderBy('id')
            ->get()
            ->map(fn (UsernameRequest $request) => [
                'requested_username' => $request->requested_username,
                'for_nickname'       => (bool) $request->for_nickname,
                'status'             => $request->status,
                'reason'             => $request->reason,
                'created_at'         => $request->created_at,
            ]);

        if ($requests->isEmpty()) {
            return null;
        }

        return ['username-requests.json' => $this->encodeForExport($requests->all())];
    }

    public function anonymize(): void
    {
        $this->delete();

        // The erasure loaded the user without a lock. With the requests gone no more can be approved, so pick up any
        // name approved in the meantime: the user data type only clears the values it knows of.
        $this->user->refresh();
    }

    public function delete(): void
    {
        UsernameRequest::query()->where('user_id', $this->user->id)->delete();
    }
}
