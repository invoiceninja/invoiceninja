<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit;

use App\DataProviders\SMSNumbers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 *
 */
class SmsNumberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('backup');
        Cache::forget('blocked_phone_numbers');
    }

    protected function tearDown(): void
    {
        Cache::forget('blocked_phone_numbers');

        parent::tearDown();
    }

    public function testArrayHit()
    {
        $this->assertTrue(SMSNumbers::hasNumber("+461614222"));
    }

    public function testArrayMiss()
    {
        $this->assertFalse(SMSNumbers::hasNumber("+5485454"));
    }

    public function testSmsArrayType()
    {
        $this->assertIsArray(SMSNumbers::getNumbers());
    }

    public function testAdminBlockedPhoneNumbersUseStrictExactMatches(): void
    {
        Cache::put('blocked_phone_numbers', ['+15551234567', 15551234568, null, '']);

        $this->assertTrue(SMSNumbers::hasNumber('+15551234567'));
        $this->assertTrue(SMSNumbers::hasNumber('+461614222'));
        $this->assertFalse(SMSNumbers::hasNumber('+1555123456'));
        $this->assertFalse(SMSNumbers::hasNumber('+155512345670'));
        $this->assertFalse(SMSNumbers::hasNumber('+15551234568'));
    }

    public function testMalformedCachedListPreservesStaticNumbers(): void
    {
        Cache::put('blocked_phone_numbers', 'not-an-array');

        $this->assertTrue(SMSNumbers::hasNumber('+461614222'));
        $this->assertFalse(SMSNumbers::hasNumber('+15551234567'));
    }
}
