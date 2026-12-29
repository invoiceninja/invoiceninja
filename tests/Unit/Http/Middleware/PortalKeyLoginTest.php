<?php

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\ContactKeyLogin;
use App\Http\Middleware\VendorContactKeyLogin;
use App\Models\Company;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class PortalKeyLoginTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    public static function keyLoginCases(): iterable
    {
        foreach (['client', 'vendor'] as $portal_type) {
            foreach ([false, true] as $multi_db) {
                foreach ([false, true, null] as $key_login_enabled) {
                    yield "$portal_type multi_db=" . (int) $multi_db . ' enabled=' . var_export($key_login_enabled, true)
                        => [$portal_type, $multi_db, $key_login_enabled, false, 'key_login'];
                }
            }

            foreach ([false, true] as $key_login_enabled) {
                yield "$portal_type fallback enabled=" . (int) $key_login_enabled
                    => [$portal_type, false, $key_login_enabled, false, 'payment'];
            }
        }

        foreach ([false, true] as $multi_db) {
            yield 'client password enabled multi_db=' . (int) $multi_db
                => ['client', $multi_db, true, true, 'key_login'];
        }
    }

    #[DataProvider('keyLoginCases')]
    public function testKeyLoginRespectsCompanySettings(string $portal_type, bool $multi_db, ?bool $key_login_enabled, bool $password_enabled, string $route_segment): void
    {
        $can_login = $key_login_enabled === true && !($portal_type === 'client' && $password_enabled);
        $response = $this->portalResponse($portal_type, $multi_db, $key_login_enabled, $password_enabled, $route_segment, $can_login);

        $expected_path = $can_login ? '/allowed-destination' : ($portal_type === 'client' ? '/client/login/company-key' : '/vendors');
        $this->assertSame('https://portal.test' . $expected_path, $response->getTargetUrl());
    }

    public static function magicLinkCases(): iterable
    {
        foreach (['client', 'vendor'] as $portal_type) {
            foreach ([false, true] as $multi_db) {
                yield "$portal_type multi_db=" . (int) $multi_db => [$portal_type, $multi_db];
            }
        }
    }

    #[DataProvider('magicLinkCases')]
    public function testMagicLinksWorkWhenKeyLoginIsDisabled(string $portal_type, bool $multi_db): void
    {
        $response = $this->portalResponse($portal_type, $multi_db, false, false, 'magic_link', true);

        $this->assertSame('https://portal.test/allowed-destination', $response->getTargetUrl());
    }

    private function portalResponse(string $portal_type, bool $multi_db, ?bool $key_login_enabled, bool $password_enabled, string $route_segment, bool $can_login): RedirectResponse
    {
        $container = new Container();
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        class_alias(Auth::class, 'Auth');
        $container->instance('config', new ConfigRepository(['ninja' => ['db' => ['multi_db_enabled' => $multi_db]]]));

        $guard_name = $portal_type === 'client' ? 'contact' : 'vendor';
        $guard = Mockery::mock(SessionGuard::class);
        $guard->shouldReceive('check')->andReturn(false);
        if ($can_login) {
            $guard->shouldReceive('loginUsingId')->once()->with(7, true)->andReturn(true);
        } else {
            $guard->shouldNotReceive('loginUsingId');
        }
        $auth = Mockery::mock(AuthManager::class);
        $auth->shouldReceive('guard')->with($guard_name)->andReturn($guard);
        $container->instance('auth', $auth);
        $container->instance(Factory::class, $auth);

        $settings = (object) ['enable_client_portal_password' => $password_enabled];
        if ($key_login_enabled !== null) {
            $settings->enable_portal_key_login = $key_login_enabled;
        }
        $contact = Mockery::mock();
        $contact->id = 7;
        $contact->email = 'contact@example.test';
        $contact->company = (new Company())->forceFill(['company_key' => 'company-key', 'settings' => $settings]);
        $contact->shouldReceive('save')->zeroOrMoreTimes();
        $contact_model = Mockery::mock('alias:App\\Models\\' . ($portal_type === 'client' ? 'ClientContact' : 'VendorContact'));
        $contact_model->shouldReceive('query')->andReturnSelf();
        $contact_model->shouldReceive('with')->with('company')->andReturnSelf();
        $contact_model->shouldReceive('where')->with('contact_key', 'review-key')->andReturnSelf();
        $contact_model->shouldReceive('where')->with('email', $contact->email)->andReturnSelf();
        $contact_model->shouldReceive('where')->with('company_id', 1)->andReturnSelf();
        $contact_model->shouldReceive('first')->andReturn($contact);

        $multi_db_model = Mockery::mock('alias:App\\Libraries\\MultiDB');
        if ($multi_db && $route_segment !== 'magic_link') {
            $multi_db_model->shouldReceive($portal_type === 'client' ? 'findAndSetDbByContactKey' : 'findAndSetDbByVendorContactKey')
                ->once()->with('review-key')->andReturn(true);
        }
        $cache = new Repository(new ArrayStore());
        $cache->put('review-key', ['email' => $contact->email, 'company_id' => 1], 600);
        $container->instance('cache', $cache);

        $request = Request::create("https://portal.test/$portal_type/$route_segment/review-key?next=/allowed-destination&redirect=/allowed-destination");
        $routes = new RouteCollection();
        $routes->add((new Route(['GET'], 'client/login/{company_key}', static fn () => null))->name('client.login'));
        $routes->add((new Route(['GET'], 'vendors', static fn () => null))->name('vendor.catchall'));
        $container->instance('redirect', new Redirector(new UrlGenerator($routes, $request)));
        $middleware = $portal_type === 'client' ? new ContactKeyLogin() : new VendorContactKeyLogin();

        return $middleware->handle($request, static function (): void {
            self::fail('The login middleware must redirect.');
        });
    }
}
