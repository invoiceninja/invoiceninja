<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

/*
 * The in-app AI assistant. The server keeps the conversation, has the model
 * reply to it and counts what that costs. The client runs every tool call itself, through the MCP
 * endpoint with the user's own token, and asks the user before any change.
 *
 * Values here are defaults. The runtime switches (off, per tool, per account,
 * the beta allowlist, blocked client versions) are changed without a deploy
 * by `php artisan ninja:assistant`.
 */
return [
    'api_key' => env('ANTHROPIC_API_KEY', ''),
    'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
    'anthropic_version' => '2026-10-21',
    'betas' => ['thinking-binding-controls-2026-08-01', 'server-side-fallback-2026-07-01'],

    // The keys of the only accounts that get the assistant, separated by
    // commas: to try it in production, where nobody else sees it. Empty, any
    // account may (on hosted, the beta and `ninja:assistant allow` decide).
    'account_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASSISTANT_ACCOUNT_KEYS', ''))), 'strlen')),

    'model' => env('ASSISTANT_MODEL', 'claude-opus-5-5'),
    'effort' => env('ASSISTANT_EFFORT', 'low'),
    // What answers instead, in the same call, when the model's safety
    // classifiers decline a request. Named rather than `default`, so that it
    // is never one of Anthropic's "Covered Models", which can not be used
    // with zero data retention. Empty: the refusal stands.
    'fallback_model' => env('ASSISTANT_FALLBACK_MODEL', 'claude-opus-4-8'),
    // Thinking counts against this, so it is well above any reply.
    'max_tokens' => 32000,
    // `error` makes a replayed conversation that no longer matches its
    // thinking blocks fail loudly in CI; production drops the stale block.
    'prefix_mismatch_behavior' => env('ASSISTANT_PREFIX_MISMATCH', 'drop_block'),

    // Off, the model is offered only the read tools (the read-only beta).
    'offer_writes' => (bool) env('ASSISTANT_OFFER_WRITES', false),

    // Per curated tool (AssistantTools), keyed by name:
    // `min_client_version` is the first app version that can run it. An
    // older app (or one that sends no X-CLIENT-VERSION) is not offered the
    // tool, and its tools_hash is of the set without it. For example:
    // 'find_expenses' => ['min_client_version' => '5.2.0'].
    'tools' => [],

    // The consent text the clients show. Raise it with a client release that
    // carries the new text: a user agrees again before the next message, and
    // an app that only has an older text is told to update (3: the first to
    // store the conversation here).
    'consent_version' => 3,

    // US dollars per million tokens, per model. A fallback attempt is billed
    // at the rate of the model that ran it.
    'pricing' => [
        'claude-opus-5-5' => ['input' => 4, 'output' => 20, 'cache_read' => 0.2, 'cache_write_5m' => 5, 'cache_write_1h' => 8],
        'claude-opus-5' => ['input' => 5, 'output' => 25, 'cache_read' => 0.5, 'cache_write_5m' => 6.25, 'cache_write_1h' => 10],
        'claude-opus-4-8' => ['input' => 5, 'output' => 25, 'cache_read' => 0.5, 'cache_write_5m' => 6.25, 'cache_write_1h' => 10],
    ],

    // A reply stopped partway reports little of its output, and hidden
    // thinking streams empty deltas: each attempt counts at least this many
    // output tokens per second it ran (capped at max_tokens), or what was
    // relayed if more.
    'cut_output_tokens_per_second' => 60,
    // One stopped before its message_start counts its input estimate, this
    // share of it read from the cache (a conversation is sent whole every
    // time, so most of it is).
    'assumed_cache_read_share' => 0.8,

    // Daily allowance per account in US cents, by plan. One user may spend at
    // most `user_share` of it.
    'daily_budget_cents' => [
        'trial' => 200,
        'pro' => 300,
        'enterprise' => 600,
        'self_host' => 0, // 0 = unlimited: the key is the owner's own.
    ],
    'user_share' => 0.5,

    // Hosted: the share of what its plan costs that an account may spend in a
    // calendar month (UTC). 0 = no limit.
    'monthly_share' => is_numeric(env('ASSISTANT_MONTHLY_SHARE')) ? (float) env('ASSISTANT_MONTHLY_SHARE') : 0.25,
    // US dollars a month, by the most users the plan is for. A year costs
    // ten months. Keep in step with invoiceninja.com/pricing-plans.
    'plan_prices' => [
        'pro' => [1 => 14],
        'enterprise' => [2 => 18, 5 => 32, 10 => 54, 20 => 84, 30 => 120, 50 => 160, 100 => 300],
    ],
    // A trial pays nothing: what it may spend in all, in US cents. 0 = no
    // limit.
    'trial_cents' => 100,

    // Requests per minute per account.
    'requests_per_minute' => 20,
    // Estimated input tokens per minute per account (the whole conversation
    // is resent each turn, so a tool loop on a long one adds up fast): about
    // three turns at max_input_tokens. The first turn of a minute always
    // passes, max_input_tokens bounding it. 0 = no limit. The tools and the
    // prompt the server adds to every turn are not counted here, only in
    // what it costs.
    'input_tokens_per_minute' => 500000,
    // The global hourly / daily spend in US cents after which every new turn
    // is refused; 0 = no limit. Unset, hosted fails closed on
    // `hosted_global_cents` ($50 an hour, $500 a day) and a self-hosted
    // server (its owner's own key) has no limit.
    'global_hourly_cents' => env('ASSISTANT_GLOBAL_HOURLY_CENTS'),
    'global_daily_cents' => env('ASSISTANT_GLOBAL_DAILY_CENTS'),
    'hosted_global_cents' => ['hourly' => 5000, 'daily' => 50000],

    // A reply is cut off this many seconds after its request.
    'stream_seconds' => 180,

    // A reply is written by a queued job (App\Jobs\Assistant\StreamAssistantTurn)
    // on this queue (null: the connection's default). Its workers need a
    // timeout above `stream_seconds` + 30, and the connection's
    // `retry_after` above that. Each reply holds its worker until it is
    // written: on hosted, give it a queue of its own, whose workers are how
    // many replies run at once. On the `sync` connection the reply runs after
    // the 202 is sent, in the request's own process, and the client polls it.
    'queue' => env('ASSISTANT_QUEUE'),
    // Seconds a message may wait for a worker; one that waited longer fails,
    // busy. Null: 60 on hosted, 120 self-hosted (a cron worker may start only
    // once a minute). At most 45 short of `stream_seconds`, which counts from
    // the request.
    'queue_wait_seconds' => env('ASSISTANT_QUEUE_WAIT_SECONDS'),
    // How often a reply's new text is saved and broadcast on the user's
    // private channel (`assistant.turn`), and whether it was stopped checked.
    'flush_ms' => (int) env('ASSISTANT_FLUSH_MS', 500),
    // After a broadcast this slow nothing is broadcast for a minute: the
    // clients poll.
    'broadcast_slow_ms' => 2000,

    // A conversation with no message for this long is over. They are deleted
    // hourly, so within a day.
    'conversation_hours' => 23,

    // A conversation larger than this is refused with `too_long` before it
    // costs anything: estimated at 4 bytes a token for ASCII and a token for
    // each other character (a CJK character is about one), and a request
    // over 4 bytes a token is refused before it is even validated. The tools and
    // the prompt are not counted here either.
    'max_input_tokens' => 150000,
];
