<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\UserRequest\Tests\integration\api;

use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\UserRequest\Tests\integration\ExtensionDepsTrait;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class UsernameHistoryTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use ExtensionDepsTrait;

    private const HISTORY = '[{"oldname":1700000000}]';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend((new Extend\Csrf())->exemptRoute('users.update'));

        $this->extensionDeps();

        $this->prepareDatabase([
            User::class => [
                array_merge($this->normalUser(), ['username_history' => self::HISTORY]),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'member', 'email' => 'member@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 2, 'group_id' => Group::MEMBER_ID],
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
                ['user_id' => 4, 'group_id' => Group::MEMBER_ID],
            ],
        ]);
    }

    #[Test]
    public function guests_see_history_by_default(): void
    {
        $this->assertSame([['oldname' => 1700000000]], $this->historyOf(2, null));
    }

    #[Test]
    public function history_is_hidden_without_the_view_permission(): void
    {
        $this->removeViewPermission();

        $this->assertArrayNotHasKey('usernameHistory', $this->attributesOf(2, null));
        $this->assertArrayNotHasKey('usernameHistory', $this->attributesOf(2, 4));
    }

    #[Test]
    public function users_always_see_their_own_history(): void
    {
        $this->removeViewPermission();

        $this->assertSame([['oldname' => 1700000000]], $this->historyOf(2, 2));
    }

    #[Test]
    public function moderator_with_permission_can_clear_history(): void
    {
        $this->allowModeratorsToClear();

        $response = $this->send($this->clear(2, 3, null));

        $this->assertResponseStatus($response, 200);
        $this->assertNull(User::find(2)->username_history);
    }

    #[Test]
    public function moderators_cannot_clear_history_by_default(): void
    {
        $response = $this->send($this->clear(2, 3, null));

        $this->assertResponseStatus($response, 403);
        $this->assertSame(self::HISTORY, User::find(2)->username_history);
    }

    #[Test]
    public function the_permission_gate_agrees_with_the_api(): void
    {
        $this->allowModeratorsToClear();
        $this->app();

        $moderator = User::find(3);

        $this->assertTrue($moderator->can('clearUsernameHistory', User::find(2)));
        $this->assertFalse($moderator->can('clearUsernameHistory', User::find(1)));
        $this->assertFalse($moderator->can('clearUsernameHistory', $moderator));
        $this->assertTrue(User::find(1)->can('clearUsernameHistory', User::find(1)));
    }

    #[Test]
    public function user_lists_leave_out_the_clear_capability(): void
    {
        $this->allowModeratorsToClear();
        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'searchUsers'],
            ],
        ]);

        $response = $this->send($this->request('GET', '/api/users', ['authenticatedAs' => 3]));

        $this->assertResponseStatus($response, 200);

        $users = json_decode((string) $response->getBody(), true)['data'];
        $this->assertNotEmpty($users);

        foreach ($users as $user) {
            $this->assertArrayNotHasKey('canClearUsernameHistory', $user['attributes']);
        }
    }

    #[Test]
    public function users_cannot_clear_their_own_history(): void
    {
        $response = $this->send($this->clear(2, 2, null));

        $this->assertResponseStatus($response, 403);
        $this->assertSame(self::HISTORY, User::find(2)->username_history);
    }

    #[Test]
    public function members_cannot_clear_another_users_history(): void
    {
        $response = $this->send($this->clear(2, 4, null));

        $this->assertResponseStatus($response, 403);
        $this->assertSame(self::HISTORY, User::find(2)->username_history);
    }

    #[Test]
    public function history_can_only_be_cleared_not_rewritten(): void
    {
        $this->allowModeratorsToClear();

        $response = $this->send($this->clear(2, 3, [['madeup' => 1600000000]]));

        $this->assertResponseStatus($response, 422);
        $this->assertSame(self::HISTORY, User::find(2)->username_history);
    }

    #[Test]
    public function each_user_tells_the_frontend_whether_the_actor_may_clear_their_history(): void
    {
        $this->allowModeratorsToClear();

        $this->assertTrue($this->attributesOf(2, 3)['canClearUsernameHistory']);
        $this->assertFalse($this->attributesOf(1, 3)['canClearUsernameHistory']);
        $this->assertFalse($this->attributesOf(3, 3)['canClearUsernameHistory']);
        $this->assertFalse($this->attributesOf(2, 4)['canClearUsernameHistory']);
        $this->assertTrue($this->attributesOf(1, 1)['canClearUsernameHistory']);
    }

    #[Test]
    public function history_can_be_cleared_with_an_empty_list(): void
    {
        $this->allowModeratorsToClear();

        $response = $this->send($this->clear(2, 3, []));

        $this->assertResponseStatus($response, 200);
        $this->assertNull(User::find(2)->username_history);
    }

    #[Test]
    public function guests_cannot_clear_history(): void
    {
        $response = $this->send($this->clear(2, null, null));

        $this->assertResponseStatus($response, 401);
        $this->assertSame(self::HISTORY, User::find(2)->username_history);
    }

    #[Test]
    public function moderator_cannot_clear_an_admins_history(): void
    {
        $this->allowModeratorsToClear();

        $this->setHistory(1);

        $response = $this->send($this->clear(1, 3, null));

        $this->assertResponseStatus($response, 403);
        $this->assertSame(self::HISTORY, User::find(1)->username_history);
    }

    #[Test]
    public function moderator_cannot_clear_their_own_history(): void
    {
        $this->allowModeratorsToClear();

        $this->setHistory(3);

        $response = $this->send($this->clear(3, 3, null));

        $this->assertResponseStatus($response, 403);
        $this->assertSame(self::HISTORY, User::find(3)->username_history);
    }

    #[Test]
    public function admin_can_clear_their_own_history(): void
    {
        $this->setHistory(1);

        $response = $this->send($this->clear(1, 1, null));

        $this->assertResponseStatus($response, 200);
        $this->assertNull(User::find(1)->username_history);
    }

    #[Test]
    public function approving_a_username_change_adds_to_the_existing_history(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 2, 'requested_username' => 'renamed', 'status' => 'Sent', 'for_nickname' => false, 'reason' => null, 'created_at' => '2026-01-01 00:00:00'],
            ],
        ]);

        $response = $this->send($this->request('PATCH', '/api/username-requests/10', [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['type' => 'username-requests', 'id' => '10', 'attributes' => ['status' => 'Approved']]],
        ]));

        $this->assertResponseStatus($response, 200);

        $history = $this->historyOf(2, 2);
        $this->assertCount(2, $history);
        $this->assertSame(['oldname' => 1700000000], $history[0]);
        $this->assertSame(['normal'], array_keys($history[1]));
    }

    private function allowModeratorsToClear(): void
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'user.clearUsernameHistory'],
            ],
        ]);
    }

    private function setHistory(int $userId): void
    {
        $this->app();
        User::query()->where('id', $userId)->update(['username_history' => self::HISTORY]);
    }

    private function removeViewPermission(): void
    {
        $this->app();
        $this->database()->table('group_permission')->where('permission', 'user.viewUsernameHistory')->delete();
    }

    private function historyOf(int $userId, ?int $actorId): ?array
    {
        return $this->attributesOf($userId, $actorId)['usernameHistory'] ?? null;
    }

    private function attributesOf(int $userId, ?int $actorId): array
    {
        $response = $this->send($this->request('GET', "/api/users/$userId", array_filter(['authenticatedAs' => $actorId])));

        $this->assertResponseStatus($response, 200);

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    private function clear(int $userId, ?int $actorId, ?array $value): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->request('PATCH', "/api/users/$userId", array_filter([
            'authenticatedAs' => $actorId,
            'json'            => [
                'data' => [
                    'type'       => 'users',
                    'id'         => (string) $userId,
                    'attributes' => ['usernameHistory' => $value],
                ],
            ],
        ]));
    }

    private function assertResponseStatus(ResponseInterface $response, int $expected): void
    {
        $this->assertSame($expected, $response->getStatusCode(), (string) $response->getBody());
    }
}
