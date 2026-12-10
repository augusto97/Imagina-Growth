import type { Workspace } from '@/api/types';

/**
 * Lógica pura de /connect (0.26.1, E13 de docs/revision-modulos-2026-12.md): con más de un negocio no se elige ninguno
 * por defecto. Una agencia que conecta la web de un cliente sin fijarse mezclaba los datos de dos negocios.
 */

/** Los negocios donde la persona puede conectar un sitio (dueño o administrador). */
export function connectableWorkspaces(workspaces: Workspace[] | undefined): Workspace[] {
    return (workspaces ?? []).filter((w) => w.abilities.includes('manageSites'));
}

/** El negocio elegido al abrir: con uno solo, ese; con varios, ninguno (la persona elige). */
export function initialConnectWorkspace(eligible: Workspace[]): string {
    return eligible.length === 1 ? (eligible[0]?.id ?? '') : '';
}

function normalized(text: string | null | undefined): string {
    return (text ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLocaleLowerCase('es')
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

/**
 * ¿El nombre del negocio se parece al del sitio que se conecta? Solo para marcarlo («Mismo nombre»), nunca para
 * elegirlo solo: dos clientes de una agencia pueden llamarse parecido.
 */
export function sameNameAsSite(workspaceName: string, siteName: string | null | undefined): boolean {
    const a = normalized(workspaceName);
    const b = normalized(siteName);
    return a !== '' && b !== '' && (a === b || a.includes(b) || b.includes(a));
}

/** Lo que se dice debajo del nombre de cada negocio: si ya tiene una web y cuál es su país. */
export type ConnectWorkspaceState = 'has_site' | 'site_disconnected' | 'no_site';

export function connectWorkspaceState(workspace: Workspace): ConnectWorkspaceState {
    const site = workspace.connections?.site;
    if (site === 'connected' || site === 'pending') {
        return 'has_site';
    }
    if (site === 'disconnected') {
        return 'site_disconnected';
    }
    return 'no_site';
}
