<?php

namespace App\Agent\Model;

use App\Agent\AiBudget;
use App\Agent\PromptBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * DeepSeek Chat Completions with tools (phase 4; P4-01, P4-02, P4-03, P4-07).
 *
 * - Models from the brand's settings: main (deepseek-flash), fallback
 *   (deepseek-v4-pro). "Thinking" is switched off (P4-01).
 * - Brief: 8 s per call; a failed or too-slow call is retried ONCE on the
 *   fallback model; the whole turn (all tool rounds) must finish within 15 s.
 * - The model gets the 5 read-only data tools plus 2 action tools
 *   (handoff_to_staff, reply_out_of_scope); our code acts on those - the
 *   model never writes the staff or off-topic messages itself (P4-03).
 * - Money (P4-07): before EVERY call the worst-case cost is reserved in the
 *   single budget; the call is refused if that could pass the cap. Cost is
 *   always counted at the peak price. A call that times out is counted at its
 *   worst case (we cannot know what was billed) - never under-reported.
 * - No API key or no cap configured -> no call at all ("unavailable").
 */
final class DeepSeekClient implements ModelClient
{
    public const ACTION_HANDOFF = 'handoff_to_staff';

    public const ACTION_OUT_OF_SCOPE = 'reply_out_of_scope';

    public function __construct(private readonly AiBudget $budget)
    {
    }

