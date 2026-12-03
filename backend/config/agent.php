<?php

/*
| Agent pipeline settings (phase 3 decisions).
*/
return [

    // P3-01 turn collector: messages sent within this many seconds of each
    // other are answered as ONE turn.
    'turn_collect_seconds' => 2,

    // Where turns run: the dedicated "agent" queue (see config/queue.php,
    // connection "redis-agent"). Tests set this to "sync" in phpunit.xml.
    'queue_connection' => env('AGENT_QUEUE_CONNECTION', 'redis-agent'),
    'queue' => 'agent',

    // If a turn has been "in progress" longer than this, it is treated as
    // crashed and the next message may start a new turn.
    'stale_turn_seconds' => 60,

    // P2-13: automatic reassurance lines while waiting for staff (only when
    // the player writes again; never on a timer).
    'max_reassurances' => 2,

    // R2-01: instant answers only for one short, simple request.
    'shortcut_max_chars' => 120,

    // P3-05: this many attempts to trick the assistant in one chat puts the
    // staff flag "Suspicious messages" on it.
    'injection_flag_threshold' => 2,

    // Persona style per brand (D-12): "warm" may use one light emoji on
    // friendly lines; "calm" never uses emoji. Time zone for dates shown.
    'brands' => [
        'acme' => ['style' => 'warm', 'timezone' => 'Asia/Kuala_Lumpur'],
        'orbit' => ['style' => 'calm', 'timezone' => 'Asia/Singapore'],
    ],

    // Phase 4: the real model (P4-01, P4-02, P4-07). Model names come from
    // each brand's settings (tenant_ai_settings: model_main / model_fallback).
    'deepseek' => [
        'base_url' => rtrim((string) env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'), '/'),
        'api_key' => env('DEEPSEEK_API_KEY'),
        // Brief: 8 s per call, one retry on the fallback model, 15 s in total.
        'call_timeout_seconds' => 8,
        // Phase 5: ~1 in 5-7 connection attempts is silently dropped on the
        // internet path (measured). A normal connect takes 0.01-0.04 s (0.11 s
        // at most with the secure handshake), so a dead attempt is abandoned
        // after 1.0 s and the SAME model is tried again (nothing was sent, no
        // cost), up to 3 attempts in all, inside the 8 s per call. Only then
        // the backup model. User chose option B (1.0 s x 3) over 1.5 s x 3,
        // 1.5 s x 2 and 1.0 s x 2: fastest average, worst case no slower than
        // the old way, backup almost never needed (decision log, phase 5).
        'connect_timeout_seconds' => 1.0,
        'connect_attempts' => 3,
        'turn_budget_seconds' => 15,
        'max_tool_rounds' => 3,
        // Production key on a shared account (2026-12-03): the key is
        // ONLY ever sent to this exact host (a wrong DEEPSEEK_BASE_URL sends
        // nothing), and at most this many model calls per minute in total.
        'allowed_host' => 'api.deepseek.com',
        // One answer can take 2-4 calls (look-up, answer, maybe a rewrite):
        // 60 calls ~ 15-30 answers a minute - a firm brake, still enough for
        // the eval and a busy demo (30 would have choked both).
        'max_calls_per_minute' => 60,
        'max_output_tokens' => 400,
        'temperature' => 0.3,
        // USD per 1 million tokens at PEAK time (P4-07: always the peak
        // price = an upper bound, never under-reported). Verified on
        // api-docs.deepseek.com/quick_start/pricing on 2026-12-02.
        'prices' => [
            'deepseek-flash' => ['input_cache_miss' => 0.30, 'input_cache_hit' => 0.006, 'output' => 1.20],
            'deepseek-v4-pro' => ['input_cache_miss' => 1.32, 'input_cache_hit' => 0.044, 'output' => 3.96],
        ],
    ],

    // P4-07: every real spend is ALSO appended to this file, outside the
    // database, so resetting the database (migrate:fresh) can never wipe the
    // spend counter and let the app pass the cap across resets.
    'spend_ledger_path' => storage_path('app/ai-spend-ledger.jsonl'),

    // P4-05 layer L3: the database role the tools read through (read-only,
    // four tables). Created by docker/postgres/init/02-... (or by hand once).
    'readonly_role' => 'chat_agent',

    // P4-08: a rewrite (safety problem or wrong language) is only attempted
    // if at least this many seconds of the turn budget are left.
    'rewrite_min_seconds_left' => 4,

    // P3-08 / P4-07 / D-17: ONE cap for everything (both brands, eval, smoke
    // test), in US dollars. Every model call reserves its worst-case cost
    // first and is refused if that could pass the cap; at the cap, automatic
    // answers switch themselves off for every brand.
    // Not set (or 0) = no cap = NO live model calls at all.
    'spend_cap_usd' => (float) env('AI_SPEND_CAP_USD', 0) > 0 ? (float) env('AI_SPEND_CAP_USD') : null,

];
