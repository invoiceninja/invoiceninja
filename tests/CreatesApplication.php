<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        require_once __DIR__.'/Support/network.php';

        $app = require __DIR__.'/../bootstrap/app.php';
        ParallelDatabase::configure($app);

        // Providers can resolve Redis while registering rate limiters. The manager
        // retains its original configuration even if we change it after boot.
        $app->afterBootstrapping(LoadConfiguration::class, static function (): void {
            config(['database.redis.sentinel-cache' => null]);
        });

        $app->make(Kernel::class)->bootstrap();

        Hash::setRounds(4);
        Storage::fake('backup');

        // Hosted flows select this mailer by name.
        config(['mail.mailers.mailgun.transport' => 'array']);

        Http::preventStrayRequests();
        Http::fake(static function (Request $request) {
            return match ([$request->method(), $request->url()]) {
                ['GET', 'https://pdf.invoicing.co/favicon-v2.png'] =>
                    Http::response(file_get_contents(public_path('favicon.png')), 200, ['Content-Type' => 'image/png']),
                ['POST', config('ninja.google_analytics_url')],
                ['POST', config('ninja.license_url').'/signup/register'] => Http::response('', 204),
                default => null, // Let each test supply its own additional responses.
            };
        });

        return $app;
    }
}
