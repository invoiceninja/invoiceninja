<?php

namespace Tests\Feature\ClientPortal;

use App\Http\Middleware\SetInviteDb;
use App\Http\Middleware\ThrottlePortalOtp;
use App\Jobs\Mail\NinjaMailerJob;
use App\Models\Company;
use App\Models\InvoiceInvitation;
use App\Services\ClientPortal\InvitationOtp;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Mockery;

class InvitationOtpFlowTest extends TestCase
{
    public function createApplication()
    {
        $app = require __DIR__ . '/../../../bootstrap/app.php';
        \Tests\ParallelDatabase::configure($app);
        $app->instance('routes.cached', false);
        $app->afterBootstrapping(LoadConfiguration::class, function ($app): void {
            $app->instance('env', 'testing');
            $app['config']->set([
                'app.env' => 'testing',
                'cache.default' => 'array',
                'cache.limiter' => 'array',
                'session.driver' => 'array',
                'session.domain' => null,
                'ninja.db.multi_db_enabled' => false,
                'ninja.testvars.travis' => true,
                'beacon.enabled' => false,
            ]);
        });
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 12:00:00 UTC');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testSendLimitCountsInvalidContextsAcrossChallengesAndResetsAfterSixtySeconds(): void
    {
        for ($index = 0; $index < 10; $index++) {
            $this->postJson('/portal/invitation_otp/invalid-' . $index . '/send')->assertNotFound();
        }
        $this->post('/portal/invitation_otp/another-invalid/send')->assertStatus(429)->assertHeader('Retry-After', '60');
        $this->getJson('/portal/invitation_otp/another-invalid')->assertNotFound();
        $this->postJson('/portal/invitation_otp/another-invalid/verify', ['code' => '123456'])->assertNotFound();
        Carbon::setTestNow(now()->addSeconds(60));
        $this->postJson('/portal/invitation_otp/another-invalid/send')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function testIndependentIpsHaveIndependentRequestBudgets(): void
    {
        for ($index = 0; $index < 10; $index++) {
            $this->postJson('/portal/invitation_otp/invalid/send')->assertNotFound();
        }
        $this->postJson('/portal/invitation_otp/invalid/send')->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson('/portal/invitation_otp/invalid/send')->assertNotFound();
    }

    public function testDocumentAndPaymentIngressShareTheEarlyRequestBudget(): void
    {
        $entries = ['invoice', 'quote', 'credit', 'recurring_invoice', 'pay'];
        foreach ($entries as $entity) {
            $route = Route::getRoutes()->match(Request::create('/client/' . $entity . '/probe'));
            $middleware = app('router')->gatherRouteMiddleware($route);
            $throttle_index = array_search(ThrottlePortalOtp::class . ':portal-otp-entry', $middleware);
            $this->assertNotFalse($throttle_index);
            $this->assertLessThan(array_search(StartSession::class, $middleware), $throttle_index);
            $this->assertLessThan(array_search(SetInviteDb::class, $middleware), $throttle_index);
        }

        $tenant_middleware = Mockery::mock(SetInviteDb::class);
        $tenant_middleware->shouldReceive('handle')->times(30)->andReturn(response('admitted'));
        $this->app->instance(SetInviteDb::class, $tenant_middleware);
        for ($index = 0; $index < 30; $index++) {
            $this->get('/client/' . $entries[$index % count($entries)] . '/invitation-' . $index)->assertOk();
        }
        $this->get('/client/pay/another-invitation')->assertStatus(429);
    }

    public function testFormShowsAuthoritativeTimersAndRejectedResendKeepsCodeUsable(): void
    {
        $request = Request::create('http://localhost/client/pay/review-key');
        $request->setLaravelSession(app('session')->driver());
        $this->app->instance('request', $request);
        $company = (new Company())->forceFill(['company_key' => 'company-a', 'is_disabled' => false, 'settings' => (object) ['portal_link_otp_after_days' => 7]]);
        $invitation = new InvoiceInvitation();
        $invitation->setRawAttributes(['key' => 'review-key', 'sent_date' => '2020-01-01']);
        $invitation->setRelation('company', $company);
        $invitation->setRelation('contact', (object) ['id' => 7, 'email' => 'contact@real.test']);
        $otp = new InvitationOtp();
        $challenge_url = $otp->gate($invitation, 'http://localhost/client/pay/review-key')->getTargetUrl();
        $challenge = basename(parse_url($challenge_url, PHP_URL_PATH));
        $service = Mockery::mock(InvitationOtp::class)->makePartial();
        $service->shouldReceive('resolve')->andReturn([$otp->challengePayload($challenge), $invitation]);
        $this->app->instance(InvitationOtp::class, $service);

        $this->get($challenge_url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('data-resend-after="0"', false)->assertSee('name="_token"', false);
        Queue::assertNothingPushed();
        $this->post($challenge_url . '/send')->assertRedirect($challenge_url);
        Queue::assertPushed(NinjaMailerJob::class, 1);
        $this->post($challenge_url . '/send')->assertStatus(429)->assertHeader('Retry-After', '60')
            ->assertSee('data-resend-after="60"', false)->assertSee('data-code-expires-in="600"', false);
        Queue::assertPushed(NinjaMailerJob::class, 1);

        $code = Queue::pushed(NinjaMailerJob::class)->first()->nmo->mailable->code;
        $this->post($challenge_url . '/verify', ['code' => 'bad'])->assertRedirect($challenge_url)->assertSessionHasErrors('code');
        $this->post($challenge_url . '/verify', ['code' => $code])->assertRedirect('http://localhost/client/pay/review-key');
        $this->assertNotEmpty(session('portal_invitation_otp_verified'));
    }

    public function testSendRequiresCsrf(): void
    {
        $this->app->instance('env', 'local');
        $this->postJson('/portal/invitation_otp/invalid/send')->assertRedirect()->assertSessionHas('message');
        Queue::assertNothingPushed();
    }
}
