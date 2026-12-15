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
use Sentry\State\Scope;

/**
 * Keeps the assistant's conversations out of Sentry.
 *
 * A request to /api/v1/assistant/* carries the user's side of a conversation
 * (questions, record names, amounts), and its response the model's reply;
 * a request to the MCP endpoint, /api/v1/mcp, the tool calls the model
 * wrote, and its response whole records; the queued job that runs a turn
 * (StreamAssistantTurn) holds the conversation and the reply in memory,
 * and marks its scope (markJob()). Registered as `before_send` /
 * `before_send_transaction` in config/sentry.php, so it is scoped to those
 * routes and that job, and leaves every other event as it was:
 *
 * - an error event keeps its exception, URL and headers, but loses the
 *   request body the SDK attaches, the arguments in its stack traces, and
 *   the data of its breadcrumbs (a log breadcrumb carries the log call's
 *   context);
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

    /**
     * The tag markJob() sets on the scope of the job that runs a turn
     * (StreamAssistantTurn), which has no assistant request to tell it by.
     */
    public const JOB_TAG = 'assistant_turn';

    /** The job that runs a turn: its transaction is named for it. */
    private const JOB_CLASS = 'App\Jobs\Assistant\StreamAssistantTurn';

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
            fn(Breadcrumb $crumb) => new Breadcrumb($crumb->getLevel(), $crumb->getType(), $crumb->getCategory(), $crumb->getMessage(), [], $crumb->getTimestamp()),
            $event->getBreadcrumbs(),
        ));

        // The arguments of the calls that led to it, where PHP keeps them.
        foreach ($event->getExceptions() as $exception) {
            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars([]);
            }
        }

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
                    ? array_map(fn() => KeyValueDataFilter::FILTERED_VALUE, $value)
                    : KeyValueDataFilter::FILTERED_VALUE;
                $filtered = true;
            }
        }

        if ($filtered) {
            $event->setRequest($request);
        }
    }

    /**
     * Marks the current scope as the job that runs a turn: every event and
     * transaction captured in it is scrubbed like an assistant request's.
     * The queue integration gives each job a scope of its own, so the mark
     * ends with the job.
     */
    public static function markJob(): void
    {
        \Sentry\configureScope(fn(Scope $scope) => $scope->setTag(self::JOB_TAG, '1'));
    }

    /**
     * Whether the event belongs to an assistant or MCP request, or to the
     * job that runs a turn: by the tag that job sets or its transaction's
     * name, by the URL the SDK recorded, or else by the request being
     * handled.
     */
    private static function isAssistantEvent(Event $event): bool
    {
        if (isset($event->getTags()[self::JOB_TAG]) || $event->getTransaction() === self::JOB_CLASS) {
            return true;
        }

        $url = $event->getRequest()['url'] ?? null;

        if (is_string($url)) {
            $path = (string) parse_url($url, PHP_URL_PATH);

            if (str_contains($path, self::PATH) || preg_match('#' . preg_quote(self::MCP_PATH, '#') . '/?$#', $path) === 1) {
                return true;
            }
        }

        // A queue job or command has a placeholder request at `/`.
        return app()->bound('request')
            && request()->is(trim(self::PATH, '/') . '/*', trim(self::MCP_PATH, '/'));
    }
}
