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
use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\UserRequest\Tests\integration\ExtensionDepsTrait;
use FoF\UserRequest\UsernameRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class UsernameRequestApiTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use ExtensionDepsTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\Csrf())
                ->exemptRoute('username-requests.index')
                ->exemptRoute('username-requests.create')
                ->exemptRoute('username-requests.update')
                ->exemptRoute('username-requests.delete')
        );

        $this->extensionDeps();

        // Add member (user 2) and moderator (user 3)
        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                [
                    'id'                 => 3,
                    'username'           => 'moderator',
                    'email'              => 'moderator@machine.local',
                    'password'           => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim',
                    'is_email_confirmed' => 1,
                ],
            ],
            'group_user' => [
                ['user_id' => 2, 'group_id' => Group::MEMBER_ID],
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
            // Add processUsernameRequests for moderators (used by Delete visibility)
            // Add viewUsernameRequests for admin (group 1) to ensure full access in tests
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'user.processUsernameRequests'],
                ['group_id' => Group::ADMINISTRATOR_ID, 'permission' => 'user.viewUsernameRequests'],
                ['group_id' => Group::ADMINISTRATOR_ID, 'permission' => 'user.processUsernameRequests'],
                ['group_id' => Group::ADMINISTRATOR_ID, 'permission' => 'user.requestUsername'],
            ],
        ]);
    }

    #[Test]
    public function member_can_create_username_request(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/username-requests', [
                'authenticatedAs' => 2,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'attributes' => [
                            'requestedUsername' => 'newname',
                            'forNickname'       => false,
                        ],
                    ],
                    'meta' => [
                        'password' => 'too-obscure',
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('data', $body);
        $this->assertEquals('username-requests', $body['data']['type']);
        $this->assertEquals('newname', $body['data']['attributes']['requestedUsername']);
        $this->assertEquals('Sent', $body['data']['attributes']['status']);
        $this->assertFalse($body['data']['attributes']['forNickname']);
    }

    #[Test]
    public function member_can_create_nickname_request(): void
    {
        $this->allowNicknameRequestsForMembers();

        $response = $this->send(
            $this->request('POST', '/api/username-requests', [
                'authenticatedAs' => 2,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'attributes' => [
                            'requestedUsername' => 'CoolNickname',
                            'forNickname'       => true,
                        ],
                    ],
                    'meta' => [
                        'password' => 'too-obscure',
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        $this->assertEquals('CoolNickname', $body['data']['attributes']['requestedUsername']);
        $this->assertTrue($body['data']['attributes']['forNickname']);
    }

    #[Test]
    public function member_with_only_nickname_permission_can_create_nickname_request(): void
    {
        $this->onlyNicknamePermissionForMembers();

        $response = $this->send($this->createRequest(2, 'CoolNickname', true, 'too-obscure'));

        $this->assertResponseStatus($response, 201);
        $this->assertTrue(UsernameRequest::where('user_id', 2)->where('for_nickname', true)->exists());
    }

    #[Test]
    public function member_with_only_nickname_permission_cannot_create_username_request(): void
    {
        $this->onlyNicknamePermissionForMembers();

        $response = $this->send($this->createRequest(2, 'newname', false, 'too-obscure'));

        $this->assertResponseStatus($response, 403);
        $this->assertFalse(UsernameRequest::where('user_id', 2)->exists());
    }

    #[Test]
    public function member_without_nickname_permission_cannot_create_nickname_request(): void
    {
        $response = $this->send($this->createRequest(2, 'CoolNickname', true, 'too-obscure'));

        $this->assertResponseStatus($response, 403);
        $this->assertFalse(UsernameRequest::where('user_id', 2)->exists());
    }

    #[Test]
    public function member_without_either_permission_cannot_create_requests(): void
    {
        $this->app();
        $this->database()->table('group_permission')
            ->where('group_id', Group::MEMBER_ID)
            ->where('permission', 'user.requestUsername')
            ->delete();

        $this->assertResponseStatus($this->send($this->createRequest(2, 'newname', false, 'too-obscure')), 403);
        $this->assertResponseStatus($this->send($this->createRequest(2, 'CoolNickname', true, 'too-obscure')), 403);
        $this->assertFalse(UsernameRequest::where('user_id', 2)->exists());
    }

    #[Test]
    public function nickname_permission_is_checked_when_body_is_not_sent_as_json(): void
    {
        // Users with a linked login provider skip the password check, so only the permission check stands in the way.
        $this->prepareDatabase([
            'login_providers' => [
                ['user_id' => 2, 'provider' => 'github', 'identifier' => 'normal-github', 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send(
            $this->createRequest(2, 'CoolNickname', true, null)->withHeader('Content-Type', 'text/plain')
        );

        $this->assertResponseStatus($response, 403);
        $this->assertFalse(UsernameRequest::where('user_id', 2)->exists());
    }

    #[Test]
    public function guest_cannot_create_nickname_request(): void
    {
        $response = $this->send($this->createRequest(null, 'CoolNickname', true, null));

        $this->assertResponseStatus($response, 401);
    }

    private function allowNicknameRequestsForMembers(): void
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'user.requestNickname'],
            ],
        ]);
    }

    private function onlyNicknamePermissionForMembers(): void
    {
        $this->allowNicknameRequestsForMembers();

        $this->app();
        $this->database()->table('group_permission')
            ->where('group_id', Group::MEMBER_ID)
            ->where('permission', 'user.requestUsername')
            ->delete();
    }

    private function createRequest(?int $actorId, string $name, bool $forNickname, ?string $password): \Psr\Http\Message\ServerRequestInterface
    {
        $json = [
            'data' => [
                'type'       => 'username-requests',
                'attributes' => [
                    'requestedUsername' => $name,
                    'forNickname'       => $forNickname,
                ],
            ],
        ];

        if ($password !== null) {
            $json['meta'] = ['password' => $password];
        }

        return $this->request('POST', '/api/username-requests', array_filter([
            'authenticatedAs' => $actorId,
            'json'            => $json,
        ]));
    }

    #[Test]
    public function create_requires_password_for_users_without_oauth(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/username-requests', [
                'authenticatedAs' => 2,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'attributes' => [
                            'requestedUsername' => 'newname',
                            'forNickname'       => false,
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(401, $response->getStatusCode());
    }

    #[Test]
    public function create_rejects_invalid_username(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/username-requests', [
                'authenticatedAs' => 2,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'attributes' => [
                            'requestedUsername' => 'a',
                            'forNickname'       => false,
                        ],
                    ],
                    'meta' => [
                        'password' => 'too-obscure',
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function guest_cannot_create_request(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/username-requests', [
                'json' => [
                    'data' => [
                        'type'       => 'username-requests',
                        'attributes' => [
                            'requestedUsername' => 'newname',
                            'forNickname'       => false,
                        ],
                    ],
                ],
            ])
        );

        $this->assertContains($response->getStatusCode(), [400, 401]);
    }

    /**
     * Assert response status and include full response body in failure message for debugging.
     */
    protected function assertResponseStatus(\Psr\Http\Message\ResponseInterface $response, int $expected, string $message = ''): void
    {
        $body = (string) $response->getBody();
        $debug = sprintf(
            "Expected status %d, got %d. Response body:\n%s",
            $expected,
            $response->getStatusCode(),
            $body ?: '(empty)'
        );
        $this->assertEquals($expected, $response->getStatusCode(), $message ?: $debug);
    }

    #[Test]
    public function moderator_can_list_pending_requests(): void
    {
        // Create a request first
        $this->prepareDatabase([
            'username_requests' => [
                [
                    'user_id'            => 2,
                    'requested_username' => 'pendinguser',
                    'status'             => 'Sent',
                    'for_nickname'       => false,
                    'reason'             => null,
                    'created_at'         => date('Y-m-d H:i:s'),
                ],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api/username-requests', [
                'authenticatedAs' => 3,
            ])
        );

        $this->assertResponseStatus($response, 200);

        $body = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('data', $body);
        $this->assertIsArray($body['data']);
        $this->assertGreaterThanOrEqual(1, count($body['data']));
    }

    #[Test]
    public function member_cannot_list_requests(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                [
                    'user_id'            => 2,
                    'requested_username' => 'myrequest',
                    'status'             => 'Sent',
                    'for_nickname'       => false,
                    'reason'             => null,
                    'created_at'         => date('Y-m-d H:i:s'),
                ],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api/username-requests', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function moderator_can_approve_request(): void
    {
        $this->app();
        $request = new UsernameRequest();
        $request->user_id = 2;
        $request->requested_username = 'approveduser';
        $request->status = 'Sent';
        $request->for_nickname = false;
        $request->reason = null;
        $request->created_at = Carbon::now();
        $request->save();

        $response = $this->send(
            $this->request('PATCH', '/api/username-requests/'.$request->id, [
                'authenticatedAs' => 3,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'id'         => (string) $request->id,
                        'attributes' => [
                            'status' => 'Approved',
                        ],
                    ],
                ],
            ])
        );

        $this->assertResponseStatus($response, 200);

        $user = User::find(2);
        $this->assertEquals('approveduser', $user->username);
    }

    #[Test]
    public function moderator_can_reject_request_with_reason(): void
    {
        $this->app();
        $request = new UsernameRequest();
        $request->user_id = 2;
        $request->requested_username = 'rejecteduser';
        $request->status = 'Sent';
        $request->for_nickname = false;
        $request->reason = null;
        $request->created_at = Carbon::now();
        $request->save();

        $response = $this->send(
            $this->request('PATCH', '/api/username-requests/'.$request->id, [
                'authenticatedAs' => 3,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'id'         => (string) $request->id,
                        'attributes' => [
                            'status' => 'Rejected',
                            'reason' => 'Username not allowed',
                        ],
                    ],
                ],
            ])
        );

        $this->assertResponseStatus($response, 200);

        $request->refresh();
        $this->assertEquals('Rejected', $request->status);
        $this->assertEquals('Username not allowed', $request->reason);

        $user = User::find(2);
        $this->assertEquals('normal', $user->username);
    }

    #[Test]
    public function member_can_delete_own_request(): void
    {
        $this->app();
        $request = new UsernameRequest();
        $request->user_id = 2;
        $request->requested_username = 'tobedeleted';
        $request->status = 'Sent';
        $request->for_nickname = false;
        $request->reason = null;
        $request->created_at = Carbon::now();
        $request->save();

        $response = $this->send(
            $this->request('DELETE', '/api/username-requests/'.$request->id, [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertResponseStatus($response, 204);
        $this->assertNull(UsernameRequest::find($request->id));
    }

    #[Test]
    public function moderator_can_delete_any_request(): void
    {
        $this->app();
        $request = new UsernameRequest();
        $request->user_id = 2;
        $request->requested_username = 'moddeleted';
        $request->status = 'Sent';
        $request->for_nickname = false;
        $request->reason = null;
        $request->created_at = Carbon::now();
        $request->save();

        $response = $this->send(
            $this->request('DELETE', '/api/username-requests/'.$request->id, [
                'authenticatedAs' => 3,
            ])
        );

        $this->assertResponseStatus($response, 204);
        $this->assertNull(UsernameRequest::find($request->id));
    }

    #[Test]
    public function create_replaces_existing_request_for_same_user_and_type(): void
    {
        $this->app();
        $request = new UsernameRequest();
        $request->user_id = 2;
        $request->requested_username = 'oldname';
        $request->status = 'Sent';
        $request->for_nickname = false;
        $request->reason = null;
        $request->created_at = Carbon::now();
        $request->save();

        $response = $this->send(
            $this->request('POST', '/api/username-requests', [
                'authenticatedAs' => 2,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'attributes' => [
                            'requestedUsername' => 'updatedname',
                            'forNickname'       => false,
                        ],
                    ],
                    'meta' => [
                        'password' => 'too-obscure',
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $this->assertEquals(1, UsernameRequest::where('user_id', 2)->where('for_nickname', false)->count());
        $request = UsernameRequest::where('user_id', 2)->where('for_nickname', false)->first();
        $this->assertEquals('updatedname', $request->requested_username);
    }

    #[Test]
    public function admin_can_perform_all_actions(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/username-requests', [
                'authenticatedAs' => 1,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'attributes' => [
                            'requestedUsername' => 'adminrequest',
                            'forNickname'       => false,
                        ],
                    ],
                    'meta' => [
                        'password' => 'password',
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true);
        $requestId = $body['data']['id'];

        $response = $this->send(
            $this->request('GET', '/api/username-requests', [
                'authenticatedAs' => 1,
            ])
        );
        $this->assertResponseStatus($response, 200);

        $response = $this->send(
            $this->request('PATCH', '/api/username-requests/'.$requestId, [
                'authenticatedAs' => 1,
                'json'            => [
                    'data' => [
                        'type'       => 'username-requests',
                        'id'         => $requestId,
                        'attributes' => [
                            'status' => 'Approved',
                        ],
                    ],
                ],
            ])
        );
        $this->assertResponseStatus($response, 200);

        $user = User::find(1);
        $this->assertEquals('adminrequest', $user->username);
    }

    #[Test]
    public function requester_cannot_set_status_when_creating(): void
    {
        $this->assertCreateWithAttributeIsRefused('status', 'Approved');
    }

    #[Test]
    public function requester_cannot_set_reason_when_creating(): void
    {
        $this->assertCreateWithAttributeIsRefused('reason', 'self-approved');
    }

    private function assertCreateWithAttributeIsRefused(string $attribute, string $value): void
    {
        $response = $this->send($this->request('POST', '/api/username-requests', [
            'authenticatedAs' => 2,
            'json'            => [
                'data' => [
                    'type'       => 'username-requests',
                    'attributes' => [
                        'requestedUsername' => 'newname',
                        'forNickname'       => false,
                        $attribute          => $value,
                    ],
                ],
                'meta' => ['password' => 'too-obscure'],
            ],
        ]));

        $this->assertResponseStatus($response, 403);
        $this->assertSame(0, UsernameRequest::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function moderator_cannot_redecide_own_actioned_request(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 1, 'requested_username' => 'adminname', 'status' => 'Rejected', 'for_nickname' => false, 'reason' => 'no', 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->decide(1, 10, 'Approved'));

        $this->assertResponseStatus($response, 404);
        $this->assertSame('admin', User::find(1)->username);
    }

    #[Test]
    public function decision_must_be_approved_or_rejected(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 2, 'requested_username' => 'pendinguser', 'status' => 'Sent', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->decide(1, 10, 'Whatever'));

        $this->assertResponseStatus($response, 422);
        $this->assertSame('Sent', UsernameRequest::find(10)->status);
    }

    #[Test]
    public function approving_a_nickname_reset_succeeds(): void
    {
        // A nickname request for the user's own username is stored as null, which resets the nickname.
        $this->prepareDatabase([
            User::class => [
                ['id' => 4, 'username' => 'nicked', 'nickname' => 'Old Nick', 'email' => 'nicked@machine.local', 'is_email_confirmed' => 1],
            ],
            'username_requests' => [
                ['id' => 10, 'user_id' => 4, 'requested_username' => null, 'status' => 'Sent', 'for_nickname' => true, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->decide(1, 10, 'Approved'));

        $this->assertResponseStatus($response, 200);
        $this->assertNull(User::find(4)->nickname);
    }

    /**
     * @return array<string, array{array<string, string|bool>}>
     */
    public static function requestedNames(): array
    {
        return ['name' => [['requestedUsername' => 'Forged']], 'type' => [['forNickname' => true]]];
    }

    /**
     * @param array<string, string|bool> $attributes
     */
    #[Test]
    #[DataProvider('requestedNames')]
    public function moderator_cannot_change_what_was_requested(array $attributes): void
    {
        $this->app();
        $request = $this->pendingRequest();

        $response = $this->send($this->request('PATCH', '/api/username-requests/'.$request->id, [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['type' => 'username-requests', 'id' => (string) $request->id, 'attributes' => $attributes + ['status' => 'Approved']]],
        ]));

        $this->assertResponseStatus($response, 403);
        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertSame(['Requested', 'Sent'], [$request->refresh()->requested_username, $request->status]);
    }

    #[Test]
    public function approving_a_request_that_was_replaced_does_not_apply_the_new_name(): void
    {
        $this->app();
        $seenByModerator = $this->pendingRequest()->id;

        $response = $this->send($this->createRequest(2, 'Swapped', false, 'too-obscure'));
        $this->assertResponseStatus($response, 201);
        $replacement = (int) json_decode((string) $response->getBody(), true)['data']['id'];

        $this->assertResponseStatus($this->send($this->decide(1, $seenByModerator, 'Approved')), 404);
        $this->assertSame('normal', User::findOrFail(2)->username);

        $this->assertResponseStatus($this->send($this->decide(1, $replacement, 'Approved')), 200);
        $this->assertSame('Swapped', User::findOrFail(2)->username);
    }

    #[Test]
    public function a_new_request_leaves_the_members_other_type_and_other_members_alone(): void
    {
        $this->app();
        $nickname = $this->pendingRequest(['for_nickname' => true])->id;
        $other = $this->pendingRequest(['user_id' => 3])->id;
        $this->pendingRequest();

        $response = $this->send($this->createRequest(2, 'Swapped', false, 'too-obscure'));
        $this->assertResponseStatus($response, 201);

        $new = (int) json_decode((string) $response->getBody(), true)['data']['id'];
        $this->assertSame([$nickname, $other, $new], UsernameRequest::query()->orderBy('id')->pluck('id')->all());
    }

    #[Test]
    public function a_new_request_after_a_rejection_starts_over(): void
    {
        $this->app();
        $this->pendingRequest(['status' => 'Rejected', 'reason' => 'Too rude']);

        $this->assertResponseStatus($this->send($this->createRequest(2, 'Better', false, 'too-obscure')), 201);

        $request = UsernameRequest::query()->sole();
        $this->assertSame(['Better', 'Sent', null], [$request->requested_username, $request->status, $request->reason]);
    }

    #[Test]
    public function a_refused_new_request_keeps_the_pending_one(): void
    {
        $this->app();
        $id = $this->pendingRequest()->id;

        $this->assertResponseStatus($this->send($this->createRequest(2, 'a b', false, 'too-obscure')), 422);

        $this->assertSame('Requested', UsernameRequest::findOrFail($id)->requested_username);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function namesTheUserApiRefuses(): array
    {
        return [
            'username of digits only'           => ['12345', false],
            "username, someone's nickname"      => ['Boss', false],
            'nickname with link characters'     => ['[a](b)', true],
            'nickname not matching the pattern' => ['abc123', true],
            'nickname too short'                => ['ab', true],
            'nickname too long'                 => ['abcdefghijk', true],
            "nickname, someone's username"      => ['moderator', true],
            "nickname, someone's nickname"      => ['Boss', true],
        ];
    }

    #[Test]
    #[DataProvider('namesTheUserApiRefuses')]
    public function a_requested_name_follows_the_user_apis_rules(string $name, bool $forNickname): void
    {
        $this->nicknameRules();

        $this->assertResponseStatus($this->send($this->createRequest(2, $name, $forNickname, 'too-obscure')), 422);
        $this->assertSame(0, UsernameRequest::query()->count());

        // Requested before the rules were set up this way, or before the name was taken.
        $id = $this->pendingRequest(['requested_username' => $name, 'for_nickname' => $forNickname])->id;

        $this->assertResponseStatus($this->send($this->decide(1, $id, 'Approved')), 422);
        $user = User::findOrFail(2);
        $this->assertSame(['normal', null], [$user->username, $user->nickname]);
    }

    /**
     * @return array<string, array{string, bool, array{string, ?string}}>
     */
    public static function namesTheUserApiAccepts(): array
    {
        return [
            'username in different capitals'     => ['Normal', false, ['Normal', 'Old Nick']],
            'own username in different capitals' => ['Normal', true, ['normal', 'Normal']],
            'nickname'                           => ['New Nick', true, ['normal', 'New Nick']],
            'own username resets the nickname'   => ['normal', true, ['normal', null]],
        ];
    }

    /**
     * @param array{string, ?string} $expected
     */
    #[Test]
    #[DataProvider('namesTheUserApiAccepts')]
    public function a_name_the_user_api_accepts_can_be_requested_and_approved(string $name, bool $forNickname, array $expected): void
    {
        $this->nicknameRules();
        $this->app();
        User::query()->whereKey(2)->update(['nickname' => 'Old Nick']);

        $response = $this->send($this->createRequest(2, $name, $forNickname, 'too-obscure'));
        $this->assertResponseStatus($response, 201);

        $this->assertResponseStatus($this->send($this->decide(1, (int) json_decode((string) $response->getBody(), true)['data']['id'], 'Approved')), 200);
        $user = User::findOrFail(2);
        $this->assertSame($expected, [$user->username, $user->nickname]);
    }

    #[Test]
    public function a_blank_nickname_is_refused_rather_than_resetting_it(): void
    {
        $this->allowNicknameRequestsForMembers();

        $this->assertResponseStatus($this->send($this->createRequest(2, ' ', true, 'too-obscure')), 422);

        $id = $this->pendingRequest(['requested_username' => ' ', 'for_nickname' => true])->id;
        $this->assertResponseStatus($this->send($this->decide(1, $id, 'Approved')), 422);
    }

    #[Test]
    public function approving_a_nickname_that_has_become_the_username_resets_it(): void
    {
        $this->app();
        $id = $this->pendingRequest(['requested_username' => 'normal', 'for_nickname' => true])->id;
        User::query()->whereKey(2)->update(['nickname' => 'Old Nick']);

        $this->assertResponseStatus($this->send($this->decide(1, $id, 'Approved')), 200);
        $this->assertNull(User::findOrFail(2)->nickname);
    }

    #[Test]
    public function a_nickname_reset_follows_rules_extensions_add(): void
    {
        $this->extend(
            (new Extend\ApiResource(UserResource::class))
                ->field('nickname', fn (Schema\Str $field) => $field->rule('filled'))
        );
        $this->allowNicknameRequestsForMembers();

        $this->assertResponseStatus($this->send($this->createRequest(2, 'normal', true, 'too-obscure')), 422);

        $id = $this->pendingRequest(['requested_username' => 'normal', 'for_nickname' => true])->id;
        $this->assertResponseStatus($this->send($this->decide(1, $id, 'Approved')), 422);
    }

    #[Test]
    public function nicknames_cannot_be_requested_or_approved_without_flarum_nicknames(): void
    {
        $this->extensions = ['fof-username-request'];
        $this->allowNicknameRequestsForMembers();

        $this->assertResponseStatus($this->send($this->createRequest(2, 'New Nick', true, 'too-obscure')), 422);

        $id = $this->pendingRequest(['requested_username' => 'New Nick', 'for_nickname' => true])->id;
        $this->assertResponseStatus($this->send($this->decide(1, $id, 'Approved')), 422);
        $this->assertResponseStatus($this->send($this->decide(1, $id, 'Rejected')), 200);
    }

    private function nicknameRules(): void
    {
        $this->setting('flarum-nicknames.min', 3);
        $this->setting('flarum-nicknames.max', 10);
        $this->setting('flarum-nicknames.regex', '^[a-zA-Z \[\]()]+$');
        $this->setting('flarum-nicknames.unique', true);
        $this->prepareDatabase([
            User::class => [['id' => 5, 'username' => 'boss_user', 'nickname' => 'Boss', 'email' => 'boss@machine.local', 'is_email_confirmed' => 1]],
        ]);
        $this->allowNicknameRequestsForMembers();
    }

    /**
     * @param array<string, int|string|bool> $attributes
     */
    private function pendingRequest(array $attributes = []): UsernameRequest
    {
        return UsernameRequest::query()->forceCreate($attributes + [
            'user_id'            => 2,
            'requested_username' => 'Requested',
            'status'             => 'Sent',
            'for_nickname'       => false,
            'created_at'         => Carbon::now(),
        ]);
    }

    private function decide(int $actorId, int $requestId, string $status): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->request('PATCH', '/api/username-requests/'.$requestId, [
            'authenticatedAs' => $actorId,
            'json'            => [
                'data' => [
                    'type'       => 'username-requests',
                    'id'         => (string) $requestId,
                    'attributes' => ['status' => $status],
                ],
            ],
        ]);
    }

    #[Test]
    public function session_user_includes_own_pending_requests(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 2, 'requested_username' => 'pendinguser', 'status' => 'Sent', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
                ['id' => 11, 'user_id' => 2, 'requested_username' => 'PendingNick', 'status' => 'Sent', 'for_nickname' => true, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->request('GET', '/api', ['authenticatedAs' => 2]));

        $this->assertResponseStatus($response, 200);

        $user = $this->includedResource($response, 'users', '2');
        $this->assertSame('10', $user['relationships']['lastUsernameRequest']['data']['id'] ?? null);
        $this->assertSame('11', $user['relationships']['lastNicknameRequest']['data']['id'] ?? null);
        $this->assertSame('pendinguser', $this->includedResource($response, 'username-requests', '10')['attributes']['requestedUsername']);
        $this->assertSame('PendingNick', $this->includedResource($response, 'username-requests', '11')['attributes']['requestedUsername']);
    }

    #[Test]
    public function session_user_includes_own_actioned_request_for_moderators(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 1, 'requested_username' => 'adminname', 'status' => 'Rejected', 'for_nickname' => false, 'reason' => 'no', 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->request('GET', '/api', ['authenticatedAs' => 1]));

        $this->assertResponseStatus($response, 200);
        $user = $this->includedResource($response, 'users', '1');
        $this->assertSame('10', $user['relationships']['lastUsernameRequest']['data']['id'] ?? null);
        $this->assertSame('Rejected', $this->includedResource($response, 'username-requests', '10')['attributes']['status']);
    }

    #[Test]
    public function moderator_can_dismiss_own_actioned_request(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 1, 'requested_username' => 'adminname', 'status' => 'Approved', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->request('DELETE', '/api/username-requests/10', ['authenticatedAs' => 1]));

        $this->assertResponseStatus($response, 204);
    }

    #[Test]
    public function moderation_queue_lists_only_pending_requests(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 1, 'requested_username' => 'adminname', 'status' => 'Approved', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
                ['id' => 11, 'user_id' => 2, 'requested_username' => 'pendinguser', 'status' => 'Sent', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->request('GET', '/api/username-requests', ['authenticatedAs' => 1]));

        $this->assertResponseStatus($response, 200);
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(['11'], array_column($body['data'], 'id'));
    }

    #[Test]
    public function moderation_queue_loads_every_requesters_groups_at_once(): void
    {
        $this->app();
        foreach (range(10, 15) as $id) {
            User::query()->forceCreate(['id' => $id, 'username' => "requester$id", 'email' => "requester$id@machine.local", 'password' => '', 'joined_at' => Carbon::now()]);
            $this->pendingRequest(['user_id' => $id]);
        }

        // The test case fails on a query repeated for every record.
        $response = $this->send($this->request('GET', '/api/username-requests', ['authenticatedAs' => 1]));

        $this->assertResponseStatus($response, 200);
        $this->assertCount(6, json_decode((string) $response->getBody(), true)['data']);
    }

    #[Test]
    public function other_users_requests_are_not_exposed(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 2, 'requested_username' => 'pendinguser', 'status' => 'Sent', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api/users/2', ['authenticatedAs' => 1])
                ->withQueryParams(['include' => 'lastUsernameRequest,lastNicknameRequest'])
        );

        $this->assertResponseStatus($response, 200);
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('2', $body['data']['id']);
        $this->assertArrayNotHasKey('lastUsernameRequest', $body['data']['relationships'] ?? []);
        $this->assertArrayNotHasKey('lastNicknameRequest', $body['data']['relationships'] ?? []);
        $this->assertSame([], array_values(array_filter($body['included'] ?? [], fn ($r) => $r['type'] === 'username-requests')));
    }

    #[Test]
    public function decision_cannot_be_blank(): void
    {
        $this->prepareDatabase([
            'username_requests' => [
                ['id' => 10, 'user_id' => 2, 'requested_username' => 'pendinguser', 'status' => 'Sent', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        foreach (['', '   '] as $status) {
            $response = $this->send($this->decide(1, 10, $status));

            $this->assertResponseStatus($response, 422);
            $this->assertSame('Sent', UsernameRequest::find(10)->status);
        }
    }

    #[Test]
    public function password_is_checked_when_body_is_not_sent_as_json(): void
    {
        $response = $this->send(
            $this->createRequest(2, 'newname', false, 'too-obscure')
                ->withHeader('Content-Type', 'text/plain')
        );

        $this->assertResponseStatus($response, 201);
        $this->assertSame('newname', UsernameRequest::query()->where('user_id', 2)->value('requested_username'));
    }

    #[Test]
    public function moderator_sees_and_dismisses_own_actioned_request_but_queue_stays_pending_only(): void
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'user.viewUsernameRequests'],
            ],
            'username_requests' => [
                ['id' => 10, 'user_id' => 3, 'requested_username' => 'modname', 'status' => 'Approved', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
                ['id' => 11, 'user_id' => 2, 'requested_username' => 'pendinguser', 'status' => 'Sent', 'for_nickname' => false, 'reason' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $queue = $this->send($this->request('GET', '/api/username-requests', ['authenticatedAs' => 3]));
        $this->assertResponseStatus($queue, 200);
        $this->assertSame(['11'], array_column(json_decode((string) $queue->getBody(), true)['data'], 'id'));

        $forum = $this->send($this->request('GET', '/api', ['authenticatedAs' => 3]));
        $this->assertResponseStatus($forum, 200);
        $this->assertSame('10', $this->includedResource($forum, 'users', '3')['relationships']['lastUsernameRequest']['data']['id'] ?? null);

        $this->assertResponseStatus($this->send($this->decide(3, 10, 'Rejected')), 404);
        $this->assertResponseStatus($this->send($this->request('DELETE', '/api/username-requests/10', ['authenticatedAs' => 3])), 204);
    }

    #[Test]
    public function moderator_cannot_reach_another_users_actioned_request(): void
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'user.viewUsernameRequests'],
            ],
            'username_requests' => [
                ['id' => 10, 'user_id' => 2, 'requested_username' => 'decided', 'status' => 'Rejected', 'for_nickname' => false, 'reason' => 'no', 'created_at' => Carbon::now()],
            ],
        ]);

        $this->assertResponseStatus($this->send($this->decide(3, 10, 'Approved')), 404);
        $this->assertResponseStatus($this->send($this->request('DELETE', '/api/username-requests/10', ['authenticatedAs' => 3])), 404);
        $this->assertSame('normal', User::find(2)->username);
    }

    #[Test]
    public function forum_payload_still_loads_for_guests(): void
    {
        $response = $this->send($this->request('GET', '/api'));

        $this->assertResponseStatus($response, 200);
    }

    private function includedResource(\Psr\Http\Message\ResponseInterface $response, string $type, string $id): array
    {
        $body = json_decode((string) $response->getBody(), true);

        foreach (array_merge([$body['data']], $body['included'] ?? []) as $resource) {
            if ($resource['type'] === $type && $resource['id'] === $id) {
                return $resource;
            }
        }

        $this->fail("No $type $id in the response.");
    }
}
