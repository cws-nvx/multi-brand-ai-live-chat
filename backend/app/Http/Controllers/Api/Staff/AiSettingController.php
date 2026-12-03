<?php

namespace App\Http\Controllers\Api\Staff;

use App\Agent\AiSwitch;
use App\Http\Controllers\Controller;
use App\Models\AiSettingChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The brand's "automatic answers on/off" switch for staff (P3-08).
 * GET shows the state, the spend so far, the cap and the change log;
 * POST switches it (logged with who and why).
 */
final class AiSettingController extends Controller
{
    public function __construct(private readonly AiSwitch $switch)
    {
    }

    public function show(): JsonResponse
    {
        return new JsonResponse($this->state());
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $this->switch->set((bool) $validated['enabled'], $request->user(), $validated['reason'] ?? null);
        } catch (RuntimeException $e) {
            return new JsonResponse(['message' => $e->getMessage()] + $this->state(), 409);
        }

        return new JsonResponse($this->state());
    }

    private function state(): array
    {
        $settings = $this->switch->settings();

        return [
            'enabled' => (bool) $settings->ai_enabled,
            'persona_name' => $settings->persona_name,
            // This brand's own spend; the cap is shared by all brands (P4-07).
            'spent_usd' => $this->switch->brandSpentUsd(),
            'cap_usd' => $this->switch->capUsd(),
            'cap_reached' => $this->switch->capReached(),
            'changes' => AiSettingChange::query()->with('actor')->orderByDesc('id')->limit(20)->get()
                ->map(fn (AiSettingChange $c) => [
                    'id' => $c->id,
                    'enabled' => $c->enabled,
                    'actor_type' => $c->actor_type,
                    'actor_name' => $c->actor?->name,
                    'reason' => $c->reason,
                    'created_at' => $c->created_at?->toIso8601String(),
                ])->all(),
        ];
    }
}
