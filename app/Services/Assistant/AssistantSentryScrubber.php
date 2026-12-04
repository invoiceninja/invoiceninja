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
 */
class AssistantSentryScrubber
{
    private const PATH = '/api/v1/assistant/';

    private const MCP_PATH = '/api/v1/mcp';

    /**
     * @param  Event $event
     * @param  EventHint|null $hint
     * @return Event|null
     */
    public static function beforeSend(Event $event, ?EventHint $hint = null): ?Event
    {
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
        return self::isAssistantEvent($transaction) ? null : $transaction;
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
