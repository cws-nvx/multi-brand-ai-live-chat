<?php

namespace App\Agent;

use App\Models\Conversation;
use App\Models\User;

/**
 * Everything the pipeline needs about one turn, gathered by TurnRunner.
 * The pipeline only READS this; all writes happen in TurnRunner.
 */
final class TurnContext
{
    public const MODE_AGENT = 'agent';

    /** The chat is already with staff (handed off): only waiting rules apply. */
    public const MODE_WITH_STAFF = 'with_staff';

    /**
     * @param  list<string>  $texts  the player's messages in this turn (secrets already hidden)
     * @param  list<array{role: string, content: string}>  $history  earlier messages of this chat
     * @param  list<string>  $otherBrandNames
     */
    public function __construct(
        public readonly string $mode,
        public readonly Conversation $conversation,
        public readonly User $player,
        public readonly array $texts,
        public readonly bool $secretHiddenInTurn,
        public readonly array $history,
        public readonly bool $aiEnabled,
        public readonly string $personaName,
        public readonly string $personaTone,
        public readonly string $brandName,
        public readonly array $otherBrandNames,
        public readonly string $style,
        public readonly string $timezone,
        public readonly string $currency,
        public readonly int $reassurancesSent,
        public readonly bool $staffReplied,
        public readonly string $modelMain = 'deepseek-flash',
        public readonly string $modelFallback = 'deepseek-v4-pro',
        /** @var list<\App\Models\Attachment> phase 6: receipt photos sent in this turn */
        public readonly array $images = [],
    ) {
    }

    public function text(): string
    {
        return implode("\n", $this->texts);
    }

    /** The same turn with different player text (e.g. without the bot question). */
    public function withTexts(array $texts): self
    {
        return new self($this->mode, $this->conversation, $this->player, $texts, $this->secretHiddenInTurn,
            $this->history, $this->aiEnabled, $this->personaName, $this->personaTone, $this->brandName,
            $this->otherBrandNames, $this->style, $this->timezone, $this->currency, $this->reassurancesSent,
            $this->staffReplied, $this->modelMain, $this->modelFallback, $this->images);
    }
}
