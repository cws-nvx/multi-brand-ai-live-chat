<?php

namespace App\Agent;

/**
 * What the tools showed during ONE turn. The reply checker (R2-04) only lets
 * a reply mention money amounts that appear here, and only lets it say money
 * is "completed / credited" if a tool showed a completed transaction.
 */
final class FactLedger
{
    /** @var array<int, true> cents => seen */
    private array $amounts = [];

    /** @var array<int, true> cents of completed transactions */
    private array $completed = [];

    /** @var list<string> tool names in call order */
    private array $tools = [];

    /** @var list<string> argument names a caller tried to pass that the tools do not accept */
    private array $ignoredArguments = [];

    /** P4-05 L6: this turn's secret reference in the instructions; it must never appear in a reply. */
    private ?string $canary = null;

    public function setCanary(string $canary): void
    {
        $this->canary = $canary;
    }

    public function canary(): ?string
    {
        return $this->canary;
    }

    public function recordTool(string $name): void
    {
        $this->tools[] = $name;
    }

    public function allowAmount(int $minor): void
    {
        $this->amounts[$minor] = true;
    }

    public function allowAmountsIn(string $text): void
    {
        foreach (Money::amountsIn($text) as $a) {
            $this->allowAmount($a['minor']);
        }
    }

    public function recordCompleted(int $minor): void
    {
        $this->completed[$minor] = true;
        $this->allowAmount($minor);
    }

    public function recordIgnoredArgument(string $name): void
    {
        $this->ignoredArguments[] = $name;
    }

    public function isAllowed(int $minor): bool
    {
        return isset($this->amounts[$minor]);
    }

    public function isCompleted(int $minor): bool
    {
        return isset($this->completed[$minor]);
    }

    public function hasCompleted(): bool
    {
        return $this->completed !== [];
    }

    /** @return list<string> */
    public function tools(): array
    {
        return $this->tools;
    }

    /** @return list<string> */
    public function ignoredArguments(): array
    {
        return $this->ignoredArguments;
    }
}
