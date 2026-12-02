<?php

namespace App\Agent\Model;

/**
 * The connection to a language model. Phase 3 ships UnavailableModel (no
 * model yet - P3-09); tests use a scripted stand-in; phase 4 adds DeepSeek.
 * The model reads facts ONLY through the ToolBox in the request.
 */
interface ModelClient
{
    public function respond(ModelRequest $request): ModelResult;
}
