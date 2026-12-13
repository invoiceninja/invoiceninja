<?php

namespace Tests\Unit;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TestNetworkIsolationTest extends TestCase
{
    public function testSharedResponsesUseLocalFixtures(): void
    {
        $logo = Http::get('https://pdf.invoicing.co/favicon-v2.png');
        $this->assertSame('image/png', $logo->header('Content-Type'));
        $this->assertSame(file_get_contents(public_path('favicon.png')), $logo->body());
        $this->assertSame(204, Http::post(config('ninja.google_analytics_url'))->status());
        $this->assertSame(204, Http::asForm()->post(config('ninja.license_url').'/signup/register')->status());
    }

    public function testUnexpectedRequestsAreBlockedEvenOnTheLogoHost(): void
    {
        $this->expectException(StrayRequestException::class);
        Http::get('https://pdf.invoicing.co/unexpected');
    }
}
