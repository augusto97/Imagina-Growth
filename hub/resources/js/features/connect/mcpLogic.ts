import type { Ability, Workspace } from '@/api/types';

/*
 * Lógica pura de /conectar-mcp (0.34.0, revisión de módulos A14; docs/api-publica.md §11): Claude o ChatGPT pide conectarse al
 * servidor MCP con OAuth. La persona elige el negocio y el asistente queda con lo que su rol permite en ese negocio.
 */

/** La conexión que esa persona ya tiene con ese asistente (0.90.0): vuelve a aprobar cuando a la de antes le falta un permiso. */
export interface McpConnected {
    workspace: string;
    scopes: string[];
}

/** Los negocios donde la persona puede conectarlo: donde su rol le permite algo desde ahí. */
export function mcpWorkspaces(workspaces: Workspace[] | undefined): Workspace[] {
    return (workspaces ?? []).filter((w) => mcpScopes(w.abilities).length > 0);
}

/** ¿El plan del negocio incluye el servidor MCP? Sin la lista de módulos no se sabe: se deja elegir y el hub decide. */
export function workspaceHasMcp(workspace: Workspace): boolean {
    return workspace.modules === undefined || workspace.modules.includes('mcp');
}

/** El negocio elegido al abrir: el que ya tenía conectado; con uno solo que tenga el MCP, ese; con varios, ninguno (la persona elige). */
export function initialMcpWorkspace(eligible: Workspace[], connected?: McpConnected | null): string {
    const usable = eligible.filter(workspaceHasMcp);
    const before = usable.find((w) => w.id === connected?.workspace);
    return before?.id ?? (eligible.length === 1 && usable.length === 1 ? (usable[0]?.id ?? '') : '');
}

/** Lo que se aprueba de más frente a la conexión que ya tenía en ese negocio; vacío si es la primera vez. */
export function newMcpScopes(scopes: string[], workspaceId: string, connected?: McpConnected | null): string[] {
    return connected?.workspace === workspaceId ? scopes.filter((s) => !connected.scopes.includes(s)) : [];
}

/**
 * Lo que podrá hacer Claude o ChatGPT según el rol (el mismo cálculo de McpOAuthScopes en el hub, que es el que manda):
 * ver ventas y hallazgos quien ve los tableros; segmentos y clientes con acceso a todos los contactos; correos y teléfonos completos
 * solo quien puede exportar; proponer campañas y segmentos en borrador quien maneja el marketing; ver y cambiar lo que
 * sabe el agente con IA quien atiende la bandeja (0.70.0; se aplica directo solo si la administra), y los leads y sus tareas quien los
 * trabaja (0.90.0; un asesor, los que lleva).
 */
export function mcpScopes(abilities: Ability[]): string[] {
    const scopes = abilities.includes('viewDashboards') ? ['analytics:read'] : [];
    if (abilities.includes('viewAllContacts')) scopes.push('segments:read', 'contacts:read');
    if (abilities.includes('exportContacts')) scopes.push('contacts:pii');
    if (abilities.includes('manageMarketing')) scopes.push('campaigns:write');
    if (abilities.includes('useInbox')) scopes.push('agent:read', 'agent:write');
    if (abilities.includes('useLeads')) scopes.push('leads:read', 'leads:write');
    return scopes;
}

/** Solo una ruta de /oauth/authorize del mismo hub (volver después de entrar). */
export function safeResumeUrl(url: string | undefined): string | null {
    return url !== undefined && url.startsWith('/oauth/authorize?') ? url : null;
}
