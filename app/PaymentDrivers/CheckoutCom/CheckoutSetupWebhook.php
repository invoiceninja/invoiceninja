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

namespace App\PaymentDrivers\CheckoutCom;

use App\Libraries\MultiDB;
use App\Models\CompanyGateway;
use App\PaymentDrivers\CheckoutComPaymentDriver;
use App\PaymentDrivers\Stripe\Utilities;
use Checkout\CheckoutApiException;
use Checkout\CheckoutAuthorizationException;
use Checkout\Workflows\Actions\WebhookSignature;
use Checkout\Workflows\Actions\WebhookWorkflowActionRequest;
use Checkout\Workflows\Conditions\EventWorkflowConditionRequest;
use Checkout\Workflows\CreateWorkflowRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class CheckoutSetupWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use Utilities;

    public $tries = 1;

    public $deleteWhenMissingModels = true;

    private string $authentication_webhook_name = 'Invoice_Ninja_3DS_Workflow';

    public CheckoutComPaymentDriver $checkout;

    public function __construct(private string $company_key, private int $company_gateway_id) {}

    public function handle()
    {

        nlog("Checkout Setup Webhook");

        MultiDB::findAndSetDbByCompanyKey($this->company_key);

        $company_gateway = CompanyGateway::find($this->company_gateway_id);

        if (! $company_gateway) {
            nlog("Checkout Setup Webhook: company gateway not found {$this->company_gateway_id}");

            return;
        }

        $this->checkout = $company_gateway->driver()->init();

        if ($this->checkout->gateway === null) {
            return;
        }

        // Probe which payment methods the account supports and store the result
        $this->checkout->probeAvailablePaymentMethods();

        $webhook = new Webhook($this->checkout);

        $workflows = $webhook->getWorkFlows();

        if (! is_array($workflows)) {
            nlog("Checkout Setup Webhook: unable to list workflows for company_gateway {$this->company_gateway_id}");

            return;
        }

        if ($this->findAuthenticationWorkflow($workflows)) {
            return;
        }

        $this->createAuthenticationWorkflow();
    }

    /**
     * @param array<string, mixed> $workflows
     * @return array<string, mixed>|null
     */
    public function findAuthenticationWorkflow(array $workflows): ?array
    {
        $workflow = collect($workflows['data'] ?? [])->first(function ($workflow) {
            return is_array($workflow) && ($workflow['name'] ?? null) === $this->authentication_webhook_name;
        });

        return is_array($workflow) ? $workflow : null;
    }

    /**
     * Creates an authentication workflow for 3DS
     * and also a registration mechanism for payments that have been approved.
     *
     * @return void
     */
    public function createAuthenticationWorkflow()
    {

        $cg = $this->checkout->company_gateway;

        if (strlen($cg->getConfigField('webhookSecret') ?? '') == 0) {

            $hash = bin2hex(random_bytes(32));
            $cg->setConfigField('webhookSecret', $hash);
            $cg->refresh();

        }

        $signature = new WebhookSignature();
        $signature->key = $cg->getConfigField('webhookSecret');
        $signature->method = "HMACSHA256";

        $actionRequest = new WebhookWorkflowActionRequest();
        $actionRequest->url = $this->checkout->company_gateway->webhookUrl();
        $actionRequest->signature = $signature;

        $eventWorkflowConditionRequest = new EventWorkflowConditionRequest();
        $eventWorkflowConditionRequest->events = [
            "gateway" => ["payment_approved", "payment_declined", "payment_expired", "payment_canceled"],
            "issuing" => ["authorization_approved","authorization_declined"],
        ];

        $request = new CreateWorkflowRequest();
        $request->actions = [$actionRequest];
        $request->conditions = [$eventWorkflowConditionRequest];
        $request->name = $this->authentication_webhook_name;
        $request->active = true;

        try {
            $response = $this->checkout->gateway->getWorkflowsClient()->createWorkflow($request);

        } catch (CheckoutApiException $e) {
            // API error
            $error_details = $e->error_details;
            $http_status_code = isset($e->http_metadata) ? $e->http_metadata->getStatusCode() : null;
            nlog("Checkout WEBHOOK creation error");
            nlog($error_details);
        } catch (CheckoutAuthorizationException $e) {
            // Bad Invalid authorization
        }

    }



}
