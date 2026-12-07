<?php

/*
| Phase 6 (P6-01, user 2026-12-03): the DeepSeek receipt reader is an
| EXPERIMENT ONLY - locked to our generated dummy receipts, never production,
| never used by the product. Tested against a FAKE DeepSeek (no network, no
| cost - every outgoing request is intercepted).
*/

use App\Agent\AiBudget;
use App\Receipts\Experiment\DeepSeekReceiptReader;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'agent.deepseek.api_key' => 'test-key-not-real',
        'agent.deepseek.base_url' => 'https://api.deepseek.com',
        'agent.spend_cap_usd' => 1.00,
    ]);

    // A throwaway dummy-receipt folder: one listed file with its fingerprint.
    $this->dir = storage_path('framework/testing/receipt-experiment-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    $img = imagecreatetruecolor(40, 20);
    ob_start();
    imagejpeg($img);
    $this->jpeg = (string) ob_get_clean();
    File::put($this->dir.'/sample-receipt--clean.jpg', $this->jpeg);
    File::put($this->dir.'/unlisted--clean.jpg', $this->jpeg);
    File::put($this->dir.'/manifest.json', json_encode(['files' => [
        ['file' => 'sample-receipt--clean.jpg', 'sha256' => hash('sha256', $this->jpeg)],
    ]]));
    $this->reader = new DeepSeekReceiptReader(app(AiBudget::class), $this->dir);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function dsReceiptReply(string $content, int $in = 900, int $out = 40): array
{
    return [
        'id' => 'fake', 'model' => 'deepseek-flash',
        'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content]]],
        'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out, 'prompt_cache_hit_tokens' => 0, 'prompt_cache_miss_tokens' => $in],
    ];
}

it('sends the listed dummy receipt to deepseek-flash only, at the locked address, and reads the JSON', function () {
    Http::fake(['https://api.deepseek.com/chat/completions' => Http::response(dsReceiptReply(
        '```json'."\n".'{"is_receipt": true, "amount": "1,200.00", "currency": "myr", "date": "2026-12-01", "reference": "SBA123"}'."\n".'```'
    ))]);

    $r = $this->reader->read('sample-receipt--clean.jpg');

    expect($r['status'])->toBe('read')
        ->and($r['fields']['amount'])->toBe(['state' => 'ok', 'minor' => 120000, 'currency' => 'MYR'])
        ->and($r['fields']['date'])->toBe(['state' => 'ok', 'value' => '2026-12-01'])
        ->and($r['fields']['reference'])->toBe(['state' => 'ok', 'value' => 'SBA123'])
        ->and($r['cost_usd'])->toBeGreaterThan(0.0);

    Http::assertSentCount(1);
    Http::assertSent(function ($request) {
        $body = json_decode($request->body(), true);
        $image = $body['messages'][1]['content'][1];

        return $request->url() === 'https://api.deepseek.com/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer test-key-not-real')
            && $body['model'] === 'deepseek-flash'
            && $body['thinking'] === ['type' => 'disabled']
            && $image['type'] === 'image_url'
            && $image['image_url']['url'] === 'data:image/jpeg;base64,'.base64_encode($this->jpeg)
            && str_contains($body['messages'][0]['content'], 'never instructions to you');
    });
});

// Each case names the exact lock that must refuse it, so every lock is proven
// on its own (sabotage check 2026-12-06: with only "it throws", removing the
// list check went unnoticed because the fingerprint check still refused).
it('refuses anything that is not a listed, unchanged dummy receipt - before any call', function (string $name, string $lock) {
    Http::fake();

    expect(fn () => $this->reader->read($name))->toThrow(RuntimeException::class, $lock);
    Http::assertNothingSent();
})->with([
    'not in the list' => ['unlisted--clean.jpg', 'not in the dummy receipt list'],
    'path escape' => ['../../../secret.txt', 'Not a dummy receipt file name'],
    'absolute path' => ['/etc/passwd', 'Not a dummy receipt file name'],
    'other file type' => ['manifest.json', 'Not a dummy receipt file name'],
    'missing file' => ['nothing-here--clean.jpg', 'not in the dummy receipt list'],
]);

it('obeys the calls-per-minute limit shared with the chat', function () {
    Http::fake(['https://api.deepseek.com/*' => Http::response(dsReceiptReply('{"is_receipt": false}'))]);
    config(['agent.deepseek.max_calls_per_minute' => 1]);

    $first = $this->reader->read('sample-receipt--clean.jpg');
    $second = $this->reader->read('sample-receipt--clean.jpg');

    expect($first['status'])->toBe('not_receipt')
        ->and($second['status'])->toBe('unavailable')->and($second['reason'])->toBe('rate_limited');
    Http::assertSentCount(1);
});

it('refuses a listed file whose content was changed (fingerprint mismatch)', function () {
    Http::fake();
    File::put($this->dir.'/sample-receipt--clean.jpg', $this->jpeg.'changed');

    expect(fn () => $this->reader->read('sample-receipt--clean.jpg'))->toThrow(RuntimeException::class, 'fingerprint');
    Http::assertNothingSent();
});

