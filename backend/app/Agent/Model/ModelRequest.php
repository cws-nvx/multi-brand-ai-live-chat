<?php

namespace App\Agent\Model;

use App\Agent\ToolBox;

/**
 * Everything a model needs for one turn. Player and brand are NOT in here as
 * ids: the ToolBox is already bound to the logged-in player and brand.
 */
final class ModelRequest
{
    /**
     * @param  list<array{role: string, content: string}>  $history  earlier messages of the CURRENT chat only (P2-03, P4-05 L4)
     * @param  list<string>  $guardFeedback  why the previous attempt was not sent (one rewrite, R2-04 / P4-08)
     * @param  float  $deadline  monotonic time (hrtime seconds) by which the whole turn must be done (15 s)
     */
    public function __construct(
        public readonly string $language,
        public readonly string $personaName,
        public readonly string $personaTone,
        public readonly string $brandName,
        public readonly string $turnText,
        public readonly array $history,
        public readonly ToolBox $tools,
        public readonly array $guardFeedback = [],
        public readonly string $style = 'calm',
        public readonly string $currency = 'MYR',
        public readonly string $today = '',
        public readonly string $playerName = '',
        public readonly string $canary = '',
        public readonly string $modelMain = 'deepseek-flash',
        public readonly string $modelFallback = 'deepseek-v4-pro',
        public readonly float $deadline = PHP_FLOAT_MAX,
    ) {
    }

    /** @param list<string> $problems */
    public function withGuardFeedback(array $problems): self
    {
        $args = get_object_vars($this);
        $args['guardFeedback'] = $problems;

        return new self(...$args);
    }

    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    public function secondsLeft(): float
    {
        return $this->deadline - self::now();
    }
}
