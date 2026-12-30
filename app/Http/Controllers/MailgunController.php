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

namespace App\Http\Controllers;

use App\Services\InboundMail\InboundMailEngine;
use Illuminate\Http\Request;
use App\Services\Email\MailWebhook;
use App\Utils\Traits\SavesDocuments;
use App\Jobs\Mailgun\ProcessMailgunWebhook;
use App\Jobs\Mailgun\ProcessMailgunInboundWebhook;

/**
 * Class MailgunController.
 */
class MailgunController extends BaseController
{
    use SavesDocuments;

    public function __construct() {}

    /**
     * Process Mailgun Webhook.
     *
     *
     * @OA\Post(
     *      path="/api/v1/mailgun_webhook",
     *      operationId="mailgunWebhook",
     *      tags={"mailgun"},
     *      summary="Processing webhooks from Mailgun",
     *      description="Adds an credit to the system",
     *      @OA\Parameter(ref="#/components/parameters/X-API-TOKEN"),
     *      @OA\Parameter(ref="#/components/parameters/X-Requested-With"),
     *      @OA\Parameter(ref="#/components/parameters/include"),
     *      @OA\Response(
     *          response=200,
     *          description="Returns the saved credit object",
     *          @OA\Header(header="X-MINIMUM-CLIENT-VERSION", ref="#/components/headers/X-MINIMUM-CLIENT-VERSION"),
     *          @OA\Header(header="X-RateLimit-Remaining", ref="#/components/headers/X-RateLimit-Remaining"),
     *          @OA\Header(header="X-RateLimit-Limit", ref="#/components/headers/X-RateLimit-Limit"),
     *          @OA\JsonContent(ref="#/components/schemas/Credit"),
     *       ),
     *       @OA\Response(
     *          response=422,
     *          description="Validation error",
     *          @OA\JsonContent(ref="#/components/schemas/ValidationError"),
     *
     *       ),
     *       @OA\Response(
     *           response="default",
     *           description="Unexpected Error",
     *           @OA\JsonContent(ref="#/components/schemas/Error"),
     *       ),
     *     )
     */
    public function webhook(Request $request, ?string $company_key = null)
    {
        $system = $company_key === null;
        $unauthorized = response()->json(['message' => 'Unauthorized'], 406);
        $timestamp = $request->input('signature.timestamp');
        $token = $request->input('signature.token');

        if ((!is_string($timestamp) && !is_int($timestamp)) || !ctype_digit((string) $timestamp)
            || abs(time() - (int) $timestamp) > ($system ? 15 : 300)) {
            return $system ? response()->json(['message' => 'Success']) : $unauthorized;
        }

        $success = response()->json(['message' => $system ? 'Success.' : 'Success']);
        $signing_key = $system
            ? config('services.mailgun.webhook_signing_key')
            : MailWebhook::company($company_key, 'client_mailgun')?->getSetting('mailgun_webhook_signing_key');

        if (!$this->isAuthorizedByMailgunHash($timestamp, $token, $request->input('signature.signature'), $signing_key)) {
            return $system ? $success : $unauthorized;
        }

        $event = $request->input('event-data');
        $tag = data_get($event, 'tags.0');
        $message_id = data_get($event, 'message.headers.message-id');

        // Provider verification and unrelated messages on the same domain need only an acknowledgement.
        if (!is_string($tag) || blank($tag) || ($company_key !== null && $tag !== $company_key)
            || !is_string($message_id) || blank($message_id)
            || !in_array($event['event'] ?? null, ['delivered', 'failed', 'complained', 'opened'], true)) {
            return $success;
        }

        $job = new ProcessMailgunWebhook([
            'event-data' => $event,
            'signature' => ['timestamp' => (int) $timestamp],
        ], $company_key);

        $event_id = $event['id'] ?? null;
        MailWebhook::dispatchOnce(
            $job->delay(rand(2, 10)),
            $tag,
            is_string($event_id) && filled($event_id) ? $event_id : $token,
            $token
        );

        return $success;
    }