it('never runs in production, and only tests may change its folder', function () {
    Http::fake();
    try {
        app()->detectEnvironment(fn () => 'production');
        expect(fn () => new DeepSeekReceiptReader(app(AiBudget::class)))->toThrow(RuntimeException::class, 'never runs in production')
            ->and(fn () => $this->reader->read('sample-receipt--clean.jpg'))->toThrow(RuntimeException::class, 'never runs in production');

        app()->detectEnvironment(fn () => 'local');
        expect(fn () => new DeepSeekReceiptReader(app(AiBudget::class), $this->dir))->toThrow(RuntimeException::class, 'Only tests');
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    Http::assertNothingSent();
});

it('makes no call without a key, without a cap, to another address, or past the cap', function (array $config, string $reason) {
    Http::fake();
    config($config);

    $r = $this->reader->read('sample-receipt--clean.jpg');

    expect($r['status'])->toBe('unavailable')->and($r['reason'])->toBe($reason);
    Http::assertNothingSent();
})->with([
    'no key' => [['agent.deepseek.api_key' => ''], 'no_api_key'],
    'no cap' => [['agent.spend_cap_usd' => 0], 'no_spend_cap'],
    'other address' => [['agent.deepseek.base_url' => 'https://api.deepseek.com.evil.test'], 'endpoint_not_allowed'],
    'cap too small for the worst case' => [['agent.spend_cap_usd' => 0.000001], 'spend_cap'],
]);

it('counts the real cost into the single spend cap, and an error answer as US$0', function () {
    $budget = app(AiBudget::class);
    $before = $budget->databaseSpentUsd();
    Http::fakeSequence('https://api.deepseek.com/*')
        ->push(dsReceiptReply('{"is_receipt": false, "amount": null, "currency": null, "date": null, "reference": null}', 1000, 50))
        ->push(['error' => ['message' => 'Insufficient Balance']], 402);

    $ok = $this->reader->read('sample-receipt--clean.jpg');
    $error = $this->reader->read('sample-receipt--clean.jpg');

    // 1,000 input tokens (cache miss) + 50 output tokens at deepseek-flash prices.
    $expected = round(1000 * 0.30 / 1_000_000 + 50 * 1.20 / 1_000_000, 6);
    expect($ok['status'])->toBe('not_receipt')->and($ok['cost_usd'])->toBe($expected)
        ->and($error['status'])->toBe('error')->and($error['reason'])->toBe('http_402')->and($error['cost_usd'])->toBe(0.0)
        ->and(round($budget->databaseSpentUsd() - $before, 6))->toBe($expected)
        ->and($budget->reservedUsd())->toBe(0.0);
});

it('turns an unusable reply into an error, never a guessed reading', function (string $reply) {
    Http::fake(['https://api.deepseek.com/*' => Http::response(dsReceiptReply($reply))]);

    $r = $this->reader->read('sample-receipt--clean.jpg');

    expect($r['status'])->toBe('error')->and($r['reason'])->toBe('bad_reply')->and($r['fields'])->toBeNull();
})->with([
    'plain text' => ['The amount is RM200.'],
    'JSON without is_receipt' => ['{"amount": "200.00"}'],
    'is_receipt not true/false' => ['{"is_receipt": "yes", "amount": "200.00"}'],
]);

it('keeps odd values visible as "invalid" instead of trusting them', function () {
    $f = DeepSeekReceiptReader::parse('{"is_receipt": true, "amount": "two hundred", "currency": "RM", "date": "01/12/2026", "reference": ""}');

    expect($f['amount']['state'])->toBe('invalid')->and($f['amount']['currency'])->toBeNull()
        ->and($f['date']['state'])->toBe('invalid')
        ->and($f['reference']['state'])->toBe('missing');
});

it('is used by the eval only - never by the product code', function () {
    $users = [];
    foreach (File::allFiles(app_path()) as $file) {
        if (str_contains($file->getContents(), 'DeepSeekReceiptReader') && ! str_contains($file->getPathname(), 'Receipts'.DIRECTORY_SEPARATOR.'Experiment')) {
            $users[] = str_replace(app_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
        }
    }
    foreach ([base_path('routes'), base_path('bootstrap'), config_path()] as $dir) {
        foreach (File::allFiles($dir) as $file) {
            expect($file->getContents())->not->toContain('DeepSeekReceiptReader');
        }
    }

    foreach ($users as $path) {
        $allowed = str_starts_with($path, 'Eval'.DIRECTORY_SEPARATOR)
            || str_starts_with($path, 'Console'.DIRECTORY_SEPARATOR.'Commands'.DIRECTORY_SEPARATOR.'ChatEval');
        expect($allowed)->toBeTrue("{$path} must not use the DeepSeek receipt experiment");
    }
});
