<?php

namespace App\Console\Commands;

use App\Agent\AiBudget;
use App\Agent\Model\DeepSeekClient;
use App\Agent\Model\KeyGuard;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The first live call (P4-09): ONE tiny request ("reply OK") to check the
 * key, the model name, speed, the usage fields and the cost - inside the
 * spend cap like every other call. Never prints the key.
 *
 *   php artisan agent:ping                    # main model (deepseek-flash)
 *   php artisan agent:ping --model=deepseek-v4-pro
 */
final class AgentPing extends Command
{
    protected $signature = 'agent:ping {--model=deepseek-flash : Model to call}';

    protected $description = 'Make ONE tiny live call to the model (within the spend cap) and report model, speed, tokens and cost.';

    public function handle(AiBudget $budget): int
    {
        $config = config('agent.deepseek');
        $model = (string) $this->option('model');
        $key = (string) ($config['api_key'] ?? '');

        if ($key === '') {
            $this->error('No DEEPSEEK_API_KEY configured - nothing sent.');

            return self::FAILURE;
        }
        if ($budget->capUsd() === null) {
            $this->error('No AI_SPEND_CAP_USD configured - live calls are not allowed. Nothing sent.');

            return self::FAILURE;
        }
        $endpoint = KeyGuard::endpoint();
        if ($endpoint === null) {
            $this->error('DEEPSEEK_BASE_URL is not https://api.deepseek.com - the key is not sent anywhere else. Nothing sent.');

            return self::FAILURE;
        }
        if (! KeyGuard::allowCall()) {
            $this->error('Call-rate limit reached - try again in a minute. Nothing sent.');

            return self::FAILURE;
        }
        $prices = $config['prices'][$model] ?? null;
        if ($prices === null) {
            $this->error("No price known for model {$model} - the cost cannot be bounded. Nothing sent.");

            return self::FAILURE;
        }

        $body = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => 'Reply with the single word OK.'],
                ['role' => 'user', 'content' => 'ping'],
            ],
            'max_tokens' => 5,
            'temperature' => 0,
            'thinking' => ['type' => 'disabled'],
            'stream' => false,
        ];

        $worstCase = DeepSeekClient::worstCaseUsd($body, $prices, 5);
        $this->line(sprintf('Cap US$%.2f · spent so far US$%.6f · this call reserves at most US$%.6f', $budget->capUsd(), $budget->spentUsd(), $worstCase));
        if (! $budget->reserve($worstCase)) {
            $this->error('This call could pass the spend cap - nothing sent.');

            return self::FAILURE;
        }

        $started = microtime(true);
        try {
            $response = Http::withToken($key)->acceptJson()->asJson()
                ->connectTimeout(3)->timeout((float) $config['call_timeout_seconds'])
                ->post($endpoint, $body);
        } catch (Throwable $e) {
            if ($e instanceof ConnectionException && DeepSeekClient::neverLeftThisComputer($e)) {
                $budget->settle($worstCase, 0.0);
                $this->error('Call not sent (no connection to DeepSeek): '.DeepSeekClient::safeDetail($e->getMessage(), $key).' Counted as US$0 - nothing reached DeepSeek.');
            } else {
                $budget->settle($worstCase, $worstCase); // unknown -> counted at worst case
                $this->error('Call failed (no answer): '.class_basename($e).'. Counted at its worst case.');
            }

            return self::FAILURE;
        }
        $seconds = microtime(true) - $started;

        if (! $response->successful()) {
            $budget->settle($worstCase, 0.0);
            // The error body never contains our key; show only the status and the API's message.
            $this->error('API answered HTTP '.$response->status().': '.(string) ($response->json('error.message') ?? 'no message'));

            return self::FAILURE;
        }

        $usage = (array) $response->json('usage', []);
        $cost = DeepSeekClient::costUsd($usage, $prices);
        $budget->settle($worstCase, $cost);

        $this->info('Live call OK.');
        $this->table(['What', 'Value'], [
            ['Model asked', $model],
            ['Model that answered', (string) $response->json('model')],
            ['Reply', (string) $response->json('choices.0.message.content')],
            ['Time', sprintf('%.2f s', $seconds)],
            ['Usage fields returned', implode(', ', array_keys($usage))],
            ['Tokens in / out', ($usage['prompt_tokens'] ?? '?').' / '.($usage['completion_tokens'] ?? '?')],
            ['Cost (peak price)', sprintf('US$%.6f', $cost)],
            ['Spent so far (all)', sprintf('US$%.6f of US$%.2f', $budget->spentUsd(), $budget->capUsd())],
        ]);

        return self::SUCCESS;
    }
}
