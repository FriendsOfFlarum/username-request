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

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\UserRequest\Tests\integration\ExtensionDepsTrait;
use FoF\UserRequest\UsernameRequest;
use Psr\Http\Message\ResponseInterface;

class UsernameRequestTest extends TestCase
{
    use ExtensionDepsTrait;
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extensionDeps();

        $this->prepareDatabase([
            'users'             => [$this->normalUser()],
            'group_permission'  => [['group_id' => Group::GUEST_ID, 'permission' => 'searchUsers']],
            'username_requests' => [
                ['id' => 1, 'user_id' => 2, 'requested_username' => 'WantedName', 'status' => 'Rejected', 'reason' => 'Private reason', 'for_nickname' => false, 'created_at' => Carbon::now()],
                ['id' => 2, 'user_id' => 2, 'requested_username' => 'Wanted Nick', 'status' => 'Sent', 'reason' => null, 'for_nickname' => true, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    /**
     * @return array<string, array{string, int|null}>
     */
    public static function otherViewers(): array
    {
        return [
            'guest, profile' => ['/api/users/2', null],
            'guest, list'    => ['/api/users', null],
            'admin, profile' => ['/api/users/2', 1],
            'admin, list'    => ['/api/users', 1],
        ];
    }

    /**
     * @test
     *
     * @dataProvider otherViewers
     */
    public function user_endpoints_do_not_show_a_members_requests_to_others(string $path, ?int $actorId): void
    {
        $response = $this->send($this->request('GET', $path, $actorId ? ['authenticatedAs' => $actorId] : []));
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertStringContainsString('"normal"', $body);
        $this->assertStringNotContainsString('username-requests', $body);
        $this->assertStringNotContainsString('Private reason', $body);
    }

    /**
     * @test
     */
    public function members_see_their_own_requests(): void
    {
        $response = $this->send($this->request('GET', '/api/users/2', ['authenticatedAs' => 2]));
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame('1', $body['data']['relationships']['lastUsernameRequest']['data']['id']);
        $this->assertSame('2', $body['data']['relationships']['lastNicknameRequest']['data']['id']);
        $this->assertStringContainsString('Private reason', (string) $response->getBody());
    }

    /**
     * @test
     */
    public function a_user_list_includes_only_the_viewers_own_requests(): void
    {
        $this->app();
        $this->database()->table('username_requests')->insert(['id' => 3, 'user_id' => 1, 'requested_username' => 'Boss', 'status' => 'Sent', 'for_nickname' => false, 'created_at' => Carbon::now()]);

        $body = json_decode((string) $this->send($this->request('GET', '/api/users', ['authenticatedAs' => 2]))->getBody(), true);

        $requests = array_filter($body['included'], function (array $resource) {
            return $resource['type'] === 'username-requests';
        });
        $this->assertEqualsCanonicalizing(['1', '2'], array_column($requests, 'id'));
    }

    /**
     * @return array<string, array{string, bool, int}>
     */
    public static function permissions(): array
    {
        return [
            'username permission, username request' => ['user.requestUsername', false, 201],
            'username permission, nickname request' => ['user.requestUsername', true, 403],
            'nickname permission, nickname request' => ['user.requestNickname', true, 201],
            'nickname permission, username request' => ['user.requestNickname', false, 403],
        ];
    }

    /**
     * @test
     *
     * @dataProvider permissions
     */
    public function each_type_of_request_needs_its_own_permission(string $permission, bool $forNickname, int $status): void
    {
        $this->onlyAllowMembersTo($permission);

        $response = $this->submit('NewName', $forNickname);

        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($status === 201, UsernameRequest::query()->where('requested_username', 'NewName')->exists());
    }

    /**
     * @test
     */
    public function the_request_type_is_read_as_a_boolean(): void
    {
        $this->onlyAllowMembersTo('user.requestUsername', 'user.requestNickname');

        $this->assertSame(201, $this->submit('NewName', 'false')->getStatusCode());

        $this->assertSame('Wanted Nick', UsernameRequest::findOrFail(2)->requested_username);
        $this->assertFalse((bool) UsernameRequest::query()->where('requested_username', 'NewName')->firstOrFail()->for_nickname);
    }

    /**
     * @test
     */
    public function members_can_delete_their_requests_without_permission_to_make_new_ones(): void
    {
        $this->onlyAllowMembersTo();

        foreach ([1, 2] as $id) {
            $this->assertSame(204, $this->send($this->request('DELETE', "/api/username-requests/$id", ['authenticatedAs' => 2]))->getStatusCode());
        }
        $this->assertSame(0, UsernameRequest::query()->count());
    }

    /**
     * @test
     */
    public function nobody_else_can_delete_a_members_request(): void
    {
        $this->assertSame(404, $this->send($this->request('DELETE', '/api/username-requests/2', ['authenticatedAs' => 1]))->getStatusCode());
        $this->assertSame(2, UsernameRequest::query()->count());
    }

    /**
     * @test
     */
    public function approving_a_request_that_was_replaced_does_not_apply_the_new_name(): void
    {
        $this->onlyAllowMembersTo('user.requestUsername');
        $this->database()->table('username_requests')->where('id', 1)->update(['status' => 'Sent']);

        $response = $this->submit('Swapped', false);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $replacement = (int) json_decode((string) $response->getBody(), true)['data']['id'];

        $this->assertSame(404, $this->approve(1)->getStatusCode());
        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertSame([2, $replacement], UsernameRequest::query()->orderBy('id')->pluck('id')->all());

        $this->assertSame(200, $this->approve($replacement)->getStatusCode());
        $this->assertSame('Swapped', User::findOrFail(2)->username);
    }

    /**
     * @test
     */
    public function a_request_can_only_be_decided_once(): void
    {
        $this->app();

        $this->assertSame(404, $this->approve(1)->getStatusCode());

        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertSame('Rejected', UsernameRequest::findOrFail(1)->status);
    }

    /**
     * @test
     */
    public function approving_a_nickname_reset_succeeds(): void
    {
        $this->app();
        // Requesting your own username as nickname is stored as null.
        $this->database()->table('username_requests')->where('id', 2)->update(['requested_username' => null]);
        $this->database()->table('users')->where('id', 2)->update(['nickname' => 'Old Nick']);

        $this->assertSame(200, $this->approve(2)->getStatusCode());

        $this->assertNull(User::findOrFail(2)->nickname);
    }

    private function onlyAllowMembersTo(string ...$permissions): void
    {
        $this->app();
        $this->database()->table('group_permission')->whereIn('permission', ['user.requestUsername', 'user.requestNickname'])->delete();
        foreach ($permissions as $permission) {
            $this->database()->table('group_permission')->insert(['group_id' => Group::MEMBER_ID, 'permission' => $permission]);
        }
    }

    /**
     * @param bool|string $forNickname
     */
    private function submit(string $name, $forNickname): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/username-requests', [
            'authenticatedAs' => 2,
            'json'            => ['data' => ['attributes' => ['username' => $name, 'forNickname' => $forNickname]], 'meta' => ['password' => 'too-obscure']],
        ]));
    }

    private function approve(int $id): ResponseInterface
    {
        return $this->send($this->request('PATCH', "/api/username-requests/$id", [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['type' => 'username-requests', 'id' => (string) $id, 'attributes' => ['action' => 'Approved']]],
        ]));
    }
}
