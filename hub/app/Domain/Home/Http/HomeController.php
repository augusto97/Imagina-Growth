<?php

declare(strict_types=1);

namespace App\Domain\Home\Http;

use App\Domain\Home\Queries\HomeOverview;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/w/{workspace}/home: el Inicio del dueño (docs/diseno/rediseno-v2.md §5 y enfoque-v3.md §4). Permiso `viewDashboards`.
 * Con `prefetch=1` (la precarga al pasar el puntero por el menú, 0.84.0) responde lo mismo sin marcar la visita.
 */
final class HomeController
{
    public function __invoke(Request $request, CurrentWorkspace $current, HomeOverview $home): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $user = $request->user();

        // 0.15.0: qué cifras se pueden abrir (los chats piden la bandeja; el nombre del cliente, ver todos los contactos).
        return response()->json($home->handle($current->get(), $user instanceof User ? $user : null, visit: ! $request->boolean('prefetch')) + ['can' => [
            'open_chats' => Gate::allows('ws.useInbox'),
            'open_sales' => true,
            'see_names' => Gate::allows('ws.viewAllContacts'),
            'manage_agent' => Gate::allows('ws.manageInbox'),
        ]]);
    }
}
