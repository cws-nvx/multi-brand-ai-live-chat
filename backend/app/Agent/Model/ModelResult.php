<?php

namespace App\Agent\Model;

/**
 * What a model decided for a turn:
 *  - answer        a reply text (still checked by the reply checker);
 *  - handoff       the model is unsure / it is sensitive -> staff;
 *  - out_of_scope  off-topic -> the fixed out-of-scope line (D-21);
 *  - unavailable   no model configured (phase 3) or switched off;
 *  - error         failed or too slow (phase 4: 8 s per call, 1 retry, 15 s).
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
    ) {
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE);
    }
}
