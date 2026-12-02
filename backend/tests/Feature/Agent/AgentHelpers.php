<?php

/*
| Helpers shared by the agent feature tests.
*/

use App\Agent\Model\ModelClient;
use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Tests\Support\ScriptedModel;

/** Use a scripted stand-in model for this test (no network, no cost). */
function scriptedModel(): ScriptedModel
{
    $model = new ScriptedModel;
    app()->instance(ModelClient::class, $model);

    return $model;
}

/** The player sends one message (the turn runs right away: tests use the sync queue). */
function playerSends(User $player, string $body): array
{
    app('auth')->forgetGuards();
    $response = test()->postJson('/api/chat/messages', ['body' => $body], loginAs($player));
    app('auth')->forgetGuards();
    $response->assertSuccessful();

    return $response->json('message');
}

/** Automatic (brand-side, written by the assistant) messages in the player's latest chat. */
function aiReplies(User $player): array
{
    return asBrand($player->tenant_id, function () use ($player) {
        $conversation = Conversation::where('user_id', $player->id)->orderByDesc('id')->firstOrFail();

        return Message::where('conversation_id', $conversation->id)->where('sender_type', 'ai')->orderBy('id')->pluck('body')->all();
    });
}

function latestConversation(User $player): Conversation
{
    return asBrand($player->tenant_id, fn () => Conversation::where('user_id', $player->id)->orderByDesc('id')->firstOrFail());
}

function latestTurn(User $player): AiTurn
{
    return asBrand($player->tenant_id, fn () => AiTurn::orderByDesc('id')->firstOrFail());
}
