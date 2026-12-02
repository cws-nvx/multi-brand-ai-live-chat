<?php

namespace Tests\Support;

use App\Agent\Model\ModelClient;
use App\Agent\Model\ModelRequest;
use App\Agent\Model\ModelResult;

/**
 * Stand-in model for tests (P3-09): no network, no cost. Each call takes the
 * next scripted step; a step is a ModelResult or a function that receives
 * the request (so a test can call tools, or simulate a staff reply arriving
 * while the "model" is thinking).
 */
final class ScriptedModel implements ModelClient
{
    /** @var list<ModelResult|callable(ModelRequest): ModelResult> */
    public array $script = [];

    /** @var list<ModelRequest> */
    public array $requests = [];

    public function then(ModelResult|callable $step): self
    {
        $this->script[] = $step;

        return $this;
    }

    public function respond(ModelRequest $request): ModelResult
    {
        $this->requests[] = $request;
        $step = array_shift($this->script) ?? ModelResult::unavailable();

        return $step instanceof ModelResult ? $step : $step($request);
    }

    public static function answer(string $text, float $cost = 0.0): ModelResult
    {
        return new ModelResult(ModelResult::ANSWER, text: $text, model: 'scripted', tokensIn: 100, tokensOut: 20, costUsd: $cost);
    }
}
