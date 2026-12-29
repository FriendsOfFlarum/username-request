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
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\UserRequest\Data\UsernameRequests;
use FoF\UserRequest\UsernameRequest;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class GdprTest extends TestCase
{
    use ExtensionDepsTrait;
    use InteractsWithGdpr;
    use RetrievesAuthorizedUsers;

    private const HISTORY = '[{"OldRealName":1700000000}]';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');
        $this->extensionDeps();

        $this->prepareDatabase([
            User::class => [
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
            'json'            => ['data' => ['attributes' => ['processedMode' => ErasureRequest::MODE_ANONYMIZATION]]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue((bool) User::findOrFail(2)->getAttribute('anonymized'));
    }

    private function decide(int $id, string $status): ResponseInterface
    {
        return $this->send($this->request('PATCH', "/api/username-requests/$id", [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['type' => 'username-requests', 'id' => (string) $id, 'attributes' => ['status' => $status, 'reason' => 'Because']]],
        ]));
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

    #[Test]
    public function anonymizing_removes_every_request_of_that_account_only(): void
    {
        $this->anonymize();

        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
    }

    #[Test]
    public function anonymizing_clears_previous_usernames_of_that_account_only(): void
    {
        $this->anonymize();

        $this->assertNull(User::findOrFail(2)->username_history);
        $this->assertSame(self::HISTORY, User::findOrFail(3)->username_history);
    }

    #[Test]
    public function anonymizing_clears_previous_usernames_on_forums_upgraded_from_1x(): void
    {
        $schema = $this->database()->getSchemaBuilder();

        if ($this->database()->getDriverName() === 'sqlite') {
            // Flarum 1 has no SQLite, and changing a column there drops the table, which cascades inside the test's transaction.
            $this->markTestSkipped('No forum on SQLite was upgraded from Flarum 1.');
        }

        try {
            // How the 1.x migrations created the column.
            $this->database()->table('users')->whereNull('username_history')->update(['username_history' => '']);
            $schema->table('users', fn (Blueprint $table) => $table->binary('username_history')->nullable(false)->change());
            $this->assertFalse($this->historyIsNullable());

            $this->runMigration('2026_12_29_000000_make_username_history_nullable');

            $this->assertTrue($this->historyIsNullable());
            $this->assertSame(self::HISTORY, User::findOrFail(3)->username_history);

            $this->anonymize();

            $this->assertNull(User::findOrFail(2)->username_history);
        } finally {
            // Changing the schema commits the test's transaction on MySQL and MariaDB.
            if (!$this->historyIsNullable()) {
                $schema->table('users', fn (Blueprint $table) => $table->binary('username_history')->nullable()->change());
            }

            $this->database()->table('users')->where('username_history', '')->update(['username_history' => null]);
            $this->database()->table('username_requests')->delete();
            $this->database()->table('gdpr_erasure')->delete();
            $this->database()->table('access_tokens')->delete();
            $this->database()->table('users')->whereIn('id', [2, 3])->delete();
        }
    }

    private function historyIsNullable(): bool
    {
        $columns = array_column($this->database()->getSchemaBuilder()->getColumns('users'), 'nullable', 'name');

        return $columns['username_history'];
    }

    private function runMigration(string $name): void
    {
        (require __DIR__."/../../migrations/$name.php")['up']($this->database()->getSchemaBuilder());
    }

    #[Test]
    public function names_left_on_accounts_anonymized_earlier_are_cleaned_up(): void
    {
        $this->database()->table('users')->where('id', 2)->update(['anonymized' => true]);

        $this->runMigration('2026_12_29_000001_clear_name_data_of_anonymized_users');

        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
        $this->assertNull(User::findOrFail(2)->username_history);
        $this->assertSame(self::HISTORY, User::findOrFail(3)->username_history);
    }

    #[Test]
    public function erasing_removes_every_request_of_that_account_only(): void
    {
        $this->gdprDataType(UsernameRequests::class, 2)->delete();

        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
    }

    #[Test]
    public function export_holds_the_members_own_requests(): void
    {
        $export = $this->gdprDataType(UsernameRequests::class, 2)->export();

        $this->assertSame(['fof-username-request/requests.json'], array_keys($export));

        $requests = json_decode($export['fof-username-request/requests.json'], true);

        $this->assertSame(['RealName', 'Real Nick'], array_column($requests, 'requested_username'));
        $this->assertSame([false, true], array_column($requests, 'for_nickname'));
        $this->assertSame(['requested_username', 'for_nickname', 'status', 'reason', 'created_at'], array_keys($requests[1]));
        $this->assertSame('Too real', $requests[1]['reason']);
    }

    #[Test]
    public function export_is_empty_without_requests(): void
    {
        $this->assertNull($this->gdprDataType(UsernameRequests::class, 1)->export());
    }

    #[Test]
    public function requested_and_previous_names_are_declared_as_personal_data(): void
    {
        $keys = $this->app()->getContainer()->make(DataProcessor::class)->getPiiKeysWithExtensions();

        $this->assertSame('fof-username-request', $keys['requested_username'] ?? null);
        $this->assertSame('fof-username-request', $keys['username_history'] ?? null);
    }

    #[Test]
    public function the_data_type_is_described_to_admins(): void
    {
        $response = $this->send($this->request('GET', '/api/gdpr-datatypes', ['authenticatedAs' => 1]));
        $types = array_column(json_decode((string) $response->getBody(), true)['data'], 'attributes', 'id');

        $attributes = current(array_filter($types, fn (array $type) => ($type['extension'] ?? null) === 'fof-username-request'));

        $this->assertNotFalse($attributes, 'The data type is not listed.');
        $this->assertStringContainsString('requests', $attributes['exportDescription']);
        $this->assertStringNotContainsString('flarum-gdpr.', $attributes['exportDescription'].$attributes['anonymizeDescription']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function requests(): array
    {
        return ['username' => [1], 'nickname' => [2]];
    }

    #[Test]
    #[DataProvider('requests')]
    public function a_request_left_on_an_anonymized_account_cannot_be_approved(int $id): void
    {
        $this->database()->table('username_requests')->where('id', $id)->update(['status' => 'Sent']);
        $this->database()->table('users')->where('id', 2)->update(['anonymized' => true]);

        $response = $this->decide($id, 'Approved');

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('anonymized', (string) $response->getBody());
        $this->assertStringNotContainsString('fof-username-request.', (string) $response->getBody());

        $user = User::findOrFail(2);
        $this->assertSame('normal', $user->username);
        $this->assertNull($user->getAttribute('nickname'));
        $this->assertSame('Sent', UsernameRequest::findOrFail($id)->status);
    }

    #[Test]
    public function a_request_left_on_an_anonymized_account_can_be_rejected(): void
    {
        $this->database()->table('users')->where('id', 2)->update(['anonymized' => true]);

        $response = $this->decide(1, 'Rejected');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('Rejected', UsernameRequest::findOrFail(1)->status);
    }

    #[Test]
    #[DataProvider('decisions')]
    public function a_decision_is_refused_when_the_account_is_anonymized_meanwhile(string $status): void
    {
        $this->whileDeciding(fn () => $this->anonymize());

        $response = $this->decide(1, $status);

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('Anonymous1', User::findOrFail(2)->username);
        $this->assertNull(User::findOrFail(2)->username_history);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function decisions(): array
    {
        return ['approve' => ['Approved'], 'reject' => ['Rejected']];
    }

    /**
     * @param array<string, string|bool> $change
     */
    #[Test]
    #[DataProvider('changes')]
    public function an_approval_is_refused_when_the_request_changes_meanwhile(array $change): void
    {
        $this->whileDeciding(fn () => $this->database()->table('username_requests')->where('id', 1)->update($change));

        $response = $this->decide(1, 'Approved');

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertNotSame('Approved', UsernameRequest::findOrFail(1)->status);
    }

    /**
     * @return array<string, array{array<string, string|bool>}>
     */
    public static function changes(): array
    {
        return ['decided' => [['status' => 'Rejected']], 'another name' => [['requested_username' => 'Unseen']], 'nickname' => [['for_nickname' => true]]];
    }

    #[Test]
    public function a_request_submitted_while_the_account_is_anonymized_is_refused(): void
    {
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
            'json'            => ['data' => ['type' => 'username-requests', 'attributes' => ['requestedUsername' => 'NewName', 'forNickname' => false]], 'meta' => ['password' => 'too-obscure']],
        ]));

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([3], UsernameRequest::query()->pluck('id')->all());
    }
}
