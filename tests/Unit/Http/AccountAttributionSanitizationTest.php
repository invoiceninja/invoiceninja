<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit\Http;

use App\Http\Requests\Account\CreateAccountRequest;
use Illuminate\Http\Request;
use Tests\TestCase;

class AccountAttributionSanitizationTest extends TestCase
{
    public function testUtmKeysAreKept(): void
    {
        $this->assertSame(
            [
                'utm_source'   => 'facebook',
                'utm_medium'   => 'cpc',
                'utm_campaign' => 'january_launch',
                'utm_id'       => '123',
            ],
            CreateAccountRequest::sanitizeAttribution([
                'utm_source'   => 'facebook',
                'utm_medium'   => 'cpc',
                'utm_campaign' => 'january_launch',
                'utm_id'       => '123',
            ])
        );
    }

    public function testClickIdsAreKept(): void
    {
        $this->assertSame(
            [
                'gclid'  => 'a',
                'gbraid' => 'b',
                'wbraid' => 'c',
                'fbclid' => 'd',
                'fbc'    => 'e',
                'fbp'    => 'f',
                'twclid' => 'g',
                'oppref' => 'h',
                'obref'  => 'i',
            ],
            CreateAccountRequest::sanitizeAttribution([
                'gclid'  => 'a',
                'gbraid' => 'b',
                'wbraid' => 'c',
                'fbclid' => 'd',
                'fbc'    => 'e',
                'fbp'    => 'f',
                'twclid' => 'g',
                'oppref' => 'h',
                'obref'  => 'i',
            ])
        );
    }

    public function testLandingPageKeyIsKept(): void
    {
        $this->assertSame(
            ['lp' => '/lp/ads/inventory/'],
            CreateAccountRequest::sanitizeAttribution(['lp' => '/lp/ads/inventory/'])
        );
    }

    public function testAttributionIsOptional(): void
    {
        $this->assertNull(CreateAccountRequest::sanitizeAttribution(null));
        $this->assertNull(CreateAccountRequest::sanitizeAttribution([]));
        $this->assertNull(CreateAccountRequest::sanitizeAttribution('junk'));
    }

    public function testUnknownKeysAreDroppedInsteadOfRejected(): void
    {
        $this->assertSame(
            ['utm_source' => 'facebook'],
            CreateAccountRequest::sanitizeAttribution([
                'utm_source' => 'facebook',
                'ref'        => 'newsletter',
                'rc'         => 'friend',
                'email'      => 'user@example.com',
            ])
        );
    }

    public function testMoreThanThirtyKeysAreCapped(): void
    {
        $keys = [];

        for ($i = 0; $i < 35; $i++) {
            $keys['utm_key'.$i] = 'value';
        }

        $this->assertCount(30, CreateAccountRequest::sanitizeAttribution($keys));
    }

    public function testValueLongerThanFiveHundredCharactersIsDropped(): void
    {
        $this->assertSame(
            ['utm_source' => str_repeat('a', 500)],
            CreateAccountRequest::sanitizeAttribution([
                'utm_source' => str_repeat('a', 500),
                'utm_medium' => str_repeat('a', 501),
            ])
        );
    }

    public function testKeyLongerThanSixtyThreeCharactersIsDropped(): void
    {
        $this->assertSame(
            ['utm_'.str_repeat('a', 59) => 'value'],
            CreateAccountRequest::sanitizeAttribution([
                'utm_'.str_repeat('a', 59) => 'value',
                'utm_'.str_repeat('a', 60) => 'value',
            ])
        );
    }

    public function testNonStringValueIsDropped(): void
    {
        $this->assertNull(CreateAccountRequest::sanitizeAttribution([
            'utm_source' => ['nested'],
        ]));
    }

    public function testMalformedUtf8IsDropped(): void
    {
        $this->assertSame(
            ['gclid' => 'abc'],
            CreateAccountRequest::sanitizeAttribution(['utm_campaign' => "x\xFF", 'gclid' => 'abc'])
        );
    }

    public function testSignupAttributionAddsServerFields(): void
    {
        $this->request(['HTTP_CF_IPCOUNTRY' => 'us', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9']);

        $attribution = CreateAccountRequest::signupAttribution(['gclid' => 'abc', 'ga_client_id' => '123.456', 'ga_session_id' => '789'], 'apple');

        $this->assertSame([
            'gclid'          => 'abc',
            'ga_client_id'   => '123.456',
            'ga_session_id'  => '789',
            'country'        => 'US',
            'consent_region' => '0',
            'ip'             => '203.0.113.9',
            'signup_method'  => 'apple',
        ], $attribution);
    }

    public function testClickIdsAreDroppedWithoutConsentInTheEuOrAnUnknownCountry(): void
    {
        $tags = ['utm_source' => 'google', 'lp' => '/lp/', 'gclid' => 'a', 'gbraid' => 'b', 'wbraid' => 'c', 'fbclid' => 'd', 'fbc' => 'e', 'fbp' => 'f', 'twclid' => 'g', 'oppref' => 'h', 'obref' => 'i'];

        foreach (['CH', 'GB', 'NO', 'FR', 'XX', null] as $country) {
            $this->request($country ? ['HTTP_CF_IPCOUNTRY' => $country] : []);

            $attribution = CreateAccountRequest::signupAttribution($tags, 'email');

            $this->assertSame(['utm_source', 'lp'], array_keys(array_intersect_key($attribution, $tags)), (string) $country);
            $this->assertSame('1', $attribution['consent_region']);
            $this->assertSame('1', $attribution['ga_client_id_generated']);
        }

        $attribution = CreateAccountRequest::signupAttribution($tags + ['ad_consent' => '1'], 'email');
        $this->assertSame($tags, array_intersect_key($attribution, $tags));
    }

    public function testPlatformFallsBackFromBodyToHeadersToUnknown(): void
    {
        $this->request(['HTTP_X_CLIENT_PLATFORM' => 'ios', 'HTTP_X_REACT' => 'true'], ['platform' => 'flutter']);
        $this->assertSame('flutter', CreateAccountRequest::resolvePlatform());

        $this->request(['HTTP_X_CLIENT_PLATFORM' => 'ios', 'HTTP_X_REACT' => 'true']);
        $this->assertSame('ios', CreateAccountRequest::resolvePlatform());

        $this->request(['HTTP_X_REACT' => 'true']);
        $this->assertSame('react', CreateAccountRequest::resolvePlatform());

        $this->request();
        $this->assertSame('unknown', CreateAccountRequest::resolvePlatform());
    }

    public function testReferralCodeIsReadFromTheBodyOrTheAttribution(): void
    {
        $this->request([], ['attribution' => ['rc' => 'friend']]);
        $this->assertSame('friend', CreateAccountRequest::referralCode());

        $this->request([], ['rc' => ['nested']]);
        $this->assertNull(CreateAccountRequest::referralCode());
    }

    private function request(array $server = [], array $body = []): void
    {
        $this->app->instance('request', Request::create('/api/v1/signup', 'POST', $body, [], [], $server));
    }
}
