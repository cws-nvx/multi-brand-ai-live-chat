<?php

/*
| Phase 5 (2026-12-03): the help offer. The AI ends an answer with the
| approved sentence only when the player cannot solve it alone; a plain "yes"
| right after it goes QUIETLY to staff (like asking for a person, P3-02),
| decided by our code - and only right after our offer.
*/

require_once __DIR__.'/AgentHelpers.php';

use App\Agent\Texts;
use App\Chat\ChatBroadcast;
use App\Chat\Jobs\AutoCloseIfIdle;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\Support\ScriptedModel;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    Event::fake([ChatBroadcast::class]);
    Bus::fake([AutoCloseIfIdle::class]);
    $this->ravi = seededUser('ravi@acme.test');
});

function offerThenReply(object $test, string $offerLanguage, string $reply): void
{
    scriptedModel()->then(function ($request) use ($offerLanguage) {
        $request->tools->call('get_account_summary');
        $request->tools->call('get_recent_transactions');

        return ScriptedModel::answer('Your balance is RM0.00. '.Texts::get('help_offer', $offerLanguage, 'warm'));
    });
    playerSends($test->ravi, 'Why is my balance zero?');
    playerSends($test->ravi, $reply);
}

it('sends a plain "yes" right after our offer quietly to staff, high priority, quoting the real question', function (string $offerLanguage, string $yes) {
    offerThenReply($this, $offerLanguage, $yes);

    $conversation = latestConversation($this->ravi);
    expect($conversation->status)->toBe('handed_off')
        ->and($conversation->handoff_reason)->toBe('accepted_help')
        ->and($conversation->priority)->toBe(1)
        ->and(aiReplies($this->ravi))->toHaveCount(1)                       // nothing sent after the "yes"
        ->and(latestTurn($this->ravi)->tokens_in)->toBe(0)                  // decided by our code, no AI
        ->and($conversation->handoff_summary)->toContain('Why is my balance zero?');
})->with([
    ['en', 'yes'], ['en', 'Yes please!'], ['en', 'ok'], ['en', 'sure, thanks'],
    ['ms', 'boleh'], ['ms', 'ya boleh'], ['ms', 'ok terima kasih'],
    ['zh', '好的'], ['zh', '需要'], ['zh', '要'], ['zh', '好的谢谢'],
]);

it('does not treat other replies after the offer as a yes', function (string $reply) {
    offerThenReply($this, 'en', $reply);

    expect(latestConversation($this->ravi)->handoff_reason)->not->toBe('accepted_help');
})->with(['no thanks', 'not now', 'what is my last deposit?', 'yes but why was it rejected?', '不用了']);  // 不用了 = no need

it('does not treat "yes" as accepting help when we did not offer it', function () {
    scriptedModel()->then(ScriptedModel::answer('Happy to help with your account.'));
    playerSends($this->ravi, 'can you help me with my account please');
    playerSends($this->ravi, 'yes');

    expect(latestConversation($this->ravi)->handoff_reason)->not->toBe('accepted_help');
});

it('gives the AI the offer sentence in the reply language, word for word', function (string $language) {
    $prompt = \App\Agent\PromptBuilder::system('Aina', 'ACME', 'warm', 'Ravi', $language, 'MYR', '2026-12-03', 'ref-000000000000')['text'];

    expect($prompt)->toContain(Texts::get('help_offer', $language, 'warm'))->not->toContain('{help_offer}');
})->with(['en', 'ms', 'zh']);
