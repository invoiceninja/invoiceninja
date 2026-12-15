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

namespace App\Jobs\Assistant;

use App\Libraries\MultiDB;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\CompanyUser;
use App\Services\Assistant\AnthropicClient;
use App\Services\Assistant\AssistantBroadcaster;
use App\Services\Assistant\AssistantGate;
use App\Services\Assistant\AssistantMeter;
use App\Services\Assistant\AssistantPrompt;
use App\Services\Assistant\AssistantRelay;
use App\Services\Assistant\AssistantReply;
use App\Services\Assistant\AssistantSentryScrubber;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\AssistantTranscript;
use App\Services\Assistant\AssistantTurnLog;
use App\Services\Assistant\UpstreamResponse;
use App\Utils\Ninja;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes the reply to one of a user's messages to the assistant: the one
 * streaming call to Anthropic, its text saved and broadcast as it arrives.
 *
 * Never retried (`tries` 1): a second attempt would send and deliver it
 * twice, and a job delivered twice runs once (AssistantMessage::claim()). A
 * worker killed mid-reply leaves its message in progress, until it is stopped
 * or found overdue.
 *
 * On the `sync` connection (upstream's default: a server with no worker) the
 * controller runs the job after the response is sent, so the 202 goes first
 * and the client polls.
 */
class StreamAssistantTurn implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Seconds of `stream_seconds` a wait for a worker must leave: a reply begun with fewer would be cut off. */
    private const LEAST_SECONDS = 45;

    public $tries = 1;

    public $maxExceptions = 1;

    public $failOnTimeout = true;

    public $timeout;

    /** The reply's text saved so far: what the user was shown. */
    private string $shown = '';

    /** The message no longer runs: the user stopped it. */
    private bool $stopped = false;

    /**
     * @param  int $message_id
     * @param  int $attempt Its attempt at it: one the user tried again since is another job's.
     * @param  string $db The company's database.
     * @param  array{account_id: int, company_id: int, user_id: int} $ids Whose it is.
     * @param  float $requested_at When the request arrived (microtime): the deadline and the time to the first byte count from it.
     * @param  array{client_version: string, client_platform: string} $client AssistantTurnLog::client(): a worker has no request.
     */
    public function __construct(
        public int $message_id,
        public int $attempt,
        public string $db,
        public array $ids,
        public float $requested_at,
        public array $client,
    ) {
        $this->timeout = (int) config('assistant.stream_seconds') + 30;
        $this->onQueue(config('assistant.queue'));
    }

    /**
     * Seconds a message may wait for a worker (`assistant.queue_wait_seconds`;
     * unset, 60 on hosted and 120 on a self-hosted server, whose worker may
     * be a cron job that starts once a minute), LEAST_SECONDS short of the
     * reply's own deadline at most. One that waited longer is not sent (busy,
     * try again): its client has waited long enough.
     */
    public static function queueWaitSeconds(): int
    {
        $seconds = config('assistant.queue_wait_seconds');

        if ($seconds === null || $seconds === '') {
            $seconds = Ninja::isHosted() ? 60 : 120;
        }

        return max(1, min((int) $seconds, (int) config('assistant.stream_seconds') - self::LEAST_SECONDS));
    }

    /**
     * Whether this job's connection runs it inline (`sync`): dispatched
     * there, the whole reply would run inside the request that sent it.
     */
    public function runsInline(): bool
    {
        $connection = $this->connection ?? config('queue.default');

        return config("queue.connections.{$connection}.driver") === 'sync';
    }

    public function handle(): void
    {
        MultiDB::setDb($this->db);
        AssistantSentryScrubber::markJob();

        if (! AssistantMessage::claim($this->message_id, $this->attempt)) {
            return;
        }

        $started = microtime(true);
        $message = AssistantMessage::query()->with('conversation')->find($this->message_id);
        $company_user = CompanyUser::query()
            ->where('company_id', $this->ids['company_id'])
            ->where('user_id', $this->ids['user_id'])
            ->first();

        if (! $message instanceof AssistantMessage || $message->conversation === null) {
            return;
        }

        $broadcaster = new AssistantBroadcaster(
            $message->hashed_id,
            $this->attempt,
            $company_user instanceof CompanyUser ? AssistantBroadcaster::channel($company_user->user) : null,
        );

        try {
            $fields = $this->reply($message, $company_user, $broadcaster, $started);
        } catch (\Throwable $e) {
            // The class only: nothing of the conversation.
            Log::warning('assistant reply failed: ' . get_class($e));
            $fields = $this->fail('upstream_unavailable', 30, ['ended_by' => 'error']);
        }

        // None, it was stopped and tried again, or its conversation deleted.
        $status = (string) (AssistantMessage::query()
            ->where('id', $this->message_id)
            ->where('attempt', $this->attempt)
            ->value('status') ?? AssistantMessage::STOPPED);
        $broadcaster->done($status);

        if ($company_user instanceof CompanyUser) {
            AssistantTurnLog::write($company_user, $this->client, [
                'status' => 202,
                'outcome' => $status,
                'queue_ms' => (int) round(($started - $this->requested_at) * 1000),
                'seconds' => microtime(true) - $started,
            ] + $fields + ['error_type' => null]);
        }
    }

    /**
     * The job failed outside handle(): it timed out (its worker is about to
     * be killed) or threw past it. Logs the exception's class only.
     */
    public function failed(?\Throwable $exception = null): void
    {
        Log::warning('assistant job failed: ' . ($exception === null ? 'unknown' : get_class($exception)));

        // Delivered again while it runs: the reply is the first one's. (A
        // timeout is a kind of it.)
        if ($exception instanceof MaxAttemptsExceededException && ! $exception instanceof TimeoutExceededException) {
            return;
        }

        try {
            MultiDB::setDb($this->db);
            $this->fail('upstream_unavailable', 30);
        } catch (\Throwable $e) {
            // It is found overdue.
        }
    }

    /**
     * Sends the conversation, and saves the reply to its last message.
     *
     * @return array<string, mixed> For the turn's log line.
     */
    private function reply(AssistantMessage $message, ?CompanyUser $company_user, AssistantBroadcaster $broadcaster, float $started): array
    {
        if ($started - $this->requested_at > self::queueWaitSeconds()) {
            return $this->fail('upstream_busy', 10, ['ended_by' => 'queue_wait']);
        }

        // The user left, withdrew their consent, or the assistant was turned
        // off, while it waited for a worker.
        $refusal = $company_user === null ? 'assistant_disabled' : AssistantGate::refusal($company_user);

        if ($refusal !== null) {
            return $this->fail($refusal, null, ['ended_by' => 'gate']);
        }

        $client_version = $this->client['client_version'] === '' ? null : $this->client['client_version'];
        $tools = AssistantTools::forHash($message->conversation->tools_hash, $client_version);

        if ($tools === null) {
            return $this->fail('tools_changed', null, ['ended_by' => 'gate']);
        }

        $rows = AssistantMessage::query()
            ->where('assistant_conversation_id', $message->assistant_conversation_id)
            ->where('id', '<=', $message->id)
            ->orderBy('id')
            ->get();
        $input_tokens = (int) $rows->sum('tokens');
        // The server's own part of the input is paid for too.
        $prefix_tokens = AssistantTranscript::estimateTokens(json_encode($tools) . AssistantPrompt::text());

        // Before Anthropic is asked, whose first byte can take seconds: an
        // app on the socket waits for it there.
        $broadcaster->started();

        try {
            $upstream = app(AnthropicClient::class)->send(self::body(AssistantTranscript::messages($rows), $tools));
        } catch (\RuntimeException $e) {
            // The transport's own reason (a curl error), never a body.
            return $this->fail('upstream_unavailable', 30, ['ended_by' => 'unreachable', 'upstream_error' => $e->getMessage()]);
        }

        if ($upstream->status() !== 200) {
            $error = json_decode($upstream->body(), true)['error'] ?? [];
            $error = is_array($error) ? $error : [];
            $upstream->close();

            return $this->fail(...[...self::upstreamRefusal($upstream->status(), $error), [
                'ended_by' => 'refused',
                'upstream_status' => $upstream->status(),
                'upstream_error' => $error['type'] ?? null,
                'request_id' => $upstream->header('request-id'),
            ]]);
        }

        $reply = new AssistantReply();
        $summary = $this->relay($upstream, $reply, $broadcaster);
        $cost = $this->finish($message, $rows->all(), $reply, $summary, $input_tokens, $prefix_tokens);

        return [
            'stop_reason' => $summary['stop_reason'],
            'ended_by' => $summary['ended_by'],
            'model' => $summary['model'],
            'cost_micros' => $cost,
            'input_tokens' => $summary['usage']['input_tokens'] ?? null,
            'cache_read_tokens' => $summary['usage']['cache_read_input_tokens'] ?? null,
            'output_tokens' => $summary['usage']['output_tokens'] ?? null,
            'cache_read_percent' => AssistantMeter::cacheReadPercent($summary['usage']),
            'writes_proposed' => $summary['writes_proposed'],
            'reads_proposed' => $summary['reads_proposed'],
            // From the request's start to the first upstream event; null
            // when there was none.
            'ttfb_ms' => isset($summary['first_byte_at']) ? (int) round(($summary['first_byte_at'] - $this->requested_at) * 1000) : null,
            'request_id' => $upstream->header('request-id'),
        ];
    }

    /**
     * Reads the upstream's stream into [$reply]; every `flush_ms` saves and
     * broadcasts its new text, and stops if the message no longer runs.
     *
     * @return array<string, mixed> AssistantRelay::run()'s summary.
     */
    private function relay(UpstreamResponse $upstream, AssistantReply $reply, AssistantBroadcaster $broadcaster): array
    {
        $flushed_at = microtime(true);

        $relay = new AssistantRelay(
            $upstream,
            $this->requested_at + (int) config('assistant.stream_seconds'),
            fn() => $this->stopped ? 'client' : null,
            function () use ($reply, $broadcaster, &$flushed_at) {
                if ((microtime(true) - $flushed_at) * 1000 < (int) config('assistant.flush_ms')) {
                    return;
                }

                $flushed_at = microtime(true);
                $this->stopped = ! $this->show($reply, $broadcaster);
            },
        );

        return $relay->run(fn(string $event, string $data) => $reply->add($data));
    }

    /**
     * Saves the reply's text so far, then broadcasts it: what the user was
     * shown is always saved.
     *
     * @return bool Whether the message still runs.
     */
    private function show(AssistantReply $reply, AssistantBroadcaster $broadcaster): bool
    {
        $text = $reply->text();

        if ($text === $this->shown) {
            return AssistantMessage::isRunning($this->message_id, $this->attempt);
        }

        if (! AssistantMessage::saveText($this->message_id, $this->attempt, AssistantReply::textOutput($text))) {
            return false;
        }

        $this->shown = $text;
        $broadcaster->text($text);

        return true;
    }

    /**
     * Ends the message with the reply, and counts what it cost.
     *
     * @param  array<int, AssistantMessage> $rows The conversation's, this one last.
     * @param  array<string, mixed> $summary AssistantRelay::run()'s.
     * @return int What it cost, 0 when it is not counted.
     */
    private function finish(AssistantMessage $message, array $rows, AssistantReply $reply, array $summary, int $input_tokens, int $prefix_tokens): int
    {
        $model = (string) config('assistant.model');
        $finished = $summary['ended_by'] === 'upstream';
        $values = ['stop_reason' => $reply->stopReason()];
        $output = null;

        if ($finished && $reply->isRefusal()) {
            $status = AssistantMessage::REFUSED;
        } elseif ($finished && ($output = $reply->output()) !== null) {
            $status = AssistantMessage::DONE;
        } elseif ($summary['ended_by'] === 'deadline' && $reply->text() !== '') {
            $status = AssistantMessage::STOPPED;
            $output = AssistantReply::textOutput($reply->text());
        } else {
            $status = AssistantMessage::FAILED;
            $values += $finished ? [] : ['error_type' => 'upstream_unavailable'];
        }

        if ($output !== null) {
            $values += ['output' => $output, 'tokens' => $message->tokens + AssistantTranscript::estimateTokens($output)];
        } else {
            $values += ['output' => null];
        }

        $cost = $finished
            ? AssistantMeter::costMicros($summary['usage'], $summary['model'] ?? $model)
            : AssistantMeter::cutOffMicros($summary, $model, $input_tokens, $prefix_tokens);

        $counted = DB::transaction(function () use ($message, $rows, $status, $values, $summary, $cost) {
            $ended = AssistantMessage::end($this->message_id, $this->attempt, $status, $values);

            if ($ended) {
                AssistantConversation::query()->where('id', $message->assistant_conversation_id)->update(['updated_at' => now()]);
            }

            if ($ended && $status === AssistantMessage::REFUSED) {
                foreach (AssistantTranscript::afterRefusal($rows) as $id => $input) {
                    AssistantMessage::query()->where('id', $id)->update(['input' => Crypt::encryptString($input)]);
                }
            }

            // Ended by something else: it was stopped, or deleted.
            $status = $ended ? $status : AssistantMessage::STOPPED;

            // Anthropic's failure, not the user's doing.
            if ($status === AssistantMessage::FAILED && in_array($summary['ended_by'], ['upstream_cut', 'upstream_error'], true)) {
                return 0;
            }

            // The user pays for what they got: a whole reply, or what was
            // shown of one cut short. The rest is kept apart.
            AssistantMeter::record($this->ids, $cost, match ($status) {
                AssistantMessage::DONE => true,
                AssistantMessage::REFUSED => false,
                default => $this->shown !== '' || ($ended && isset($values['output'])),
            }, $summary);

            return $cost;
        }, 3);

        // Whoever pays for it: the hourly limit is on what it costs us.
        AssistantMeter::countHourly($cost);

        return $counted;
    }

    /**
     * Ends the message `failed`: no reply, and nothing counted.
     *
     * @param  array<string, mixed> $fields For the turn's log line.
     * @return array<string, mixed> Them, with the error.
     */
    private function fail(string $error_type, ?int $retry_after, array $fields = []): array
    {
        AssistantMessage::end($this->message_id, $this->attempt, AssistantMessage::FAILED, [
            'output' => null,
            'error_type' => $error_type,
            'retry_after' => $retry_after,
        ]);

        return $fields + ['error_type' => $error_type, 'cost_micros' => 0];
    }

    /**
     * The JSON body for Anthropic. The conversation goes in as the text it
     * was stored as.
     *
     * @param  string $messages JSON text (AssistantTranscript::messages()).
     * @param  array<int, array<string, mixed>> $tools
     */
    private static function body(string $messages, array $tools): string
    {
        $fallback = (string) config('assistant.fallback_model');

        $body = json_encode([
            'model' => config('assistant.model'),
            'max_tokens' => (int) config('assistant.max_tokens'),
            'stream' => true,
            // Tools, then the system prompt: both fixed, so one cached prefix
            // serves every account. The top-level marker caches the history.
            'tools' => $tools,
            'tool_choice' => ['type' => 'auto'],
            'system' => [[
                'type' => 'text',
                'text' => AssistantPrompt::text(),
                'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h'],
            ]],
            'cache_control' => ['type' => 'ephemeral'],
            'thinking' => [
                'type' => 'adaptive',
                'block_binding' => ['prefix_mismatch_behavior' => config('assistant.prefix_mismatch_behavior')],
            ],
            'output_config' => ['effort' => config('assistant.effort')],
        ] + ($fallback === '' ? [] : ['fallbacks' => [['model' => $fallback]]]), AssistantReply::FLAGS);

        return substr($body, 0, -1) . ',"messages":' . $messages . '}';
    }

    /**
     * Maps an upstream refusal to the `error_type` and `retry_after` the
     * client reads.
     *
     * @param  array<string, mixed> $error
     * @return array{0: string, 1: int|null}
     */
    public static function upstreamRefusal(int $status, array $error): array
    {
        $type = $error['type'] ?? '';

        if (in_array($status, [429, 529], true) || in_array($type, ['rate_limit_error', 'overloaded_error'], true)) {
            return ['upstream_busy', 30];
        }

        if ($status === 400 && str_contains(strtolower((string) ($error['message'] ?? '')), 'too long')) {
            return ['too_long', null];
        }

        return ['upstream_unavailable', 30];
    }
}
