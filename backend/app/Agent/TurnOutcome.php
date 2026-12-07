<?php

namespace App\Agent;

use App\Models\AiTurn;

/**
 * What the pipeline decided for one turn. TurnRunner turns it into messages,
 * a status change, staff flags and the turn record.
 */
final class TurnOutcome
{
    public string $route = AiTurn::ROUTE_NO_REPLY;

    public ?string $reason = null;

    /** @var list<array{kind: string, text: string}> */
    public array $replies = [];

    public bool $handoff = false;

    public int $priority = 0;

    /** @var list<string> */
    public array $flags = [];

    public int $abuseIncrement = 0;

    public int $injectionIncrement = 0;

    public bool $guardBlocked = false;

    /** @var list<string> */
    public array $guardProblems = [];

    /** @var list<string> */
    public array $tools = [];

    public ?string $model = null;

    public int $tokensIn = 0;

    public int $tokensOut = 0;

    public float $costUsd = 0.0;

    public ?string $promptVersion = null;

    public bool $fallbackUsed = false;

    /** @var list<string> P4-08 quality fixes: emoji_removed, wrong_language */
    public array $quality = [];

    /** @var list<array<string, mixed>> P5-06 why model calls failed (kind, seconds, reason; key scrubbed) */
    public array $modelFailures = [];

    /** @var list<array{problems: list<string>, text: string}> replies our checker STOPPED (developers only) */
    public array $blockedDrafts = [];

    /** What the staff summary should quote (default: the player's last message). */
    public ?string $summaryQuote = null;

    /** Phase 6: replaces the staff summary's second line (the receipt reading). */
    public ?string $summaryLine2 = null;

    /** @var list<array{attachment_id: int, status: string, fields: ?array, match: ?array, summary: string}> phase 6 readings, staff only */
    public array $receiptReadings = [];

    public function __construct(public string $language)
    {
    }

    public function flag(string $flag): void
    {
        if (! in_array($flag, $this->flags, true)) {
            $this->flags[] = $flag;
        }
    }
}