    /**
     * Process Mailgun Inbound Webhook.
     *
     * IMPORTANT NOTICE: mailgun does NOT strip old sended emails, therefore all past attachements are present
     *
     * IMPORTANT NOTICE: mailgun saves the message and attachemnts for later retrieval, therefore we can process it within a async job for performance reasons
     *
     *
     * @OA\Post(
     *      path="/api/v1/mailgun_inbound_webhook",
     *      operationId="mailgunInboundWebhook",
     *      tags={"mailgun"},
     *      summary="Processing inbound webhooks from Mailgun",
     *      description="Adds an credit to the system",
     *      @OA\Parameter(ref="#/components/parameters/X-API-TOKEN"),
     *      @OA\Parameter(ref="#/components/parameters/X-Requested-With"),
     *      @OA\Parameter(ref="#/components/parameters/include"),
     *      @OA\Response(
     *          response=200,
     *          description="Returns the saved credit object",
     *          @OA\Header(header="X-MINIMUM-CLIENT-VERSION", ref="#/components/headers/X-MINIMUM-CLIENT-VERSION"),
     *          @OA\Header(header="X-RateLimit-Remaining", ref="#/components/headers/X-RateLimit-Remaining"),
     *          @OA\Header(header="X-RateLimit-Limit", ref="#/components/headers/X-RateLimit-Limit"),
     *          @OA\JsonContent(ref="#/components/schemas/Credit"),
     *       ),
     *       @OA\Response(
     *          response=422,
     *          description="Validation error",
     *          @OA\JsonContent(ref="#/components/schemas/ValidationError"),
     *
     *       ),
     *       @OA\Response(
     *           response="default",
     *           description="Unexpected Error",
     *           @OA\JsonContent(ref="#/components/schemas/Error"),
     *       ),
     *     )
     */
    public function inboundWebhook(Request $request)
    {
        $input = $request->all();

        $authorizedByHash = $this->isAuthorizedByMailgunHash(
            $input['timestamp'] ?? null,
            $input['token'] ?? null,
            $input['signature'] ?? null,
            config('services.mailgun.webhook_signing_key'),
        );
        // Mailgun also posts a HMAC nonce as `token`; the inbound mailbox
        // shared secret is expected as a query parameter, so do not fall back
        // to the body field.
        $inbound_token = config('ninja.inbound_mailbox.inbound_webhook_token');
        $provided_token = $request->query('token');
        $authorizedByToken = filled($inbound_token)
            && is_string($provided_token)
            && \hash_equals((string) $inbound_token, $provided_token);

        if (!$authorizedByHash && !$authorizedByToken) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        nlog($input);

        if (!array_key_exists('sender', $input) || !array_key_exists('recipient', $input) || !array_key_exists('message-url', $input)) {
            nlog('Failed: Message could not be parsed, because required parameters are missing. Please ensure contacting this api-endpoint with a store & notify operation instead of a forward operation!');
            return response()->json(['message' => 'Failed. Missing Parameters. Use store and notify!'], 400);
        }

        $inboundEngine = new InboundMailEngine();

        // Spam protection
        if ($inboundEngine->isInvalidOrBlocked($input["sender"], $input["recipient"])) {
            return;
        }

        // Dispatch Job for processing
        ProcessMailgunInboundWebhook::dispatch($input["sender"], $input["recipient"], $input["message-url"])->delay(rand(2, 10));

        return response()->json(['message' => 'Success.'], 200);
    }

    private function isAuthorizedByMailgunHash(mixed $timestamp, mixed $token, mixed $signature, mixed $signing_key): bool
    {
        if (!is_string($signing_key) || blank($signing_key) || (!is_string($timestamp) && !is_int($timestamp))
            || !is_string($token) || blank($token) || !is_string($signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp . $token, $signing_key), $signature);
    }
}
