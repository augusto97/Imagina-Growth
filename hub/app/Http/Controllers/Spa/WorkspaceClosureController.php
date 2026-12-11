<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Workspaces\Actions\CloseWorkspace;
use App\Domain\Workspaces\Actions\ReopenWorkspace;
use App\Domain\Workspaces\Models\User;
use App\Http\Controllers\Spa\Concerns\Presenters;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Cerrar este negocio» y volver a abrirlo (0.34.0, revisión de módulos A14, modulos.md M01). Solo el dueño
 * (`ws.deleteWorkspace`); cerrar pide escribir el nombre del negocio.
 */
final class WorkspaceClosureController
{
    /** POST /api/w/{workspace}/close {confirm_name} */
    public function close(Request $request, CurrentWorkspace $current, CloseWorkspace $close): JsonResponse
    {
        Gate::authorize('ws.deleteWorkspace');
        $data = $request->validate(['confirm_name' => ['required', 'string', 'max:120']]);
        /** @var User $user */
        $user = $request->user();
        $workspace = $close->handle($current->get(), $user, $data['confirm_name']);

        return response()->json(Presenters::workspace($workspace, $current->role()));
    }

    /** POST /api/w/{workspace}/reopen */
    public function reopen(Request $request, CurrentWorkspace $current, ReopenWorkspace $reopen): JsonResponse
    {
        Gate::authorize('ws.deleteWorkspace');
        /** @var User $user */
        $user = $request->user();
        $workspace = $reopen->handle($current->get(), $user);

        return response()->json(Presenters::workspace($workspace, $current->role()));
    }
}
