<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Intelligence\Ai\Support\PanelAi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lo que una petición del panel le pide a la IA tiene plazo y cupo (0.84.0, `PanelAi`). A lo que no usa la IA no le cambia nada. */
final class LimitPanelAi
{
    public function handle(Request $request, Closure $next): Response
    {
        return PanelAi::during(fn (): Response => $next($request));
    }
}
