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

namespace App\Console\Commands;

use App\Libraries\MultiDB;
use App\Models\CompanyGateway;
use App\PaymentDrivers\VippsPaymentDriver;
use App\Utils\Traits\MakesHash;
use Illuminate\Console\Command;

class VippsRegisterWebhook extends Command
{
    use MakesHash;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ninja:vipps-register-webhook
                            {company_gateway_id : Hashed id of the Vipps company gateway}
                            {--database= : Database connection name (required for multi-database installations)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Register the webhook for a Vipps company gateway and store the returned secret';

    public function handle(): int
    {
        $database = $this->option('database');

        if (config('ninja.db.multi_db_enabled') && ! $database) {
            $this->error('Specify --database when using multiple databases.');

            return self::FAILURE;
        }

        MultiDB::setDb($database ?: config('database.default'));

        $company_gateway_id = $this->decodePrimaryKey($this->argument('company_gateway_id'), true);
        $company_gateway = CompanyGateway::query()->where('is_deleted', false)
            ->find(is_int($company_gateway_id) ? $company_gateway_id : null);

        if (! $company_gateway) {
            $this->error('Company gateway not found.');

            return self::FAILURE;
        }

        $driver = $company_gateway->driver();

        if (! $driver instanceof VippsPaymentDriver) {
            $this->error('Company gateway is not a Vipps gateway.');

            return self::FAILURE;
        }

        if (! empty($company_gateway->getConfigField('webhookSecret'))) {
            $this->error('A webhook secret is already stored. Register a new webhook and delete the old one manually to replace it.');

            return self::FAILURE;
        }

        $this->info('Registering ' . $company_gateway->webhookUrl());

        try {
            $driver->createWebhooks();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Webhook registered and secret stored.');

        return self::SUCCESS;
    }
}
