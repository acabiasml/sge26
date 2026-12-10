<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession;

class StartApplicationSession extends StartSession
{
    protected function saveSession($request): void
    {
        // Consultas periódicas de abas abertas não renovam o prazo de inatividade.
        if (! $request->routeIs('support.admin.presence', 'academic-years.calendar.state')) {
            parent::saveSession($request);
        }
    }
}
