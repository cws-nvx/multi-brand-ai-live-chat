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
     * @param  list<array{role: string, content: string}>  $history  earlier messages of the CURRENT chat only (P2-03)
     * @param  list<string>  $guardFeedback  why the previous attempt was blocked (one retry, R2-04)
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
    ) {
    }

    /** @param list<string> $problems */
    public function withGuardFeedback(array $problems): self
    {
        return new self($this->language, $this->personaName, $this->personaTone, $this->brandName,
            $this->turnText, $this->history, $this->tools, $problems);
    }
}
