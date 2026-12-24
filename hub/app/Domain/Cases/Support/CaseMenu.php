<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use Illuminate\Support\Facades\DB;

/**
 * Dónde sale «Casos» en el menú sin que nadie lo pida (0.91.0): desde el primero, también si se anuló, porque alguien lo va a buscar ahí; y, desde la
 * 0.93.0, si el agente los abre, para saber a dónde van a llegar antes de que llegue el primero. Lo demás (el formulario prendido o pedirlo en los
 * ajustes) está en los ajustes del negocio.
 */
final class CaseMenu
{
    /**
     * @param  array<int, string>  $workspaceIds
     * @return array<string, int> los negocios, por su ID
     */
    public static function used(array $workspaceIds): array
    {
        $agents = DB::table('ai_agent_settings')->whereIn('workspace_id', $workspaceIds)->whereIn('permissions->'.OwnThings::OPEN_CASE, AgentAction::PERMISSIONS)->select('workspace_id');

        return array_flip(array_map('strval', DB::table('support_cases')->whereIn('workspace_id', $workspaceIds)->select('workspace_id')->union($agents)->pluck('workspace_id')->all()));
    }
}
