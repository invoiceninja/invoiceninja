<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

use Sentry\Breadcrumb;
use Sentry\DataCollection\KeyValueDataFilter;
use Sentry\Event;
use Sentry\EventHint;

/**
 * Keeps the assistant's conversations out of Sentry.
 *
 * A request to /api/v1/assistant/* carries the user's whole conversation
 * (questions, record names, amounts), and its response the model's reply;
 * a request to the MCP endpoint, /api/v1/mcp, the tool calls the model
 * wrote, and its response whole records. Registered as `before_send` /
 * `before_send_transaction` in
 * config/sentry.php, so it is scoped to those routes and leaves every other
 * event as it was:
 *
 * - an error event keeps its exception, URL and headers, but loses the
 *   request body the SDK attaches, and the data of its breadcrumbs (a log
 *   breadcrumb carries the log call's context);
 * - a performance transaction is dropped whole: with the SDK's newer
 *   `data_collection` option its spans can carry request and response
 *   bodies, and nothing on this route needs tracing more than privacy.
 *
 * On every route, the app's credential headers (SECRET_HEADERS) are
 * filtered from the request of every event and transaction; nothing else
 * of other routes' events is changed.
 */
class AssistantSentryScrubber
{
    private const PATH = '/api/v1/assistant/';

    private const MCP_PATH = '/api/v1/mcp';

    /**
     * Headers that carry a credential, lower case. The SDK filters only
     * its own list (authorization, cookies, forwarded addresses), and its
     * `pii_sanitize_headers` option belongs to the RequestIntegration the
     * Laravel SDK constructs itself, so config/sentry.php can not reach it:
     * they are filtered here instead.
     */
    private const SECRET_HEADERS = ['x-api-token', 'x-api-password', 'x-api-password-base64', 'x-api-secret'];

    /**
     * @param  Event $event
     * @param  EventHint|null $hint
     * @return Event|null
     */
    public static function beforeSend(Event $event, ?EventHint $hint = null): ?Event
    {
        self::filterSecretHeaders($event);

        if (! self::isAssistantEvent($event)) {
            return $event;
        }

        $request = $event->getRequest();
        unset($request['data']);
        $event->setRequest($request);

        $event->setBreadcrumb(array_map(
            fn (Breadcrumb $crumb) => new Breadcrumb($crumb->getLevel(), $crumb->getType(), $crumb->getCategory(), $crumb->getMessage(), [], $crumb->getTimestamp()),
            $event->getBreadcrumbs(),
        ));

        return $event;
    }

    /**
     * @param  Event $transaction
     * @param  EventHint|null $hint
     * @return Event|null
     */
    public static function beforeSendTransaction(Event $transaction, ?EventHint $hint = null): ?Event
    {
        if (self::isAssistantEvent($transaction)) {
            return null;
        }

        self::filterSecretHeaders($transaction);

        return $transaction;
    }

    /**
     * Replaces the value of each credential header in [$event]'s request,
     * in either shape the SDK stores a header (a list of values, or one).
     */
    private static function filterSecretHeaders(Event $event): void
    {
        $request = $event->getRequest();

        if (! is_array($request['headers'] ?? null)) {
            return;
        }

        $filtered = false;

        foreach ($request['headers'] as $name => $value) {
            if (in_array(strtolower((string) $name), self::SECRET_HEADERS, true)) {
                $request['headers'][$name] = is_array($value)
                    ? array_map(fn () => KeyValueDataFilter::FILTERED_VALUE, $value)
                    : KeyValueDataFilter::FILTERED_VALUE;
                $filtered = true;
            }
        }

        if ($filtered) {
            $event->setRequest($request);
        }
    }

    /**
     * Whether the event belongs to an assistant or MCP request: by the URL
     * the SDK recorded, or else by the request being handled.
     */
    private static function isAssistantEvent(Event $event): bool
    {
        $url = $event->getRequest()['url'] ?? null;

        if (is_string($url)) {
            $path = (string) parse_url($url, PHP_URL_PATH);

            if (str_contains($path, self::PATH) || preg_match('#'.preg_quote(self::MCP_PATH, '#').'/?$#', $path) === 1) {
                return true;
            }
        }

        // A queue job or command has a placeholder request at `/`.
        return app()->bound('request')
            && request()->is(trim(self::PATH, '/').'/*', trim(self::MCP_PATH, '/'));
    }
}
