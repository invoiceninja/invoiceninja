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

namespace Tests\Feature;

use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\SystemLog;
use App\PaymentDrivers\VippsPaymentDriver;
use Tests\TestCase;

class VippsGatewayRegistrationTest extends TestCase
{
    private const KEY = 'e5d1a0c93f7b4286b1a9c4d7f3e82a60';

    public function testCompanyGatewayConstsMapsVippsToItsSystemLogType(): void
    {
        $cg = new CompanyGateway();

        $this->assertSame(SystemLog::TYPE_VIPPS, $cg->gateway_consts[self::KEY] ?? null);
    }

    public function testSystemLogTypeHasAName(): void
    {
        $log = new SystemLog();
        $log->type_id = SystemLog::TYPE_VIPPS;

        $this->assertSame('Vipps MobilePay', $log->getTypeName());
    }

    public function testDriverSupportsOnlyMobilePayment(): void
    {
        $this->assertSame([GatewayType::MOBILE_PAYMENT], (new \ReflectionClass(VippsPaymentDriver::class))
            ->newInstanceWithoutConstructor()
            ->gatewayTypes());
    }

    public function testGatewayMetadataAgreesWithDriver(): void
    {
        $gateway = new Gateway();
        $gateway->id = 70;

        $this->assertArrayHasKey(GatewayType::MOBILE_PAYMENT, $gateway->getMethods());
    }
}
