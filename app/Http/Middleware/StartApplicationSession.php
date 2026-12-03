<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession;

class StartApplicationSession extends StartSession
{
    protected function saveSession($request): void
    {
        // A presença pode ser renovada por uma aba aberta durante a inatividade.
        if (! $request->routeIs('support.admin.presence')) {
            parent::saveSession($request);
        }
    }
}
