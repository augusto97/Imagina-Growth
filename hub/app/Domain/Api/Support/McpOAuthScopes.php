<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

use App\Domain\Workspaces\Enums\WorkspaceRole;

/**
 * Lo que puede hacer Claude conectado con OAuth (0.34.0, A14; docs/api-publica.md §11): lo mismo que la persona que lo
 * conectó en ese negocio, nunca más. Se calcula del rol al aprobar y otra vez en cada llamada, así que si a la persona
 * le cambian el rol o la sacan del equipo, la conexión se ajusta o deja de servir sin tocar nada más.
 */
final class McpOAuthScopes
{
    /** @return list<string> vacío si el rol no puede conectarlo (sin acceso a los tableros) */
    public static function forRole(WorkspaceRole $role): array
    {
        if (! $role->can('viewDashboards')) {
            return [];
        }
        $scopes = ['mcp', 'analytics:read'];
        if ($role->can('viewAllContacts')) {
            $scopes = [...$scopes, 'segments:read', 'contacts:read'];
        }
        // Ver correos y teléfonos completos desde Claude es sacar datos de la plataforma: solo quien puede exportar.
        if ($role->can('exportContacts')) {
            $scopes[] = 'contacts:pii';
        }
        // Las campañas y segmentos que propone quedan en borrador hasta que alguien los aprueba.
        if ($role->can('manageMarketing')) {
            $scopes[] = 'campaigns:write';
        }
        // 0.70.0: lo que sabe el agente con IA, como en «Entrenar»: quien atiende la bandeja lo ve y propone cambios; se
        // aplican directo solo si administra la bandeja (UpdateAgentKnowledgeTool), si no van a «Por revisar».
        if ($role->can('useInbox')) {
            $scopes = [...$scopes, 'agent:read', 'agent:write'];
        }

        return Scopes::clean($scopes);
    }
}
