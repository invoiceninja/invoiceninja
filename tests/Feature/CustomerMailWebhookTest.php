<?php

namespace Tests\Feature;

use App\Jobs\Mailgun\ProcessMailgunWebhook;
use App\Jobs\PostMark\ProcessPostmarkWebhook;
use App\Libraries\MultiDB;
use App\Models\Company;
use App\Models\SystemLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Postmark\Models\DynamicResponseModel;
use Postmark\PostmarkClient;
use Tests\MockAccountData;
use Tests\TestCase;

class CustomerMailWebhookTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
        config([
            'ninja.db.multi_db_enabled' => false,
            'ninja.environment' => 'hosted',
            'ninja.production' => true,
            'ninja.notification.slack' => false,
            'services.mailgun.webhook_signing_key' => 'platform-mg',
            'services.postmark.token' => 'platform-pm',
            'services.postmark-outlook.token' => 'platform-outlook',
        ]);
    }

    private function configure(string $provider): string
    {
        $settings = $this->company->settings;
        $settings->email_sending_method = "client_{$provider}";
        $settings->mailgun_webhook_signing_key = 'customer-mg';
        $settings->postmark_webhook_signing_key = 'customer-pm';
        $settings->postmark_secret = 'server-token';
        $this->company->settings = $settings;
        $this->company->save();

        return "/api/v1/{$provider}_webhook/{$this->company->company_key}";
    }

    private function mailgun(string $event = 'delivered', string $key = 'customer-mg', int $age = 0): array
    {
        $timestamp = (string) (time() - $age);
        $token = Str::random(50);

        return [
            'signature' => [
                'timestamp' => $timestamp,
                'token' => $token,
                'signature' => hash_hmac('sha256', $timestamp . $token, $key),
            ],
            'event-data' => [
                'id' => Str::random(24),
                'event' => $event,
                'timestamp' => time(),
                'tags' => [$this->company->company_key],
                'message' => ['headers' => ['message-id' => '<message@example.com>', 'from' => 'sender@example.com']],
                'delivery-status' => ['message' => 'Mailgun status'],
            ],
        ];
    }

    private function postmark(string $type = 'Delivery'): array
    {
        return [
            'RecordType' => $type,
            'MessageID' => 'message@example.com',
            'Tag' => $this->company->company_key,
            'Recipient' => 'client@example.com',
            'From' => 'sender@example.com',
        ] + ($type === 'Bounce' ? ['ID' => 123] : []);
    }

    private function postmarkBounce(): array
    {
        return [
            'Type' => 'Bounce',
            'ReceivedAt' => '2026-01-01T12:00:00Z',
            'Details' => ['BounceID' => 123],
        ];
    }

    public function test_mailgun_authentication_and_retries(): void
    {
        Bus::fake([ProcessMailgunWebhook::class]);
        $url = $this->configure('mailgun');
        $this->postJson($url, [])->assertStatus(406);
        $this->postJson($url, $this->mailgun(key: 'platform-mg'))->assertStatus(406);
        $this->postJson($url, $this->mailgun(age: 600))->assertStatus(406);
        $this->postJson($url . 'unknown', $this->mailgun())->assertStatus(406);

        $sample = $this->mailgun();
        $sample['event-data']['tags'] = ['different-company'];
        $this->postJson($url, $sample)->assertOk();
        Bus::assertNotDispatched(ProcessMailgunWebhook::class);

        $payload = $this->mailgun(age: 60);
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk();
        $payload['signature'] = $this->mailgun()['signature'];
        $this->postJson($url, $payload)->assertOk();
        Bus::assertDispatchedTimes(ProcessMailgunWebhook::class, 1);

        $shared = '/api/v1/mailgun_webhook';
        $this->postJson($shared, $this->mailgun(key: 'platform-mg', age: 60))->assertExactJson(['message' => 'Success']);
        $this->postJson($shared, $this->mailgun())->assertOk();
        Bus::assertDispatchedTimes(ProcessMailgunWebhook::class, 1);
        $this->postJson($shared, $this->mailgun(key: 'platform-mg'))->assertOk()->assertExactJson(['message' => 'Success.']);
        Bus::assertDispatchedTimes(ProcessMailgunWebhook::class, 2);
    }

    public function test_inbound_mailgun_still_uses_the_platform_signature(): void
    {
        $this->configure('mailgun');
        $url = '/api/v1/mailgun_inbound_webhook';
        $this->postJson($url, $this->mailgun()['signature'])->assertForbidden();

        // Authenticated, then rejected for the deliberately missing inbound message.
        $this->postJson($url, $this->mailgun(key: 'platform-mg')['signature'])->assertStatus(400);
    }

    public function test_postmark_authentication_and_retries(): void
    {
        Bus::fake([ProcessPostmarkWebhook::class]);
        $url = $this->configure('postmark');
        $data = $this->postmark();
        $this->postJson($url, $data)->assertForbidden();
        foreach (['platform-pm', 'server-token', 'wrong'] as $key) {
            $this->postJson($url, $data, ['X-API-SECURITY' => $key])->assertForbidden();
        }

        $headers = ['X-API-SECURITY' => 'customer-pm', 'X-PM-Webhook-Trace-Id' => 'trace-id'];
        $this->postJson($url, ['Tag' => 'test'] + $data, $headers)->assertOk();
        $this->postJson($url, [], $headers)->assertOk();
        Bus::assertNotDispatched(ProcessPostmarkWebhook::class);

        $this->postJson($url, $data, $headers)->assertOk();
        $this->postJson($url, $data, $headers)->assertOk();
        Bus::assertDispatchedTimes(ProcessPostmarkWebhook::class, 1);
        Bus::assertDispatched(ProcessPostmarkWebhook::class, function ($job) {
            return !str_contains(serialize($job), 'customer-pm') && !str_contains(serialize($job), 'server-token');
        });

        $this->postJson('/api/v1/postmark_webhook', $data, ['X-API-SECURITY' => 'platform-pm'])->assertOk();
        Bus::assertDispatchedTimes(ProcessPostmarkWebhook::class, 2);
    }

    public function test_shared_postmark_authentication_is_independent_of_the_signing_key(): void
    {
        Bus::fake([ProcessPostmarkWebhook::class]);
        $company_url = $this->configure('postmark');
        $url = '/api/v1/postmark_webhook';
        $headers = ['X-API-SECURITY' => 'server-token'];
        $this->postJson($url, $this->postmark(), ['X-API-SECURITY' => 'customer-pm'])->assertForbidden();
        $this->postJson($url, $this->postmark(), ['X-API-SECURITY' => 'other-token'])->assertForbidden();
        $this->postJson($url, $this->postmark(), $headers)->assertOk();

        $settings = $this->company->settings;
        $settings->postmark_webhook_signing_key = '';
        $this->company->settings = $settings;
        $this->company->save();

        $this->postJson($company_url, $this->postmark(), ['X-API-SECURITY' => 'customer-pm'])->assertForbidden();
        $this->postJson($company_url, $this->postmark(), $headers)->assertForbidden();
        $this->postJson($url, $this->postmark('Open'), $headers)->assertOk();
        Bus::assertDispatchedTimes(ProcessPostmarkWebhook::class, 2);
    }

    public function test_wrong_provider_and_free_accounts_are_rejected(): void
    {
        $url = $this->configure('postmark');
        $this->postJson(str_replace('postmark', 'mailgun', $url), $this->mailgun())->assertStatus(406);
        $this->account->plan = 'free';
        $this->account->save();
        $this->postJson($url, $this->postmark(), ['X-API-SECURITY' => 'customer-pm'])->assertForbidden();

        DB::enableQueryLog();
        (new ProcessMailgunWebhook($this->mailgun(key: 'platform-mg')))->handle();
        DB::disableQueryLog();
        $this->assertStringNotContainsString('_invitations', implode(' ', array_column(DB::getQueryLog(), 'query')));
    }

    public function test_rotation_and_removal_take_effect_immediately(): void
    {
        Bus::fake([ProcessMailgunWebhook::class]);
        $url = $this->configure('mailgun');
        $settings = $this->company->settings;
        $settings->mailgun_webhook_signing_key = 'rotated';
        $this->company->settings = $settings;
        $this->company->save();

        $this->postJson($url, $this->mailgun())->assertStatus(406);
        $this->postJson($url, $this->mailgun(key: 'rotated'))->assertOk();
        $settings->mailgun_webhook_signing_key = '';
        $this->company->settings = $settings;
        $this->company->save();
        $this->postJson($url, $this->mailgun(key: 'rotated'))->assertStatus(406);
        Bus::assertDispatchedTimes(ProcessMailgunWebhook::class, 1);
    }

    public function test_worker_uses_the_tagged_database_and_restores_the_previous_connection(): void
    {
        $this->configure('mailgun');
        $invitation = $this->invoice->invitations->first();
        $invitation->message_id = 'message@example.com';
        $invitation->saveQuietly();

        $original = MultiDB::$dbs;
        $db = config('database.default');
        config(['database.connections.empty_shard' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::connection('empty_shard')->statement('CREATE TABLE companies (company_key TEXT, deleted_at TEXT)');
        MultiDB::$dbs = ['empty_shard', $db];
        config(['ninja.db.multi_db_enabled' => true, 'database.default' => 'empty_shard']);
        try {
            (new ProcessMailgunWebhook($this->mailgun(), $this->company->company_key))->handle();
            $this->assertSame('empty_shard', config('database.default'));
            $this->assertSame('delivered', $invitation->fresh()->email_status);
        } finally {
            MultiDB::$dbs = $original;
            config(['database.default' => $db]);
        }
    }

    public function test_customer_history_never_retries_with_platform_credentials(): void
    {
        $client = \Mockery::mock('overload:'.PostmarkClient::class);
        $client->shouldReceive('__construct')->with('customer-api');
        $client->shouldReceive('getOutboundMessageDetails')->andThrow(new \RuntimeException('customer request failed'));
        $job = new ProcessPostmarkWebhook([], 'customer-api', $this->company->company_key);
        $this->expectExceptionMessage('customer request failed');
        $job->getRawMessage('customer-message');
    }

    public function test_mailgun_history_and_company_isolation(): void
    {
        $url = $this->configure('mailgun');
        $other = Company::factory()->create(['account_id' => $this->account->id]);
        [$first, $invitation] = $this->invoice->invitations()->orderBy('id')->get();
        $first->company_id = $other->id;
        $first->message_id = 'message@example.com';
        $first->saveQuietly();
        $invitation->message_id = $first->message_id;
        $invitation->saveQuietly();

        foreach (['failed' => 'bounced', 'delivered' => 'delivered', 'complained' => 'spam'] as $event => $status) {
            $this->postJson($url, $this->mailgun($event, age: 10))->assertOk();
            $this->assertSame($status, $invitation->fresh()->email_status);
        }

        $this->assertSame('Mailgun status', $invitation->fresh()->email_error);
        $this->assertNull($first->fresh()->email_status);
        $log = SystemLog::where('company_id', $this->company->id)->where('log->MessageID', $first->message_id)->sole();
        $this->assertSame(['failed', 'delivered', 'complained'], array_column($log->log['history']['events'], 'status'));
        $this->assertSame('', $log->log['history']['events'][0]['bounce_id']);
        $this->assertArrayNotHasKey('token', $log->log['signature']);
        $this->postJson($url, $this->mailgun('opened'))->assertOk();
        $this->assertNotNull($invitation->fresh()->opened_date);
        $this->assertSame('opened', $log->fresh()->log['history']['events'][3]['status']);
    }

    public function test_postmark_history_uses_only_the_customer_server_token(): void
    {
        $url = $this->configure('postmark');
        $invitation = $this->invoice->invitations->first();
        $invitation->message_id = 'message@example.com';
        $invitation->saveQuietly();

        $message = new DynamicResponseModel([
            'Recipients' => ['client@example.com'],
            'Subject' => 'Customer message',
            'MessageEvents' => [$this->postmarkBounce()],
        ]);
        $client = \Mockery::mock('overload:'.PostmarkClient::class);
        $client->shouldReceive('__construct')->with('server-token');
        $client->shouldReceive('getOutboundMessageDetails')->with($invitation->message_id)->andReturn($message);

        foreach (['SpamComplaint' => 'spam', 'Delivery' => 'delivered', 'Bounce' => 'bounced'] as $event => $status) {
            $this->postJson($url, $this->postmark($event), ['X-API-SECURITY' => 'customer-pm'])->assertOk();
            $this->assertSame($status, $invitation->fresh()->email_status);
        }

        $log = SystemLog::where('company_id', $this->company->id)->where('log->MessageID', $invitation->message_id)->sole();
        $this->assertSame('Customer message', $log->log['history']['subject']);
        $this->assertSame('', $log->log['history']['events'][0]['bounce_id']);
        $this->assertSame('Bounce', $log->log['RecordType']);

        $message['MessageEvents'] = [];
        $this->postJson($url, $this->postmark('Open'), ['X-API-SECURITY' => 'customer-pm'])->assertOk();
        $this->assertNotNull($invitation->fresh()->opened_date);
        $this->assertSame($log->log, $log->fresh()->log);
    }

    public function test_postmark_skips_empty_history_and_preserves_platform_bounces_during_an_outage(): void
    {
        $invitation = $this->invoice->invitations->first();
        $invitation->message_id = 'message@example.com';
        $invitation->saveQuietly();
        $headers = ['X-API-SECURITY' => 'platform-pm'];
        $url = '/api/v1/postmark_webhook';
        $message = new DynamicResponseModel(['Recipients' => ['client@example.com'], 'MessageEvents' => []]);
        $client = \Mockery::mock('overload:'.PostmarkClient::class);
        $client->shouldReceive('getOutboundMessageDetails')->andReturnUsing(function () use (&$message) {
            return $message ?? throw new \RuntimeException('Postmark unavailable');
        });

        $this->postJson($url, $this->postmark(), $headers)->assertOk();
        $this->assertSame('delivered', $invitation->fresh()->email_status);
        $logs = SystemLog::where('company_id', $this->company->id)->where('log->MessageID', $invitation->message_id);
        $this->assertFalse($logs->exists());

        $message['MessageEvents'] = [$this->postmarkBounce()];
        $this->postJson($url, $this->postmark('Bounce'), $headers)->assertOk();
        $log = $logs->sole();
        $this->assertSame(123, $log->log['history']['events'][0]['bounce_id']);

        $message = null;
        $this->postJson($url, $this->postmark('Open'), $headers)->assertOk();
        $this->assertNotNull($invitation->fresh()->opened_date);
        $this->assertSame($log->log, $log->fresh()->log);
    }
}
