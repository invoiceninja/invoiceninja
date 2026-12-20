<?php

namespace App\PaymentDrivers;

use App\Exceptions\PaymentFailed;
use App\Http\Requests\Payments\PaymentWebhookRequest;
use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\BinancePay\BinancePayMethod;
use App\Utils\Traits\MakesHash;
use Illuminate\Support\Str;
use IpSistemas\BinancePay\Client\BinancePayClient;
use Throwable;

class BinancePayPaymentDriver extends BaseDriver
{
    use MakesHash;

    public $refundable = false;

    public $token_billing = true;

    public $can_authorise_credit_card = false;

    public static $methods = [
        GatewayType::CRYPTO => BinancePayMethod::class,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_BINANCE_PAY;

    public string $api_key = '';

    public string $secret_key = '';

    public string $merchant_id = '';

    public function init()
    {
        $this->api_key = (string) $this->company_gateway->getConfigField('apiKey');
        $this->secret_key = (string) $this->company_gateway->getConfigField('secretKey');
        $this->merchant_id = (string) $this->company_gateway->getConfigField('merchantId');

        return $this;
    }

    public function client(): BinancePayClient
    {
        $this->init();

        return new BinancePayClient($this->api_key, $this->secret_key);
    }

    public function gatewayTypes(): array
    {
        return [GatewayType::CRYPTO];
    }

    public function getAvailableMethods(): array
    {
        return self::$methods;
    }

    public function setPaymentMethod($payment_method_id)
    {
        $class = self::$methods[$payment_method_id] ?? BinancePayMethod::class;
        $this->payment_method = new $class($this);

        return $this;
    }

    public function processPaymentView(array $data)
    {
        return $this->payment_method->paymentView($data);
    }

    public function processPaymentViewData(array $data): array
    {
        return $this->payment_method->paymentData($data);
    }

    public function livewirePaymentView(array $data): string
    {
        return $this->payment_method->livewirePaymentView($data);
    }

    public function processPaymentResponse($request)
    {
        return $this->payment_method->paymentResponse($request);
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        $amount = (float) $payment_hash->data->amount_with_fee;
        $currency = $this->client->getCurrencyCode();
        $merchantTradeNo = Str::upper(Str::random(32));

        try {
            $result = $this->client()->executeDirectDebitPayment([
                'contractId' => $cgt->token,
                'merchantTradeNo' => $merchantTradeNo,
                'orderAmount' => number_format($amount, 2, '.', ''),
                'currency' => $currency,
                'goodsName' => 'Subscription Renewal',
            ]);
        } catch (Throwable $e) {
            $this->processInternallyFailedPayment($this, $e);
            throw new PaymentFailed($e->getMessage(), (int) $e->getCode());
        }

        $status = ($result['status'] ?? '') === 'PAID'
            ? Payment::STATUS_COMPLETED
            : Payment::STATUS_PENDING;

        $payment = $this->createPayment([
            'amount' => $amount,
            'payment_type' => PaymentType::CRYPTO,
            'gateway_type_id' => GatewayType::CRYPTO,
            'transaction_reference' => $result['transactionId'] ?? $merchantTradeNo,
        ], $status);

        $payment_hash->payment_id = $payment->id;
        $payment_hash->save();

        return $payment;
    }

    public function detach(ClientGatewayToken $token)
    {
        try {
            $this->client()->terminateDirectDebitContract([
                'contractId' => $token->token,
                'terminationReason' => 'Client detached payment method',
            ]);
        } catch (Throwable) {
            // Allow local token removal even if Binance already terminated the contract.
        }
    }

    public function processWebhookRequest(PaymentWebhookRequest $request, ?Payment $payment = null)
    {
        $rawBody = $request->getContent();
        $client = $this->client();

        if (! $client->verifyWebhookSignature($request->headers->all(), $rawBody)) {
            return response()->json(['returnCode' => 'FAIL', 'returnMessage' => 'Invalid signature'], 400);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['returnCode' => 'FAIL', 'returnMessage' => 'Invalid JSON'], 400);
        }

        $bizType = $payload['bizType'] ?? '';
        $bizStatus = $payload['bizStatus'] ?? '';
        $data = is_string($payload['data'] ?? null)
            ? (json_decode($payload['data'], true) ?: [])
            : (array) ($payload['data'] ?? []);

        $merchantRef = $data['merchantContractCode'] ?? ($data['merchantTradeNo'] ?? null);
        if ($merchantRef) {
            $this->payment_hash = PaymentHash::where('hash', $merchantRef)->first();
            if ($this->payment_hash && $this->payment_hash->fee_invoice) {
                $this->client = $this->payment_hash->fee_invoice->client;
            }
        }

        if ($bizType === 'DIRECT_DEBIT_CONTRACT' && $bizStatus === 'SIGNED' && $this->client && ! empty($data['contractId'])) {
            $this->storeGatewayToken([
                'token' => (string) $data['contractId'],
                'payment_method_id' => GatewayType::CRYPTO,
                'payment_meta' => (object) [
                    'brand' => 'Binance Pay',
                    'type' => GatewayType::CRYPTO,
                ],
            ]);
        }

        if ($bizType === 'PAY' && $bizStatus === 'PAY_SUCCESS' && $this->client && $this->payment_hash) {
            $created = $this->createPayment([
                'amount' => (float) ($this->payment_hash->data->amount_with_fee ?? 0),
                'payment_type' => PaymentType::CRYPTO,
                'gateway_type_id' => GatewayType::CRYPTO,
                'transaction_reference' => (string) ($data['transactionId'] ?? $payload['bizIdStr'] ?? ''),
            ], Payment::STATUS_COMPLETED);

            $this->payment_hash->payment_id = $created->id;
            $this->payment_hash->save();
        }

        return response()->json(['returnCode' => 'SUCCESS', 'returnMessage' => null], 200);
    }
}
