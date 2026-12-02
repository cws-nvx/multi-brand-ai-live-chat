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

    // P3-08 / D-17: when the recorded spend for a brand reaches this many US
    // dollars, the brand's automatic answers switch themselves off.
    // Not set (or 0) = no cap configured; phase 4 refuses live model calls
    // without a cap.
    'spend_cap_usd' => (float) env('AI_SPEND_CAP_USD', 0) > 0 ? (float) env('AI_SPEND_CAP_USD') : null,

];
