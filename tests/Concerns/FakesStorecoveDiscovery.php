<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Http;

trait FakesStorecoveDiscovery
{
    protected function fakeStorecoveDiscovery(): void
    {
        Http::fake([
            'https://api.storecove.com/api/v2/discovery/receives' =>
                Http::response(['code' => 'OK']),
            rtrim(config('ninja.hosted_ninja_url'), '/').'/api/einvoice/peppol/discovery' =>
                Http::response(['discovered' => true]),
        ]);
    }
}
