<?php

/*
 * This file is part of fof/username-request.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\UserRequest\Tests\integration;

use Carbon\Carbon;
use Flarum\Gdpr\Contracts\DataType;
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\UserRequest\Data\UsernameRequests;
use FoF\UserRequest\UsernameRequest;
use Psr\Http\Message\ResponseInterface;

class GdprTest extends TestCase
{
    use ExtensionDepsTrait;
    use RetrievesAuthorizedUsers;

    private const HISTORY = '[{"OldRealName":1700000000}]';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');
        $this->extensionDeps();

        $this->prepareDatabase([
            'users' => [
                $this->normalUser() + ['username_history' => self::HISTORY],
                ['id' => 3, 'username' => 'other', 'email' => 'other@machine.local', 'is_email_confirmed' => 1, 'username_history' => self::HISTORY],
            ],
            'username_requests' => [
                ['id' => 1, 'user_id' => 2, 'requested_username' => 'RealName', 'status' => 'Sent', 'reason' => null, 'for_nickname' => false, 'created_at' => Carbon::parse('2026-01-01')],
                ['id' => 2, 'user_id' => 2, 'requested_username' => 'Real Nick', 'status' => 'Rejected', 'reason' => 'Too real', 'for_nickname' => true, 'created_at' => Carbon::parse('2026-01-02')],
                ['id' => 3, 'user_id' => 3, 'requested_username' => 'OtherName', 'status' => 'Sent', 'reason' => null, 'for_nickname' => false, 'created_at' => Carbon::parse('2026-01-03')],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 2, 'verification_token' => 'abc', 'status' => ErasureRequest::STATUS_USER_CONFIRMED, 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now()],
            ],
        ]);
    }

    private function anonymize(): void
    {
        $response = $this->send($this->request('PATCH', '/api/user-erasure-requests/1', [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['attributes' => ['meta' => ['mode' => ErasureRequest::MODE_ANONYMIZATION]]]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue((bool) User::findOrFail(2)->getAttribute('anonymized'));
    }

    private function decide(int $id, string $status): ResponseInterface
    {
        return $this->send($this->request('PATCH', "/api/username-requests/$id", [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['type' => 'username-requests', 'id' => (string) $id, 'attributes' => ['action' => $status, 'reason' => 'Because']]],
        ]));
    }

    private function gdprDataType(string $class, int $userId): DataType
    {
        return $this->app()->getContainer()->make($class, ['user' => User::findOrFail($userId), 'erasureRequest' => ErasureRequest::find(1)]);
    }

    /**
     * Runs once the endpoint has loaded the request it is about to decide.
     */
    private function whileDeciding(callable $callback): void
    {
        $this->app();
        $ran = false;

        UsernameRequest::retrieved(function () use (&$ran, $callback) {
            if (!$ran) {
                $ran = true;
                $callback();
            }
        });
    }

    /**
     * @test
     */
    public function anonymizing_removes_every_request_of_that_account_only(): void
    {
        $this->app();
        $this->anonymize();

        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
    }

    /**
     * @test
     */
    public function anonymizing_clears_previous_usernames_of_that_account_only(): void
    {
        $this->app();
        $this->anonymize();

        $this->assertEmpty(User::findOrFail(2)->username_history);
        $this->assertSame(self::HISTORY, User::findOrFail(3)->username_history);
    }

    /**
     * @test
     */
    public function names_left_on_accounts_anonymized_earlier_are_cleaned_up(): void
    {
        $this->app();
        $this->database()->table('users')->where('id', 2)->update(['anonymized' => true]);

        (require __DIR__.'/../../migrations/2026_12_29_000000_clear_name_data_of_anonymized_users.php')['up']($this->database()->getSchemaBuilder());

        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
        $this->assertEmpty(User::findOrFail(2)->username_history);
        $this->assertSame(self::HISTORY, User::findOrFail(3)->username_history);
    }

    /**
     * @test
     */
    public function erasing_removes_every_request_of_that_account_only(): void
    {
        $this->app();
        $this->gdprDataType(UsernameRequests::class, 2)->delete();

        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
    }

    /**
     * @test
     */
    public function export_holds_the_members_own_requests(): void
    {
        $this->app();
        $export = $this->gdprDataType(UsernameRequests::class, 2)->export();

        $this->assertSame(['fof-username-request/requests.json'], array_keys($export));

        $requests = json_decode($export['fof-username-request/requests.json'], true);

        $this->assertSame(['RealName', 'Real Nick'], array_column($requests, 'requested_username'));
        $this->assertSame([false, true], array_column($requests, 'for_nickname'));
        $this->assertSame(['requested_username', 'for_nickname', 'status', 'reason', 'created_at'], array_keys($requests[1]));
        $this->assertSame('Too real', $requests[1]['reason']);
    }

    /**
     * @test
     */
    public function export_is_empty_without_requests(): void
    {
        $this->app();

        $this->assertNull($this->gdprDataType(UsernameRequests::class, 1)->export());
    }

    /**
     * @test
     */
    public function requested_and_previous_names_are_declared_as_personal_data(): void
    {
        $keys = $this->app()->getContainer()->make(DataProcessor::class)->getPiiKeysWithExtensions();

        $this->assertSame('fof-username-request', $keys['requested_username'] ?? null);
        $this->assertSame('fof-username-request', $keys['username_history'] ?? null);
    }

    /**
     * @test
     */
    public function the_data_type_is_described_to_admins(): void
    {
        $response = $this->send($this->request('GET', '/api/gdpr/datatypes', ['authenticatedAs' => 1]));
        $types = array_column(json_decode((string) $response->getBody(), true)['data'], 'attributes', 'id');

        $attributes = current(array_filter($types, fn (array $type) => ($type['extension'] ?? null) === 'fof-username-request'));

        $this->assertNotFalse($attributes, 'The data type is not listed.');
        // Extensions' translations aren't loaded in tests, so match the key this extension's locale file defines.
        $this->assertSame('flarum-gdpr.lib.data.usernamerequests.export_description', $attributes['exportDescription']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function requests(): array
    {
        return ['username' => [1], 'nickname' => [2]];
    }

    /**
     * @test
     *
     * @dataProvider requests
     */
    public function a_request_left_on_an_anonymized_account_cannot_be_approved(int $id): void
    {
        $this->app();
        $this->database()->table('username_requests')->where('id', $id)->update(['status' => 'Sent']);
        $this->database()->table('users')->where('id', 2)->update(['anonymized' => true]);

        $response = $this->decide($id, 'Approved');

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('fof-username-request.api.account_anonymized', (string) $response->getBody());
        $this->assertSame('/data/attributes/action', json_decode((string) $response->getBody(), true)['errors'][0]['source']['pointer']);

        $user = User::findOrFail(2);
        $this->assertSame('normal', $user->username);
        $this->assertNull($user->getAttribute('nickname'));
        $this->assertSame('Sent', UsernameRequest::findOrFail($id)->status);
    }

    /**
     * @test
     */
    public function a_request_left_on_an_anonymized_account_can_be_rejected(): void
    {
        $this->app();
        $this->database()->table('users')->where('id', 2)->update(['anonymized' => true]);

        $response = $this->decide(1, 'Rejected');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('Rejected', UsernameRequest::findOrFail(1)->status);
    }

    /**
     * @test
     *
     * @dataProvider decisions
     */
    public function a_decision_is_refused_when_the_account_is_anonymized_meanwhile(string $status): void
    {
        $this->whileDeciding(fn () => $this->anonymize());

        $response = $this->decide(1, $status);

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('Anonymous1', User::findOrFail(2)->username);
        $this->assertEmpty(User::findOrFail(2)->username_history);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function decisions(): array
    {
        return ['approve' => ['Approved'], 'reject' => ['Rejected']];
    }

    /**
     * @return array<string, array{array<string, string|bool>}>
     */
    public static function changes(): array
    {
        return ['name' => [['requested_username' => 'Unseen']], 'nickname' => [['for_nickname' => true]], 'decided' => [['status' => 'Rejected']]];
    }

    /**
     * @test
     *
     * @dataProvider changes
     */
    public function an_approval_is_refused_when_the_request_changes_meanwhile(array $change): void
    {
        $this->whileDeciding(fn () => $this->database()->table('username_requests')->where('id', 1)->update($change));

        $response = $this->decide(1, 'Approved');

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertNull(User::findOrFail(2)->getAttribute('nickname'));
    }

    /**
     * GDPR 1.x loads the account without locking it, so a name approved after that is missing from its copy.
     *
     * @test
     */
    public function a_nickname_approved_while_the_erasure_runs_is_cleared()
    {
        $container = $this->app()->getContainer();
        $loadedByErasure = User::findOrFail(2);
        $this->database()->table('users')->where('id', 2)->update(['nickname' => 'Real Nick']);

        foreach (array_keys($container->make(DataProcessor::class)->types()) as $type) {
            $container->make($type, ['user' => $loadedByErasure, 'erasureRequest' => ErasureRequest::find(1)])->anonymize();
        }

        $this->assertNull(User::findOrFail(2)->getAttribute('nickname'));
    }

    /**
     * GDPR 1.x only marks the account as anonymized at the end of an erasure, which isn't a transaction.
     *
     * @test
     */
    public function a_request_submitted_before_the_erasure_finishes_is_refused(): void
    {
        $this->gdprDataType(UsernameRequests::class, 2)->anonymize();

        $response = $this->send($this->request('POST', '/api/username-requests', [
            'authenticatedAs' => 2,
            'json'            => ['data' => ['attributes' => ['username' => 'NewName', 'forNickname' => false]], 'meta' => ['password' => 'too-obscure']],
        ]));

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
    }

    /**
     * @test
     */
    public function a_request_submitted_while_the_account_is_anonymized_is_refused(): void
    {
        $this->app();
        $this->database()->table('username_requests')->where('user_id', 2)->delete();
        $ran = false;

        // The first lookup of the member is their authentication, before the request is saved.
        User::retrieved(function (User $user) use (&$ran) {
            if (!$ran && $user->id === 2) {
                $ran = true;
                $this->database()->table('users')->where('id', 2)->update(['anonymized' => true]);
            }
        });

        $response = $this->send($this->request('POST', '/api/username-requests', [
            'authenticatedAs' => 2,
            'json'            => ['data' => ['attributes' => ['username' => 'NewName', 'forNickname' => false]], 'meta' => ['password' => 'too-obscure']],
        ]));

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
    }

    /**
     * @test
     */
    public function approving_a_username_renames_the_member_and_extends_their_history(): void
    {
        $this->app();

        $this->assertSame(200, $this->decide(1, 'Approved')->getStatusCode());

        $user = User::findOrFail(2);
        $this->assertSame('RealName', $user->username);
        $this->assertSame(['OldRealName', 'normal'], array_map('key', json_decode($user->username_history, true)));
        $this->assertSame('Approved', UsernameRequest::findOrFail(1)->status);
    }

    /**
     * @test
     */
    public function approving_a_nickname_keeps_the_username_and_history(): void
    {
        $this->app();
        $this->database()->table('username_requests')->where('id', 2)->update(['status' => 'Sent']);

        $this->assertSame(200, $this->decide(2, 'Approved')->getStatusCode());

        $user = User::findOrFail(2);
        $this->assertSame('normal', $user->username);
        $this->assertSame('Real Nick', $user->getAttribute('nickname'));
        $this->assertSame(self::HISTORY, $user->username_history);
    }
}
