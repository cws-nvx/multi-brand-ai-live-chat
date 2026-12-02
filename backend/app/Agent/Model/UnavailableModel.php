<?php

namespace App\Agent\Model;

/**
 * Phase 3 (P3-09): there is no real model yet. Every turn that would need
 * one goes quietly to staff ("needs the full assistant"). Makes no network
 * call and costs nothing.
 */
final class UnavailableModel implements ModelClient
{
    public function respond(ModelRequest $request): ModelResult
    {
        return ModelResult::unavailable();
    }
}
