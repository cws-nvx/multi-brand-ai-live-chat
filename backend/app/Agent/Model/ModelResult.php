<?php

namespace App\Agent\Model;

/**
 * What a model decided for a turn:
 *  - answer        a reply text (still checked by the reply checker);
 *  - handoff       the model is unsure / it is sensitive / an action is needed -> staff;
 *  - out_of_scope  off-topic -> the fixed out-of-scope line (D-21);
 *  - unavailable   no model configured, no key, no cap, or the cap would be passed;
 *  - error         failed, too slow, or broken output (brief: 8 s per call, 1 retry, 15 s).
 */
final class ModelResult
{
    public const ANSWER = 'answer';

    public const HANDOFF = 'handoff';

    public const OUT_OF_SCOPE = 'out_of_scope';

    public const UNAVAILABLE = 'unavailable';

    public const ERROR = 'error';

    public function __construct(
        public readonly string $kind,
        public readonly ?string $text = null,
        public readonly ?string $reason = null,
        public readonly ?string $model = null,
        public readonly int $tokensIn = 0,
        public readonly int $tokensOut = 0,
        public readonly float $costUsd = 0.0,
        public readonly ?string $promptVersion = null,
        public readonly bool $fallbackUsed = false,
        /** @var list<array{model: string, kind: string, seconds: float, detail: string, at: string}> P5-06 failed calls in this request */
        public readonly array $failures = [],
    ) {
    }

    public static function unavailable(?string $reason = null): self
    {
        return new self(self::UNAVAILABLE, reason: $reason);
    }
}
