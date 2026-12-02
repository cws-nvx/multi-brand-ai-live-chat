<?php

/*
| Chat settings (phase 2 decisions).
*/
return [

    // P2-12: message length limit (also enforced by the database).
    'max_message_length' => 2000,

    // P2-12: a player may send at most this many messages per minute.
    'player_messages_per_minute' => 20,

    // Typing signals per minute (per user) - plenty for real typing.
    'typing_signals_per_minute' => 30,

    // Brief: "GET /api/chat/conversation -> current chat + last 50 messages".
    'thread_page_size' => 50,

    // P2-03: close a chat after this many minutes of player silence that
    // follows a brand-side message. Never while the player is waiting.
    'auto_close_minutes' => (int) env('CHAT_AUTO_CLOSE_MINUTES', 30),

];
