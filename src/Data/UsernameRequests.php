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

class UsernameRequests extends Type
{
    public static function piiFields(): array
    {
        // Not `reason`: consumers match on the key alone, and other models have one that isn't personal.
        return ['requested_username'];
    }

    public function export(): ?array
    {
        $requests = $this->user->nameChangeRequests()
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

        return ['fof-username-request/requests.json' => $this->encodeForExport($requests->all())];
    }

    public function anonymize(): void
    {
        // GDPR 1.x erases without a lock or transaction, and marks the account as anonymized last. Marking it first makes
        // new requests and approvals fail from here on; refreshing picks up a name approved just before.
        $this->user->newQuery()->whereKey($this->user->id)->update(['anonymized' => true]);
        $this->delete();
        $this->user->refresh();
    }

    public function delete(): void
    {
        $this->user->nameChangeRequests()->delete();
    }
}
