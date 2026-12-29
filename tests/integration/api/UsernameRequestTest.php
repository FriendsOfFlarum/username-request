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
            'users'            => [$this->normalUser()],
            'group_permission' => [['group_id' => Group::GUEST_ID, 'permission' => 'searchUsers']],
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
    public function members_can_delete_their_nickname_request_without_the_username_permission(): void
    {
        $this->onlyAllowMembersTo('user.requestNickname');

        $this->assertSame(204, $this->send($this->request('DELETE', '/api/username-requests/2', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame([1], UsernameRequest::query()->pluck('id')->all());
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

    private function onlyAllowMembersTo(string $permission): void
    {
        $this->app();
        $this->database()->table('group_permission')->whereIn('permission', ['user.requestUsername', 'user.requestNickname'])->delete();
        $this->database()->table('group_permission')->insert(['group_id' => Group::MEMBER_ID, 'permission' => $permission]);
    }

    private function submit(string $name, bool $forNickname): ResponseInterface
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
