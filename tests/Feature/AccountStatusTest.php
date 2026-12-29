<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Notifications\Ninja\GenericNinjaAdminNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AccountStatusTest extends TestCase
{
    use DatabaseTransactions;

    private const ACCOUNT_STATUS_JOB = '\\Modules\\Admin\\Jobs\\Account\\AccountStatus';

    public function createApplication()
    {
        $app = parent::createApplication();

        // The job reads its admin company on this connection; share the fixture transaction.
        $app['config']->set('database.default', 'db-ninja-01');

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ninja.environment' => 'hosted',
            'ninja.notification.slack' => 'https://hooks.slack.test/account-status',
        ]);

        if(! class_exists(self::ACCOUNT_STATUS_JOB)) {
            $this->markTestSkipped('Admin module is not installed.');
        }
        
    }

    public function testItNotifiesWithinTheReviewWindow(): void
    {
        Notification::fake();

        [$account, $account_created_at] = $this->makeContext(now()->subMinutes(4));

        $this->handle($account, $account_created_at);

        Notification::assertSentOnDemand(GenericNinjaAdminNotification::class);
    }

    public function testItDoesNotNotifyOutsideTheReviewWindow(): void
    {
        Notification::fake();

        [$account, $account_created_at] = $this->makeContext(now()->subMinutes(6));

        $this->handle($account, $account_created_at);

        Notification::assertNothingSent();
    }

    public function testItDoesNotNotifyWithoutTheCapturedAccountTimestamp(): void
    {
        Notification::fake();

        [$account] = $this->makeContext(now()->subMinutes(4));

        $this->handle($account, 0);

        Notification::assertNothingSent();
    }

    private function handle(Account $account, int $account_created_at): void
    {
        if (! class_exists(self::ACCOUNT_STATUS_JOB)) {
            $this->markTestSkipped('Admin module is not installed.');
        }

        $job_class = self::ACCOUNT_STATUS_JOB;

        (new $job_class(
            (string) $account->key,
            $account_created_at
        ))->handle();
    }

    private function makeContext(mixed $account_created_at): array
    {
        $account = Account::factory()->create([
            'created_at' => now(),
            'is_flagged' => false,
            'is_trial' => true,
            'plan' => 'pro',
            'plan_expires' => now()->addDays(14)->toDateString(),
            'plan_paid' => null,
        ]);

        $company = Company::factory()->create(['account_id' => $account->id]);
        $account->default_company_id = $company->id;
        $account->save();

        config(['ninja.ninja_default_company_id' => $company->id]);

        return [$account->fresh(), $this->formatTimestamp($account_created_at)];
    }

    private function formatTimestamp(mixed $value): int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        return $value ? (int) $value : 0;
    }
}
