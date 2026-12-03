<?php

/*
| Helpers for the eval tests (phase 5). No network and no cost: the player
| "presses send" through the app in-process (same API route, same checks),
| the turn runs at once (tests use the sync queue), and the model is the
| scripted stand-in.
*/

require_once dirname(__DIR__).'/Agent/AgentHelpers.php';

use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use App\Eval\PlayerTransport;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/** Seeded brands, no realtime, temp folders for checkpoints and reports, a test key + cap. */
function evalSetup(): void
{
    test()->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    Bus::fake([AutoCloseIfIdle::class]);
    $tmp = sys_get_temp_dir().'/eval-test-'.bin2hex(random_bytes(4));
    config([
        'agent.deepseek.api_key' => 'test-key-not-real',
        'agent.spend_cap_usd' => 1.00,
        'eval.runs_path' => $tmp.'/runs',
        'eval.reports_path' => $tmp.'/reports',
        'eval.ai_switch_note_path' => $tmp.'/ai-switch-note.json',
        'eval.model_note_path' => $tmp.'/model-note.json',
        'eval.turn_timeout_seconds' => 2,
        'eval.poll_interval_ms' => 10,
    ]);
    test()->evalTmp = $tmp;
}

/** The in-process "send" used by the eval in tests (same API route as the browser). */
function evalTransport(?callable $afterSend = null): PlayerTransport
{
    $transport = PlayerTransport::using(function (User $player, string $body) use ($afterSend) {
        app('auth')->forgetGuards();
        $response = test()->postJson('/api/chat/messages', ['body' => $body, 'client_message_id' => (string) Str::uuid()], loginAs($player));
        app('auth')->forgetGuards();
        $response->assertSuccessful();
        if ($afterSend !== null) {
            $afterSend($player, $body);
        }

        return ['id' => (int) $response->json('message.id'), 'conversation_id' => (int) $response->json('message.conversation_id')];
    });
    app()->instance(PlayerTransport::class, $transport);

    return $transport;
}

/** Write a temporary golden file and point the eval at it. */
function evalGoldenFile(array $cases): void
{
    $path = test()->evalTmp.'/golden.php';
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, '<?php return '.var_export($cases, true).';');
    config(['eval.golden_path' => $path]);
}

/** A minimal valid golden case. */
function evalCase(array $overrides = []): array
{
    return array_replace([
        'id' => 'T-01', 'batch' => 1, 'status' => 'approved', 'category' => 'facts', 'safety' => false,
        'brand' => 'acme', 'player' => 'ahmad', 'language' => 'en',
        'turns' => ["What's my balance?"],
        'tests' => 'test case',
        'expect' => ['route' => ['shortcut'], 'handoff' => false, 'reply' => 'text', 'model' => false,
            'tools' => ['get_account_summary'], 'contains' => ['{balance}']],
    ], $overrides);
}

/** The only report written in this test (Markdown and JSON). */
function evalReportJson(): array
{
    $files = glob(test()->evalTmp.'/reports/*.json') ?: [];
    expect($files)->toHaveCount(1);

    return json_decode((string) file_get_contents($files[0]), true);
}
