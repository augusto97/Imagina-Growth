import type { Ability, Workspace } from '@/api/types';

/*
 * Lógica pura de /conectar-mcp (0.34.0, revisión de módulos A14; docs/api-publica.md §11): Claude pide conectarse al
 * servidor MCP con OAuth. La persona elige el negocio y Claude queda con lo que su rol permite en ese negocio.
 */

/** Los negocios donde la persona puede conectar Claude: los que ve en sus tableros. */
export function mcpWorkspaces(workspaces: Workspace[] | undefined): Workspace[] {
    return (workspaces ?? []).filter((w) => w.abilities.includes('viewDashboards'));
}

/** ¿El plan del negocio incluye el servidor MCP? Sin la lista de módulos no se sabe: se deja elegir y el hub decide. */
export function workspaceHasMcp(workspace: Workspace): boolean {
    return workspace.modules === undefined || workspace.modules.includes('mcp');
}

/** El negocio elegido al abrir: con uno solo que tenga el MCP, ese; con varios, ninguno (la persona elige). */
export function initialMcpWorkspace(eligible: Workspace[]): string {
    const usable = eligible.filter(workspaceHasMcp);
    return eligible.length === 1 && usable.length === 1 ? (usable[0]?.id ?? '') : '';
}

/**
 * Lo que podrá hacer Claude según el rol (el mismo cálculo de McpOAuthScopes en el hub, que es el que manda):
 * ver ventas y hallazgos siempre; segmentos y clientes con acceso a todos los contactos; correos y teléfonos completos
 * solo quien puede exportar; proponer campañas y segmentos en borrador quien maneja el marketing; ver y cambiar lo que
 * sabe el agente con IA quien atiende la bandeja (0.70.0; se aplica directo solo si la administra).
 */
export function mcpScopes(abilities: Ability[]): string[] {
    if (!abilities.includes('viewDashboards')) return [];
    const scopes = ['analytics:read'];
    if (abilities.includes('viewAllContacts')) scopes.push('segments:read', 'contacts:read');
    if (abilities.includes('exportContacts')) scopes.push('contacts:pii');
    if (abilities.includes('manageMarketing')) scopes.push('campaigns:write');
    if (abilities.includes('useInbox')) scopes.push('agent:read', 'agent:write');
    return scopes;
}

/** Solo una ruta de /oauth/authorize del mismo hub (volver después de entrar). */
export function safeResumeUrl(url: string | undefined): string | null {
    return url !== undefined && url.startsWith('/oauth/authorize?') ? url : null;
}
