<?php

namespace Tests\Unit\Services\ClientPortal;

use App\Http\Middleware\SetInviteDb;
use App\Http\Controllers\ClientPortal\InvitationController;
use App\Models\Company;
use App\Models\InvoiceInvitation;
use App\Services\ClientPortal\InvitationOtp;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class InvitationOtpTest extends TestCase
{
    private InvitationOtp $otp;
    private Repository $cache;
    private Request $request;
    private InvoiceInvitation $invitation;
    private array $queued_codes = [];
    private int $database_lookups = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 12:00:00 UTC');
        $container = new class extends Container {
            public function runningInConsole(): bool
            {
                return false;
            }

            public function abort($code, $message = '', array $headers = []): never
            {
                throw new HttpException($code, $message, null, $headers);
            }
        };
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $container->instance('config', new ConfigRepository([
            'app' => ['key' => 'isolated-test-key'],
            'database' => ['default' => 'tenant-a'],
            'ninja' => ['db' => ['multi_db_enabled' => true], 'app_url' => 'https://portal.test', 'hash_salt' => 'otp-test-salt'],
        ]));
        $translator = new Translator(new ArrayLoader(), 'en');
        $container->instance('translator', $translator);
        $container->instance('validator', new Factory($translator, $container));
        $this->cache = new Repository(new ArrayStore());
        $container->instance('cache', $this->cache);
        $container->instance('hash', new BcryptHasher(['rounds' => 4]));
        $container->instance('encrypter', new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));
        $container->instance(RateLimiter::class, new RateLimiter($this->cache));
        $this->request = Request::create('https://portal.test/client/pay/review-key');
        $this->request->setLaravelSession(new Store('otp-test', new ArraySessionHandler(120)));
        $container->instance('request', $this->request);
        $container->instance('session', $this->request->session());
        $guard = Mockery::mock(\Illuminate\Auth\SessionGuard::class);
        $guard->shouldReceive('getName')->andReturn('login_contact_test');
        $guard->shouldReceive('forgetUser')->andReturnSelf();
        $guard->shouldReceive('user')->andReturn(null)->byDefault();
        $auth = Mockery::mock(\Illuminate\Contracts\Auth\Factory::class);
        $auth->shouldReceive('guard')->with('contact')->andReturn($guard);
        $container->instance(\Illuminate\Contracts\Auth\Factory::class, $auth);
        $routes = new RouteCollection();
        $routes->add((new Route(['GET'], 'portal/invitation_otp/{challenge}', static fn () => null))->name('portal.invitation_otp.show'));
        $routes->add((new Route(['GET'], 'client/login/{company_key}', static fn () => null))->name('client.login'));
        foreach (['invoice' => 'invoices', 'quote' => 'quotes', 'credit' => 'credits', 'recurring_invoice' => 'recurring_invoices'] as $entity => $path) {
            $routes->add((new Route(['GET'], 'client/' . $path . '/{' . $entity . '}', static fn () => null))->name('client.' . $entity . '.show'));
        }
        $routes->add((new Route(['GET'], 'set_password', static fn () => null))->name('client.set_password_form'));
        $url_generator = new UrlGenerator($routes, $this->request);
        $container->instance('url', $url_generator);
        $container->instance('redirect', new Redirector($url_generator));

        $multi_db = Mockery::mock('alias:App\\Libraries\\MultiDB');
        $multi_db->shouldReceive('findAndSetDbByCompanyKey')->andReturn(true);
        $model = Mockery::mock('alias:App\\Models\\InvoiceInvitation', Model::class)->makePartial();
        $this->invitation = $this->makeInvitation();
        $model->shouldReceive('withTrashed')->andReturnSelf();
        $model->shouldReceive('where')->with('key', Mockery::type('string'))->andReturnSelf();
        $model->shouldReceive('with')->andReturnSelf();
        $model->shouldReceive('whereHas')->with(Mockery::type('string'), Mockery::type('Closure'))->andReturnSelf();
        $model->shouldReceive('firstOrFail')->andReturnUsing(function () {
            $this->database_lookups++;
            return $this->invitation;
        });
        $mail = Mockery::mock('alias:App\\Jobs\\Mail\\NinjaMailerJob');
        $mail->shouldReceive('dispatch')->andReturnUsing(function ($mail_object): void {
            $this->queued_codes[] = $mail_object->mailable->code;
            $this->assertSame($this->invitation->contact, $mail_object->to_user);
        });
        $this->otp = new InvitationOtp();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testAgeGateUsesSentDateAndDisabledDefault(): void
    {
        $this->invitation->company->settings = (object) [];
        $this->assertFalse($this->otp->requiresVerification($this->invitation));
        $this->assertNull($this->otp->gate($this->invitation, 'https://portal.test/client/pay/review-key'));
        $this->invitation->company->settings = (object) ['portal_link_otp_after_days' => 7];
        $this->invitation->sent_date = now()->subDays(7)->addSecond();
        $this->assertFalse($this->otp->requiresVerification($this->invitation));
        $this->advance(1);
        $this->assertTrue($this->otp->requiresVerification($this->invitation));
        $this->invitation->sent_date = null;
        $this->assertTrue($this->otp->requiresVerification($this->invitation));
    }

    public function testOpeningLinksAllocatesNoCacheAndSendsNoEmail(): void
    {
        for ($index = 0; $index < 10; $index++) {
            $challenge = $this->challenge();
            $payload = $this->otp->challengePayload($challenge);
            $this->assertFalse($this->otp->status($challenge, $payload)['sent']);
        }
        $this->assertSame([], $this->cache->getStore()->all());
        $this->assertSame([], $this->queued_codes);
        $this->assertSame(0, $this->database_lookups);
    }

    public function testBlockedResendPreservesCurrentCodeAndSuccessIsInvitationScopedAndSingleUse(): void
    {
        $challenge = $this->challenge();
        $this->otp->send($challenge);
        $payload = $this->otp->challengePayload($challenge);
        $this->assertSame(60, $this->otp->status($challenge, $payload)['resend_after']);
        $this->assertSame(600, $this->otp->status($challenge, $payload)['code_expires_in']);
        $this->assertSame(60, $this->assertHttpStatus(fn () => $this->otp->send($challenge), 429));
        $this->assertCount(1, $this->queued_codes);
        $this->assertSame(1, $this->database_lookups);
        $this->assertSame('https://portal.test/client/pay/review-key', $this->otp->verify($challenge, $this->queued_codes[0]));
        $this->assertInvalidCode($challenge, $this->queued_codes[0]);
        $this->assertNull($this->otp->gate($this->invitation, 'https://portal.test/client/pay/review-key'));
        $this->invitation->key = 'other-invitation';
        $this->assertNotNull($this->otp->gate($this->invitation, 'https://portal.test/client/pay/other-invitation'));
        $this->invitation->key = 'review-key';
        $this->advance(600);
        $this->assertNotNull($this->otp->gate($this->invitation, 'https://portal.test/client/pay/review-key'));
    }

    public function testResendReplacesCodeAcrossChallengesWithoutResettingFailures(): void
    {
        $first_challenge = $this->challenge();
        $this->otp->send($first_challenge);
        for ($index = 0; $index < 4; $index++) {
            $this->assertInvalidCode($first_challenge, '000000');
        }
        $this->advance(60);
        $second_challenge = $this->challenge();
        $this->otp->send($second_challenge);
        $this->assertNotSame($this->queued_codes[0], $this->queued_codes[1]);
        $this->assertTrue($this->otp->status($first_challenge, $this->otp->challengePayload($first_challenge))['superseded']);
        $this->assertInvalidCode($second_challenge, $this->queued_codes[0]);
        $this->assertHttpStatus(fn () => $this->otp->verify($second_challenge, $this->queued_codes[1]), 429);
        $this->assertHttpStatus(fn () => $this->otp->send($second_challenge), 429);
        $this->advance(540);
        $this->otp->verify($second_challenge, $this->queued_codes[1]);
    }

    public function testNewCodeCannotBeUsedOnAnOlderChallenge(): void
    {
        $first_challenge = $this->challenge();
        $this->otp->send($first_challenge);
        $this->advance(60);
        $second_challenge = $this->challenge();
        $this->otp->send($second_challenge);
        $this->assertInvalidCode($first_challenge, $this->queued_codes[0]);
        $this->assertInvalidCode($first_challenge, $this->queued_codes[1]);
        $this->otp->verify($second_challenge, $this->queued_codes[1]);
    }

    public function testMailboxQuotaSurvivesIpCompanyContactAndEmailCaseChanges(): void
    {
        $this->invitation = $this->makeInvitation('company-a', 'Finance@real.test');
        $this->otp->send($this->challenge());
        $this->request->server->set('REMOTE_ADDR', '203.0.113.2');
        $this->invitation = $this->makeInvitation('company-b', 'finance@real.test', 99);
        $this->assertSame(60, $this->assertHttpStatus(fn () => $this->otp->send($this->challenge()), 429));
        $this->assertCount(1, $this->queued_codes);
        $this->assertSame(1, $this->database_lookups);
    }

    public function testHourlyQuotaMatchesUiTimerAndResetsAfterOneHour(): void
    {
        for ($index = 0; $index < 5; $index++) {
            $this->otp->send($this->challenge());
            $this->advance(60);
        }
        $challenge = $this->challenge();
        $this->assertSame(3300, $this->assertHttpStatus(fn () => $this->otp->send($challenge), 429));
        $this->assertSame(3300, $this->otp->status($challenge, $this->otp->challengePayload($challenge))['resend_after']);
        $this->assertCount(5, $this->queued_codes);
        $this->advance(3300);
        $this->otp->send($this->challenge());
        $this->assertCount(6, $this->queued_codes);
    }

    public function testInvalidInputCountsTowardsVerificationLockoutAndDoesNotSendMail(): void
    {
        $challenge = $this->challenge();
        $this->otp->send($challenge);
        foreach (['', 'invalid', '1234567', '123456\n', '000000'] as $code) {
            $this->assertInvalidCode($challenge, $code);
        }
        $this->assertSame(600, $this->otp->status($challenge, $this->otp->challengePayload($challenge))['verify_after']);
        $this->assertSame(600, $this->assertHttpStatus(fn () => $this->otp->verify($challenge, $this->queued_codes[0]), 429));
        $this->advance(60);
        $this->assertSame(540, $this->assertHttpStatus(fn () => $this->otp->send($this->challenge()), 429));
        $this->assertCount(1, $this->queued_codes);
    }

    public function testExpiredCodeCanBeResentBeforeContextExpires(): void
    {
        $challenge = $this->challenge();
        $this->otp->send($challenge);
        $this->advance(600);
        $this->assertInvalidCode($challenge, $this->queued_codes[0]);
        $this->otp->send($challenge);
        $this->assertCount(2, $this->queued_codes);
        $this->otp->verify($challenge, $this->queued_codes[1]);
    }

    public function testTamperedAndExpiredContextsAreRejectedBeforeDatabaseLookup(): void
    {
        $challenge = $this->challenge();
        $this->assertHttpStatus(fn () => $this->otp->send('a' . substr($challenge, 1)), 404);
        $this->advance(1800);
        $this->assertHttpStatus(fn () => $this->otp->send($challenge), 403);
        $this->assertSame(0, $this->database_lookups);
        $this->assertSame([], $this->queued_codes);
    }

    public function testChangedContactEmailAndDeletedInvitationsCannotSend(): void
    {
        $challenge = $this->challenge();
        $this->invitation->contact->email = 'changed@real.test';
        $this->assertHttpStatus(fn () => $this->otp->send($challenge), 403);
        $this->invitation->contact->email = 'contact@real.test';
        $this->invitation->invoice->is_deleted = true;
        $this->assertHttpStatus(fn () => $this->otp->send($challenge), 404);
        $this->assertSame([], $this->queued_codes);
    }

    public function testTenantMiddlewarePreservesOnlyUnexpiredProofAndPaymentGateCanResume(): void
    {
        $challenge = $this->challenge();
        $this->otp->send($challenge);
        $this->otp->verify($challenge, $this->queued_codes[0]);
        $this->request->session()->put('portal_invitation_otp_verified.expired', now()->timestamp);
        $this->request->session()->put('old_auth', 'must-be-cleared');
        config(['ninja.db.multi_db_enabled' => false]);
        (new SetInviteDb())->handle($this->request, function ($request): void {
            $this->assertFalse($request->session()->has('old_auth'));
            $this->assertFalse($request->session()->has('portal_invitation_otp_verified.expired'));
            $this->assertNull($this->otp->gate($this->invitation, 'https://portal.test/client/pay/review-key'));
        });
    }

    public function testPaymentEntryChallengesBeforeRestoringContactOrCreatingLogin(): void
    {
        app()->instance(InvitationOtp::class, $this->otp);
        $response = (new InvitationController())->payInvoice($this->request, 'review-key');
        $this->assertStringContainsString('/portal/invitation_otp/', $response->getTargetUrl());
        $this->assertSame([], $this->queued_codes);
    }

    public function testPaymentEntryRequiresPasswordAndRemembersFullPaymentUrl(): void
    {
        $this->passwordProtectedInvitation();
        $this->request->query->set('source', 'email');
        $response = (new InvitationController())->payInvoice($this->request, 'review-key');
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertSame($this->request->fullUrl(), $query['intended']);
        $this->assertSame($this->request->fullUrl(), session('url.intended'));
    }

    public function testPaymentEntryWithoutPasswordStoresPaymentDestinationBeforeSetup(): void
    {
        $this->passwordProtectedInvitation();
        $this->invitation->contact->password = null;
        $response = (new InvitationController())->payInvoice($this->request, 'review-key');
        $this->assertStringStartsWith('https://portal.test/set_password?', $response->getTargetUrl());
        $this->assertSame($this->request->fullUrl(), session('url.intended'));
    }

    public function testInvoiceInvitationPreservesOriginalDestinationForLogin(): void
    {
        $this->passwordProtectedInvitation();
        $this->documentRequest('invoice');
        $this->invitation->invoice_id = 1;
        $this->invitation->contact->shouldReceive('trashed')->once()->andReturn(false);
        auth()->guard('contact')->shouldNotReceive('logout');
        $events = Mockery::mock(\Illuminate\Contracts\Events\Dispatcher::class);
        $events->shouldReceive('dispatch')->once();
        app()->instance('events', $events);
        $response = (new InvitationController())->invoiceRouter('review-key');
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertSame($this->request->fullUrl(), $query['intended']);
        $this->assertSame($query['intended'], session('url.intended'));
    }

    #[DataProvider('documentAgePolicies')]
    public function testDocumentEntryAppliesExistingAgePolicy(
        string $entity,
        string $router,
        int $days,
        ?int $age,
        bool $requires_otp
    ): void {
        $this->passwordProtectedInvitation();
        $this->documentRequest($entity);
        $invitation = $this->documentInvitation($entity);
        $invitation->company->settings = (object) ['portal_link_otp_after_days' => $days];
        $invitation->sent_date = $age === null ? null : now()->subSeconds($age);

        $guard = auth()->guard('contact');
        $guard->shouldNotReceive('logout');
        $guard->shouldNotReceive('loginUsingId');
        $events = Mockery::mock(\Illuminate\Contracts\Events\Dispatcher::class);
        app()->instance('events', $events);
        if ($requires_otp) {
            $invitation->contact->shouldNotReceive('trashed');
            $events->shouldNotReceive('dispatch');
        } else {
            $invitation->contact->shouldReceive('trashed')->once()->andReturn(false);
            $events->shouldReceive('dispatch')->once();
        }

        $response = (new InvitationController())->{$router}('review-key');
        if ($requires_otp) {
            $this->assertStringContainsString('/portal/invitation_otp/', $response->getTargetUrl());
            $payload = $this->otp->challengePayload(basename(parse_url($response->getTargetUrl(), PHP_URL_PATH)));
            $this->assertSame($entity, $payload['entity']);
            $this->assertSame($this->request->fullUrl(), $payload['return_url']);
        } else {
            $this->assertStringStartsWith('https://portal.test/client/login/', $response->getTargetUrl());
            $this->assertSame($this->request->fullUrl(), session('url.intended'));
        }
        $this->assertSame([], $this->queued_codes);
    }

    public static function documentAgePolicies(): array
    {
        $cases = [];
        foreach (self::documentEntries() as [$entity, $router]) {
            foreach ([
                'disabled' => [0, 864000, false],
                'fresh' => [1, 86399, false],
                'threshold' => [1, 86400, true],
                'old' => [1, 172800, true],
                'undated' => [1, null, true],
            ] as $policy => [$days, $age, $requires_otp]) {
                $cases[$entity . ':' . $policy] = [$entity, $router, $days, $age, $requires_otp];
            }
        }
        return $cases;
    }

    #[DataProvider('documentEntries')]
    public function testPasswordOffDocumentEntryRetainsProofAndQueryOnReopening(string $entity, string $router): void
    {
        $this->passwordProtectedInvitation(false);
        $this->documentRequest($entity);
        $invitation = $this->documentInvitation($entity);
        $invitation->company->settings = (object) ['portal_link_otp_after_days' => 1];
        $invitation->viewed_date = '2026-12-01';
        $invitation->contact->shouldReceive('trashed')->twice()->andReturn(false);

        $challenge = basename(parse_url($this->otp->gate($invitation, $this->request->fullUrl())->getTargetUrl(), PHP_URL_PATH));
        $this->otp->send($challenge);
        $this->otp->verify($challenge, $this->queued_codes[0]);
        $verified_invitations = session('portal_invitation_otp_verified');
        session()->put('portal_invitation_otp_verified.expired', now()->timestamp);
        $guard = auth()->guard('contact');
        $guard->shouldNotReceive('logout');
        $guard->shouldReceive('loginUsingId')->with(7, true)->twice()->andReturn(true);
        $events = Mockery::mock(\Illuminate\Contracts\Events\Dispatcher::class);
        $events->shouldReceive('dispatch')->twice();
        app()->instance('events', $events);

        foreach ([1, 2] as $visit) {
            $response = (new InvitationController())->{$router}('review-key');
            parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
            $this->assertSame('email', $query['source']);
            $this->assertSame('fullscreen', $query['mode']);
            $this->assertSame((new InvitationController())->encodePrimaryKey(1), basename(parse_url($response->getTargetUrl(), PHP_URL_PATH)));
            $this->assertSame($verified_invitations, session('portal_invitation_otp_verified'));
            $this->assertSame('tenant-a', session('contact_auth_db'));
        }

        $this->advance(600);
        $response = (new InvitationController())->{$router}('review-key');
        $this->assertStringContainsString('/portal/invitation_otp/', $response->getTargetUrl());
        $this->assertCount(1, $this->queued_codes);
    }

    #[DataProvider('documentEntries')]
    public function testPasswordLoginCanResumeTheDocumentInvitation(string $entity, string $router): void
    {
        $this->passwordProtectedInvitation();
        $this->documentRequest($entity);
        $invitation = $this->documentInvitation($entity);
        $invitation->company->settings = (object) ['portal_link_otp_after_days' => 1];
        $invitation->viewed_date = '2026-12-01';
        $invitation->contact->shouldReceive('trashed')->twice()->andReturn(false);
        $guard = auth()->guard('contact');
        $guard->shouldNotReceive('logout');
        $guard->shouldNotReceive('loginUsingId');
        $events = Mockery::mock(\Illuminate\Contracts\Events\Dispatcher::class);
        $events->shouldReceive('dispatch')->twice();
        app()->instance('events', $events);

        $challenge = basename(parse_url($this->otp->gate($invitation, $this->request->fullUrl())->getTargetUrl(), PHP_URL_PATH));
        $this->otp->send($challenge);
        $this->otp->verify($challenge, $this->queued_codes[0]);
        $verified_invitations = session('portal_invitation_otp_verified');

        $controller = new InvitationController();
        $response = $controller->{$router}('review-key');
        $this->assertStringContainsString('/client/login/', $response->getTargetUrl());
        $this->assertSame($this->request->fullUrl(), session('url.intended'));

        $guard->shouldReceive('user')->andReturn($invitation->contact);
        session()->put(['login_contact_test' => 7, 'contact_auth_db' => 'tenant-a']);
        config(['ninja.db.multi_db_enabled' => false]);
        $response = (new SetInviteDb())->handle($this->request, fn () => $controller->{$router}('review-key'));
        $this->assertSame((new InvitationController())->encodePrimaryKey(1), basename(parse_url($response->getTargetUrl(), PHP_URL_PATH)));
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertSame('email', $query['source']);
        $this->assertSame($verified_invitations, session('portal_invitation_otp_verified'));
    }

    public static function documentEntries(): array
    {
        return [
            ['invoice', 'invoiceRouter'],
            ['quote', 'quoteRouter'],
            ['credit', 'creditRouter'],
            ['recurring_invoice', 'recurringRouter'],
        ];
    }

    #[DataProvider('passwordSetupActions')]
    public function testPasswordSetupRechecksOtpBeforeRenderingOrAuthenticating(string $method, bool $expired_proof): void
    {
        $this->passwordProtectedInvitation();
        $this->invitation->contact->password = null;
        $this->invitation->contact->shouldNotReceive('save');
        $this->invitation->company->settings = (object) ['portal_link_otp_after_days' => 1];
        auth()->guard('contact')->shouldNotReceive('loginUsingId');
        if ($expired_proof) {
            $challenge = $this->challenge();
            $this->otp->send($challenge);
            $this->otp->verify($challenge, $this->queued_codes[0]);
            $this->advance(600);
        }
        $this->request->replace([
            'entity_type' => 'invoice',
            'invitation_key' => 'review-key',
            'hash' => hash_hmac('sha256', 'review-key', config('app.key')),
            'password' => 'new-client-password',
        ]);
        $destination = 'https://portal.test/client/invoice/review-key?source=email';
        session()->put('url.intended', $destination);

        $response = (new InvitationController())->{$method}($this->request);
        $this->assertStringContainsString('/portal/invitation_otp/', $response->getTargetUrl());
        $payload = $this->otp->challengePayload(basename(parse_url($response->getTargetUrl(), PHP_URL_PATH)));
        $this->assertSame($destination, $payload['return_url']);
        $this->assertCount($expired_proof ? 1 : 0, $this->queued_codes);
    }

    public static function passwordSetupActions(): array
    {
        return [
            ['setPasswordForm', false],
            ['setPasswordForm', true],
            ['handlePasswordSet', false],
            ['handlePasswordSet', true],
        ];
    }

    #[DataProvider('documentEntries')]
    public function testFirstPasswordSetupResumesTheOriginalDocument(string $entity, string $router): void
    {
        $this->passwordProtectedInvitation();
        $this->documentRequest($entity);
        $invitation = $this->documentInvitation($entity);
        $invitation->company->settings = (object) ['portal_link_otp_after_days' => 1];
        $invitation->contact->password = null;
        $invitation->contact->shouldReceive('save')->once()->andReturn(true);
        $invitation->contact->shouldReceive('trashed')->once()->andReturn(false);
        $invitation->viewed_date = '2026-12-01';
        $guard = auth()->guard('contact');
        $guard->shouldNotReceive('logout');
        $guard->shouldReceive('loginUsingId')->with(7, true)->once()->andReturn(true);
        $events = Mockery::mock(\Illuminate\Contracts\Events\Dispatcher::class);
        $events->shouldReceive('dispatch')->once();
        app()->instance('events', $events);

        $destination = $this->request->fullUrl();
        $challenge = basename(parse_url($this->otp->gate($invitation, $destination)->getTargetUrl(), PHP_URL_PATH));
        $this->otp->send($challenge);
        $this->otp->verify($challenge, $this->queued_codes[0]);
        $verified_invitations = session('portal_invitation_otp_verified');
        $this->request->replace([
            'entity_type' => $entity,
            'invitation_key' => 'review-key',
            'hash' => hash_hmac('sha256', 'review-key', config('app.key')),
            'password' => 'new-client-password',
        ]);
        session()->put('url.intended', $destination);

        $controller = new InvitationController();
        $response = $controller->handlePasswordSet($this->request);
        $this->assertSame($destination, $response->getTargetUrl());
        $this->assertSame($verified_invitations, session('portal_invitation_otp_verified'));
        $this->assertSame('tenant-a', session('contact_auth_db'));

        $guard->shouldReceive('user')->andReturn($invitation->contact);
        $this->documentRequest($entity);
        $response = $controller->{$router}('review-key');
        $this->assertSame((new InvitationController())->encodePrimaryKey(1), basename(parse_url($response->getTargetUrl(), PHP_URL_PATH)));
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertSame('email', $query['source']);
        $this->assertCount(1, $this->queued_codes);
    }

    #[DataProvider('paymentPasswordModes')]
    public function testPaymentEntryContinuesToInstantPaymentAndRetainsProof(bool $password_required): void
    {
        $this->passwordProtectedInvitation($password_required);
        $contact = $this->invitation->contact;
        $contact->shouldReceive('trashed')->once()->andReturn(false);
        $guard = auth()->guard('contact');
        if ($password_required) {
            $guard->shouldReceive('user')->once()->andReturn($contact);
            $guard->shouldNotReceive('loginUsingId');
        } else {
            $guard->shouldReceive('loginUsingId')->with(7, true)->once()->andReturn(true);
        }
        $client = $contact->client;
        $client->shouldReceive('currency')->andReturn((object) ['precision' => 2]);
        $client->shouldReceive('requiresDocuNinjaSigning')->andReturn(false);
        $client->shouldReceive('requiresSignature')->andReturn(false);
        $client_service = Mockery::mock();
        $client_service->shouldReceive('getPaymentMethods')->with(50.0)->andReturn([
            ['company_gateway_id' => 'gateway-key', 'gateway_type_id' => 1],
        ]);
        $client->shouldReceive('service')->andReturn($client_service);
        $this->invitation->viewed_date = '2026-12-01';
        $this->invitation->invoice->partial = 0;
        $this->invitation->invoice->balance = 50;
        $this->invitation->invoice->hashed_id = 'invoice-id';
        $events = Mockery::mock(\Illuminate\Contracts\Events\Dispatcher::class);
        $events->shouldReceive('dispatch')->once();
        app()->instance('events', $events);
        $payment = Mockery::mock('overload:App\\Services\\ClientPortal\\InstantPayment');
        $payment->shouldReceive('run')->once()->andReturn(new \Illuminate\Http\RedirectResponse('/checkout'));
        session()->put('contact_auth_db', 'tenant-a');
        $this->invitation->company->settings = (object) ['portal_link_otp_after_days' => 1];
        $challenge = $this->challenge();
        $this->otp->send($challenge);
        $this->otp->verify($challenge, $this->queued_codes[0]);
        $verified_invitations = session('portal_invitation_otp_verified');
        if (!$password_required) {
            session()->put('portal_invitation_otp_verified.expired', now()->timestamp);
        }

        $response = (new InvitationController())->payInvoice($this->request, 'review-key');
        $this->assertSame('/checkout', $response->getTargetUrl());
        $this->assertSame('tenant-a', session('contact_auth_db'));
        $this->assertSame($verified_invitations, session('portal_invitation_otp_verified'));
        $this->assertSame([['invoice_id' => 'invoice-id', 'amount' => 50.0]], $this->request->input('payable_invoices'));
    }

    public static function paymentPasswordModes(): array
    {
        return [[true], [false]];
    }

    public function testDifferentAuthenticatedContactMustLoginForPaymentInvitation(): void
    {
        $this->passwordProtectedInvitation();
        auth()->guard('contact')->shouldReceive('user')->once()->andReturn((object) ['id' => 99]);
        $response = (new InvitationController())->payInvoice($this->request, 'review-key');
        $this->assertStringStartsWith('https://portal.test/client/login/company-a?', $response->getTargetUrl());
        $this->assertSame($this->request->fullUrl(), session('url.intended'));
    }

    public function testTenantMiddlewareRetainsAuthenticatedSessionOnlyInOriginalDatabase(): void
    {
        config(['ninja.db.multi_db_enabled' => false]);
        session()->put(['login_contact_test' => 7, 'contact_auth_db' => 'tenant-a', 'old_auth' => 'discard']);
        (new SetInviteDb())->handle($this->request, function (): void {
            $this->assertSame(7, session('login_contact_test'));
            $this->assertSame('tenant-a', session('contact_auth_db'));
            $this->assertNull(session('old_auth'));
        });
        config(['database.default' => 'tenant-b']);
        (new SetInviteDb())->handle($this->request, function (): void {
            $this->assertNull(session('login_contact_test'));
            $this->assertNull(session('contact_auth_db'));
        });
    }

    public function testPasswordSetupReturnsToPaymentAndRetainsOtpProof(): void
    {
        $this->passwordProtectedInvitation();
        $this->invitation->contact->password = null;
        $this->invitation->contact->shouldReceive('save')->once()->andReturn(true);
        $this->invitation->viewed_date = '2026-12-01';
        auth()->guard('contact')->shouldReceive('loginUsingId')->with(7, true)->once()->andReturn(true);
        $this->request->replace([
            'entity_type' => 'invoice',
            'invitation_key' => 'review-key',
            'hash' => hash_hmac('sha256', 'review-key', config('app.key')),
            'password' => 'new-client-password',
        ]);
        $destination = 'https://portal.test/client/pay/review-key?source=email';
        session()->put('url.intended', $destination);
        session()->put('portal_invitation_otp_verified', ['valid' => now()->addMinutes(10)->timestamp, 'expired' => now()->timestamp]);
        session()->put('unrelated', 'discard');

        $response = (new InvitationController())->handlePasswordSet($this->request);
        $this->assertSame($destination, $response->getTargetUrl());
        $this->assertNull(session('url.intended'));
        $this->assertNull(session('unrelated'));
        $this->assertSame(['valid' => now()->addMinutes(10)->timestamp], session('portal_invitation_otp_verified'));
        $this->assertSame('tenant-a', session('contact_auth_db'));
    }

    private function passwordProtectedInvitation(bool $password_required = true): void
    {
        $client = Mockery::mock();
        $client->is_deleted = false;
        $client->shouldReceive('getSetting')->with('enable_client_portal_password')->andReturn($password_required);
        $this->invitation->invoice->client = $client;
        $contact = Mockery::mock(\App\Models\ClientContact::class)->makePartial();
        $contact->id = 7;
        $contact->email = 'contact@real.test';
        $contact->password = 'existing-password';
        $contact->setRelation('company', $this->invitation->company);
        $contact->setRelation('client', $client);
        $contact->shouldNotReceive('restore');
        $this->invitation->setRelation('contact', $contact);
        $this->invitation->company->settings = (object) ['portal_link_otp_after_days' => 0];
        app()->instance(InvitationOtp::class, $this->otp);
    }

    private function documentRequest(string $entity): void
    {
        $request = Request::create('https://portal.test/client/' . $entity . '/review-key?source=email&mode=fullscreen&' . $entity . '=untrusted');
        $request->setLaravelSession($this->request->session());
        $this->request = $request;
        app()->instance('request', $request);
        app('url')->setRequest($request);
    }

    private function documentInvitation(string $entity): Model
    {
        if ($entity === 'invoice') {
            $this->invitation->invoice_id = 1;
            return $this->invitation;
        }

        $invitation_class = match ($entity) {
            'quote' => \App\Models\QuoteInvitation::class,
            'credit' => \App\Models\CreditInvitation::class,
            'recurring_invoice' => \App\Models\RecurringInvoiceInvitation::class,
        };
        $model = Mockery::mock('alias:' . $invitation_class, Model::class)->makePartial();
        $invitation = clone $model;
        $invitation->setRawAttributes(['key' => 'review-key', 'sent_date' => '2020-01-01', $entity . '_id' => 1]);
        $invitation->shouldReceive('getEntityString')->andReturn($entity);
        $invitation->shouldReceive('trashed')->andReturn(false);
        $invitation->setRelation('company', $this->invitation->company);
        $invitation->setRelation('contact', $this->invitation->contact);
        $invitation->setRelation($entity, $this->invitation->invoice);
        $model->shouldReceive('withTrashed', 'with', 'where', 'whereHas')->andReturnSelf();
        $model->shouldReceive('firstOrFail')->andReturn($invitation);
        return $invitation;
    }

    private function makeInvitation(string $company_key = 'company-a', string $email = 'contact@real.test', int $contact_id = 7): InvoiceInvitation
    {
        $company = (new Company())->forceFill(['company_key' => $company_key, 'is_disabled' => false, 'settings' => (object) ['portal_link_otp_after_days' => 7]]);
        // Keep fixture attributes independent of the static query mock.
        $invitation = clone Mockery::fetchMock(InvoiceInvitation::class);
        $invitation->shouldReceive('getEntityString')->andReturn('invoice');
        $invitation->shouldReceive('trashed')->andReturn(false);
        $invitation->setRawAttributes(['key' => 'review-key', 'sent_date' => '2020-01-01']);
        $invitation->setRelation('company', $company);
        $invitation->setRelation('contact', (object) ['id' => $contact_id, 'email' => $email, 'client' => (object) ['is_deleted' => false]]);
        $invitation->setRelation('invoice', (object) ['is_deleted' => false]);
        return $invitation;
    }

    private function challenge(): string
    {
        return basename(parse_url($this->otp->gate($this->invitation, 'https://portal.test/client/pay/review-key')->getTargetUrl(), PHP_URL_PATH));
    }

    private function advance(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    private function assertHttpStatus(callable $callback, int $status): int
    {
        try {
            $callback();
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
            return (int) ($exception->getHeaders()['Retry-After'] ?? 0);
        }
        $this->fail('Expected HTTP ' . $status);
    }

    private function assertInvalidCode(string $challenge, string $code): void
    {
        try {
            $this->otp->verify($challenge, $code);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
            return;
        }
        $this->fail('The code should be rejected.');
    }
}
