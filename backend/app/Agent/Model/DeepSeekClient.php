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
        $usage = ['in' => 0, 'out' => 0, 'cost' => 0.0, 'model' => null];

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
                $response = Http::withToken($key)
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(min(3.0, $timeout))
                    ->timeout($timeout)
                    ->post($endpoint, $body);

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
                if (self::neverLeftThisComputer($e)) {
                    // The request never reached DeepSeek (address not found,
                    // no connection, secure connection not set up): nothing
                    // can have been billed -> US$0 (user decision 2026-12-03).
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
                Log::warning('Model call failed.', [
                    'model' => $model,
                    'failure' => $failure,
                    'seconds' => round(microtime(true) - $callStarted, 2),
                    'detail' => $detail ?? null,
                ]);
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
            tokensOut: $usage['out'], costUsd: round($usage['cost'], 6), promptVersion: $promptVersion, fallbackUsed: $fallbackUsed);
    }
}
