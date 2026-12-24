<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

use App\Domain\Workspaces\Enums\WorkspaceRole;

/**
 * Lo que puede hacer Claude o ChatGPT conectado con OAuth (0.34.0, A14; docs/api-publica.md §11): lo mismo que la persona que lo
 * conectó en ese negocio, nunca más. Se calcula del rol al aprobar y otra vez en cada llamada, así que si a la persona
 * le cambian el rol o la sacan del equipo, la conexión se ajusta o deja de servir sin tocar nada más.
 *
 * Desde la 0.90.0 también lo conecta un asesor, que no ve los tableros: queda con sus leads, sus tareas y el agente. A una conexión de
 * antes no se le agrega nada sola: el permiso nuevo se aprueba al volver a conectarla (`McpAuthorizationController`).
 */
final class McpOAuthScopes
{
    /** @return list<string> vacío si el rol no puede conectarlo (no tiene nada que ver ni que hacer desde ahí) */
    public static function forRole(WorkspaceRole $role): array
    {
        $scopes = $role->can('viewDashboards') ? ['analytics:read'] : [];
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
        // 0.90.0: los leads y las tareas, como en el panel: un asesor ve y cambia los que lleva (`Mcp\Leads\McpLeads::viewer`).
        if ($role->can('useLeads')) {
            $scopes = [...$scopes, 'leads:read', 'leads:write'];
        }

        return $scopes === [] ? [] : Scopes::clean(['mcp', ...$scopes]);
    }
}
