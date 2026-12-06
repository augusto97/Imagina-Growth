<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\MenuNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/me/menu-notice: la persona cerró el aviso de que el menú cambió (0.20.0, docs/diseno/enfoque-v3.md §3). Es
 * de la persona, no de un espacio de trabajo: no vuelve a salir en ninguno.
 */
final class MenuNoticeController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        MenuNotice::markSeen((string) $user->getKey());

        return response()->json(['menu_notice' => false]);
    }
}
