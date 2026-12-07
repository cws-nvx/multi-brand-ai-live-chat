<?php

/*
| Phase 5: `php artisan chat:eval`.
|
| The eval sends real chats through the real path (P5-02): HTTP request to
| the chat API as an eval test player -> queue -> agent-worker -> reply,
| and times what the player would feel (from pressing send to the answer).
*/
return [
    // Where the chat API answers. Inside the backend container the server
    // listens on port 8000.
    'base_url' => env('EVAL_BASE_URL', 'http://127.0.0.1:8000'),

    // The case files (single source of truth; docs/golden-set.md is
    // generated from the golden file with `chat:eval --list`).
    'golden_path' => resource_path('eval/golden.php'),
    'attacks_path' => resource_path('agent/attacks.php'),

    // Checkpoints (one folder per run, git-ignored) and the finished reports.
    'runs_path' => storage_path('app/eval/runs'),
    // The note an AI-off case leaves while a brand is switched off (P5-08).
    'ai_switch_note_path' => storage_path('app/eval/ai-switch-note.json'),
    // The note a model-comparison run leaves while both brands use one model.
    'model_note_path' => storage_path('app/eval/model-note.json'),
    'reports_path' => base_path('../docs/eval'),
    'golden_doc_path' => base_path('../docs/golden-set.md'),

    // A run's own spend limit (P5-09): when reached, the run PAUSES and asks.
    'max_spend_usd' => 0.10,

    // Never start a case when less than this is left under the global cap
    // (worst case of one turn: up to 4 calls, one rewrite, the backup model).
    // The DeepSeek client still checks every single call against the cap.
    'cap_margin_usd' => 0.03,

    // Expected cost of one AI-answered turn before any measurement exists
    // (measured 2026-12-03: deepseek-flash ~US$0.0006); used for estimates only.
    'default_turn_cost_usd' => 0.001,

    // How long to wait for a turn (2 s collect + max 15 s turn + queue).
    'turn_timeout_seconds' => 45,
    'poll_interval_ms' => 100,

    // After this many turns in a row with no answer at all, the run pauses
    // (the agent-worker is probably not running).
    'max_silent_timeouts' => 2,

    // Default number of runs per case (P5-07: pass = every run passes).
    // For the receipt eval: the number of DeepSeek passes (R5).
    'repeat' => 3,

    // Phase 6 receipt eval (`chat:eval --set=receipts`): the dummy pictures
    // (made by scripts/receipts/generate.py) and the expected cost of one
    // DeepSeek picture reading (documented maximum 1,024 tokens per image
    // + the instructions; used for the estimate only - every call is still
    // reserved at its worst case against the cap).
    'receipts_path' => resource_path('eval/receipts'),
    'receipt_picture_cost_usd' => 0.0006,
];