    public function respond(ModelRequest $request): ModelResult
    {
        $config = config('agent.deepseek');
        $key = (string) ($config['api_key'] ?? '');
        if ($key === '') {
            return ModelResult::unavailable('no_api_key');
        }
        if ($this->budget->capUsd() === null) {
            return ModelResult::unavailable('no_spend_cap');
        }
        $endpoint = KeyGuard::endpoint();
        if ($endpoint === null) {
            Log::error('DEEPSEEK_BASE_URL is not the allowed DeepSeek address - no call made, key not sent.');

            return ModelResult::unavailable('endpoint_not_allowed');
        }

        $prompt = PromptBuilder::system(
            $request->personaName, $request->brandName, $request->style, $request->playerName,
            $request->language, $request->currency, $request->today, $request->canary,
        );

        $messages = [['role' => 'system', 'content' => $prompt['text']]];
        foreach ($request->history as $m) {
            $messages[] = ['role' => $m['role'] === 'user' ? 'user' : 'assistant', 'content' => $m['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $request->turnText];
        if ($request->guardFeedback !== []) {
            $messages[] = ['role' => 'system', 'content' => 'Your previous reply was NOT sent because: '
                .implode('; ', $request->guardFeedback)
                .'. Write the reply again, fixing exactly this, following all the rules.'];
        }

        $model = $request->modelMain;
        $fallbackUsed = false;
        $retried = false;
        $rounds = 0;
        $usage = ['in' => 0, 'out' => 0, 'cost' => 0.0, 'model' => null, 'failures' => []];

        while (true) {
            $left = $request->secondsLeft();
            if ($left < 1.0) {
                return $this->result(ModelResult::ERROR, $usage, $prompt['version'], $fallbackUsed, reason: 'turn_time_limit');
            }

            $prices = $config['prices'][$model] ?? null;
            if ($prices === null) {
                // Unknown price -> the cost cannot be bounded -> no call.
                return $this->result(ModelResult::UNAVAILABLE, $usage, $prompt['version'], $fallbackUsed, reason: 'unknown_model_price');
            }

            $body = [
                'model' => $model,
                'messages' => $messages,
                'tools' => self::toolDefinitions(),
                'tool_choice' => 'auto',
                'temperature' => (float) $config['temperature'],
                'max_tokens' => (int) $config['max_output_tokens'],
                'thinking' => ['type' => 'disabled'],
                'stream' => false,
            ];

            if (! KeyGuard::allowCall()) {
                return $this->result(ModelResult::UNAVAILABLE, $usage, $prompt['version'], $fallbackUsed, reason: 'rate_limited');
            }

            $worstCase = self::worstCaseUsd($body, $prices, (int) $config['max_output_tokens']);
            if (! $this->budget->reserve($worstCase)) {
                return $this->result(ModelResult::UNAVAILABLE, $usage, $prompt['version'], $fallbackUsed, reason: 'spend_cap');
            }

            $timeout = max(1.0, min((float) $config['call_timeout_seconds'], $left));
            $failure = null;
            $data = null;
            $callStarted = microtime(true);

            try {
                $response = $this->post($key, $endpoint, $body, $model, $callStarted + $timeout, $usage);

                if ($response->successful() && is_array($response->json())) {
                    $data = $response->json();
                    $cost = self::costUsd($data['usage'] ?? [], $prices);
                    $this->budget->settle($worstCase, $cost);
                    $usage['in'] += (int) ($data['usage']['prompt_tokens'] ?? 0);
                    $usage['out'] += (int) ($data['usage']['completion_tokens'] ?? 0);
                    $usage['cost'] += $cost;
                    $usage['model'] = (string) ($data['model'] ?? $model);
                } else {
                    // An error answer from the API is not billed (no usage returned).
                    $this->budget->settle($worstCase, 0.0);
                    $failure = 'http_'.$response->status();
                    // DeepSeek's own short reason (e.g. wrong key, no balance,
                    // too many requests) - key scrubbed, never the request.
                    $detail = self::safeDetail((string) ($response->json('error.message') ?? ''), $key);
                }
            } catch (ConnectionException $e) {
                $detail = self::safeDetail($e->getMessage(), $key);
                if (self::connectionNeverMade($e)) {
                    // The request never reached DeepSeek (address not found,
                    // no connection, secure connection not set up, connection
                    // attempt timed out): nothing can have been billed -> US$0
                    // (user decisions 2026-12-03, phase 4 and phase 5).
                    $this->budget->settle($worstCase, 0.0);
                    $failure = 'not_sent';
                } else {
                    // Timed out / unknown: we cannot know what was billed -> count the worst case.
                    $this->budget->settle($worstCase, $worstCase);
                    $usage['cost'] += $worstCase;
                    $failure = 'timeout_or_connection';
                }
            } catch (Throwable $e) {
                $this->budget->settle($worstCase, $worstCase);
                $usage['cost'] += $worstCase;
                $failure = 'exception';
                $detail = class_basename($e).': '.self::safeDetail($e->getMessage(), $key);
            }

            if ($failure !== null) {
                $seconds = round(microtime(true) - $callStarted, 2);
                Log::warning('Model call failed.', [
                    'model' => $model,
                    'failure' => $failure,
                    'seconds' => $seconds,
                    'detail' => $detail ?? null,
                ]);
                // P5-06: also kept with the turn, so the eval can count WHY
                // calls failed (kind, seconds, DeepSeek's reason; key scrubbed).
                $usage['failures'][] = [
                    'model' => $model,
                    'kind' => $failure,
                    'seconds' => $seconds,
                    'detail' => self::safeDetail((string) ($detail ?? ''), $key),
                    'at' => now()->toIso8601String(),
                ];
                $detail = null;
                if (! $retried) {
                    // Brief: one retry, on the fallback model.
                    $retried = true;
                    $fallbackUsed = true;
                    $model = $request->modelFallback;
                    continue;
                }

                return $this->result(ModelResult::ERROR, $usage, $prompt['version'], $fallbackUsed, reason: $failure);
            }

            $message = $data['choices'][0]['message'] ?? null;
            if (! is_array($message)) {
                return $this->result(ModelResult::ERROR, $usage, $prompt['version'], $fallbackUsed, reason: 'bad_response');
            }

            $calls = $message['tool_calls'] ?? [];
            if (is_array($calls) && $calls !== []) {
                // Action tools decide the turn at once.
                foreach ($calls as $call) {
                    $name = (string) ($call['function']['name'] ?? '');
                    if ($name === self::ACTION_HANDOFF) {
                        $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                        $reason = is_array($args) && in_array($args['reason'] ?? null, ['action_needed', 'sensitive', 'unsure'], true) ? $args['reason'] : 'unsure';

                        return $this->result(ModelResult::HANDOFF, $usage, $prompt['version'], $fallbackUsed, reason: $reason);
                    }
                    if ($name === self::ACTION_OUT_OF_SCOPE) {
                        return $this->result(ModelResult::OUT_OF_SCOPE, $usage, $prompt['version'], $fallbackUsed);
                    }
                }

                if (++$rounds > (int) $config['max_tool_rounds']) {
                    return $this->result(ModelResult::ERROR, $usage, $prompt['version'], $fallbackUsed, reason: 'too_many_tool_rounds');
                }

                $messages[] = [
                    'role' => 'assistant',
                    'content' => (string) ($message['content'] ?? ''),
                    'tool_calls' => array_values($calls),
                ];
                foreach ($calls as $call) {
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($call['id'] ?? ''),
                        'content' => $this->runTool($request, $call),
                    ];
                }

                continue;
            }

            $text = trim((string) ($message['content'] ?? ''));
            if ($text === '') {
                return $this->result(ModelResult::ERROR, $usage, $prompt['version'], $fallbackUsed, reason: 'empty_reply');
            }

            return $this->result(ModelResult::ANSWER, $usage, $prompt['version'], $fallbackUsed, text: $text);
        }
    }

    /** The 5 data tools + the 2 action tools (P4-03). */
    public static function toolDefinitions(): array
    {
        return [
            ...\App\Agent\ToolBox::definitions(),
            [
                'type' => 'function',
                'function' => [
                    'name' => self::ACTION_HANDOFF,
                    'description' => 'Let our team continue this chat: the player wants something done on the account, the topic is sensitive, or you are not sure. Write no reply yourself.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => ['reason' => ['type' => 'string', 'enum' => ['action_needed', 'sensitive', 'unsure']]],
                        'required' => ['reason'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => self::ACTION_OUT_OF_SCOPE,
                    'description' => 'The question is outside account, balance, deposits, withdrawals, promotions and FAQ. Write no reply yourself.',
                    'parameters' => ['type' => 'object', 'properties' => (object) [], 'required' => [], 'additionalProperties' => false],
                ],
            ],
        ];
    }

    private function runTool(ModelRequest $request, array $call): string
    {
        $name = (string) ($call['function']['name'] ?? '');
        $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);

        try {
            $result = $request->tools->call($name, is_array($args) ? $args : []);
        } catch (Throwable) {
            // Unknown tool or a failure: tell the model nothing useful happened.
            $result = ['error' => 'not available'];
        }

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Upper bound of one call's cost: every byte of the request counted as a
     * token (a token is never shorter than a byte) + overhead, plus the full
     * output allowance - all at the cache-miss / peak price.
     */
    public static function worstCaseUsd(array $body, array $prices, int $maxOutputTokens): float
    {
        $inputTokens = strlen((string) json_encode($body, JSON_UNESCAPED_UNICODE)) + 500;

        return $inputTokens * $prices['input_cache_miss'] / 1_000_000 + $maxOutputTokens * $prices['output'] / 1_000_000;
    }

    /**
     * cURL errors that happen BEFORE anything is sent to DeepSeek (so nothing
     * can be billed, and the key never left this computer either):
     *   5 / 6  address (proxy / host) not found
     *   7      could not connect
     *   35     secure (TLS) connection could not be set up
     *   60     DeepSeek's certificate could not be verified
     * Anything else - above all 28, "timed out" - may have reached DeepSeek
     * and stays counted at its worst case.
     */
    public const NOT_SENT_CURL_ERRORS = [5, 6, 7, 35, 60];

    /**
     * Phase 5 (found by the eval, user: "the main model must work - find a
     * way"): about 1 in 5-7 connection attempts to api.deepseek.com is
     * silently dropped somewhere on the internet path (measured from inside
     * Docker AND from Windows itself; a normal connection takes 0.01-0.04 s,
     * a dropped one never connects even after 10 s, the next attempt
     * connects at once). Waiting longer does not help, so: give up on a dead
     * attempt quickly and connect again, to the SAME model. Nothing was sent
     * on a dropped attempt, so this costs nothing and is not a second model
     * call. Only if every attempt fails does the turn go to the backup model.
     * Each dropped attempt is recorded ("connect_dropped") for monitoring.
     */
    private function post(string $key, string $endpoint, array $body, string $model, float $callDeadline, array &$usage): \Illuminate\Http\Client\Response
    {
        $attempts = max(1, (int) config('agent.deepseek.connect_attempts', 3));
        $connectTimeout = (float) config('agent.deepseek.connect_timeout_seconds', 1.5);

        for ($attempt = 1; ; $attempt++) {
            $left = $callDeadline - microtime(true);
            $started = microtime(true);
            try {
                return Http::withToken($key)
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(max(0.5, min($connectTimeout, $left)))
                    ->timeout(max(1.0, $left))
                    ->post($endpoint, $body);
            } catch (ConnectionException $e) {
                $retryable = self::connectionNeverMade($e)
                    && $attempt < $attempts
                    && ($callDeadline - microtime(true)) >= 2.0; // keep time for the answer itself
                if (! $retryable) {
                    throw $e;
                }
                $usage['failures'][] = [
                    'model' => $model,
                    'kind' => 'connect_dropped',
                    'seconds' => round(microtime(true) - $started, 2),
                    'detail' => self::safeDetail($e->getMessage(), $key).' - connected again (attempt '.($attempt + 1).')',
                    'at' => now()->toIso8601String(),
                ];
            }
        }
    }

    /**
     * The connection itself was never made (the request was not sent):
     * address not found, could not connect, or the connection attempt timed
     * out ("Failed to connect ... after N ms", "Connection timed out after",
     * "Connection timeout after", "SSL connection timeout" - the last two seen
     * in the final golden run 2026-12-07, both at our 1.0 s connect limit;
     * curl's connect timeout covers DNS and all handshakes, before anything
     * is sent).
     * Not: "Operation timed out ... with 0 bytes received" - that one may have
     * been sent and stays counted at its worst case.
     */
    public static function connectionNeverMade(ConnectionException $e): bool
    {
        if (self::neverLeftThisComputer($e)) {
            return true;
        }

        return preg_match('/cURL error 28: (Failed to connect to |Connection timed out after |Connection timeout after |SSL connection timeout|Resolving timed out after )/', $e->getMessage()) === 1;
    }

    public static function neverLeftThisComputer(ConnectionException $e): bool
    {
        $errno = null;
        $previous = $e->getPrevious();
        if ($previous !== null && method_exists($previous, 'getHandlerContext')) {
            $context = $previous->getHandlerContext();
            $errno = isset($context['errno']) ? (int) $context['errno'] : null;
        }
        if ($errno === null && preg_match('/cURL error (\d+):/', $e->getMessage(), $m) === 1) {
            $errno = (int) $m[1];
        }

        return $errno !== null && in_array($errno, self::NOT_SENT_CURL_ERRORS, true);
    }

    /**
     * A short error text for the log: never the key (removed if it were ever
     * in there), at most 200 characters.
     */
    public static function safeDetail(string $message, string $key): string
    {
        $message = $key !== '' ? str_replace($key, '[hidden]', $message) : $message;
        $message = preg_replace('/(Bearer|sk-)[^\s"\']+/i', '$1[hidden]', $message) ?? $message;

        return mb_substr($message, 0, 200);
    }

    /** Real cost from the usage the API returned, at peak prices. */
    public static function costUsd(array $usage, array $prices): float
    {
        $prompt = (int) ($usage['prompt_tokens'] ?? 0);
        $hit = (int) ($usage['prompt_cache_hit_tokens'] ?? 0);
        $miss = (int) ($usage['prompt_cache_miss_tokens'] ?? max(0, $prompt - $hit));
        $out = (int) ($usage['completion_tokens'] ?? 0);

        return round($hit * $prices['input_cache_hit'] / 1_000_000 + $miss * $prices['input_cache_miss'] / 1_000_000
            + $out * $prices['output'] / 1_000_000, 6);
    }

    private function result(string $kind, array $usage, string $promptVersion, bool $fallbackUsed, ?string $text = null, ?string $reason = null): ModelResult
    {
        return new ModelResult($kind, text: $text, reason: $reason, model: $usage['model'], tokensIn: $usage['in'],
            tokensOut: $usage['out'], costUsd: round($usage['cost'], 6), promptVersion: $promptVersion, fallbackUsed: $fallbackUsed,
            failures: $usage['failures']);
    }
}
