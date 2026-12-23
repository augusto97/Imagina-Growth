import type { Me, Workspace } from '@/api/types';

/*
 * Franja «Estás como soporte en X · Volver» (0.34.0, revisión de módulos A14, modulos.md M22): quien entra a un cliente
 * por la agencia sin ser de su equipo (`support` de `/api/me`) ve en qué negocio está y vuelve al panel de agencia. Desde
 * la 0.44.0 también el administrador de la plataforma (`support_via = platform`), que vuelve a Plataforma.
 */

const ORIGIN_KEY = 'igr.agency.supportOrigin';

/** «Entrar» del panel de agencia guarda desde qué negocio se entró, para volver a ese mismo panel. */
export function rememberSupportOrigin(workspaceId: string): void {
    try {
        sessionStorage.setItem(ORIGIN_KEY, workspaceId);
    } catch {
        // Sin almacenamiento (modo privado estricto): «Volver» usa el respaldo.
    }
}

export function supportOrigin(): string | null {
    try {
        return sessionStorage.getItem(ORIGIN_KEY);
    } catch {
        return null;
    }
}

const agencyPanel = (ws: Pick<Workspace, 'abilities' | 'status'>): boolean => ws.abilities.includes('viewAgency') && ws.status !== 'closed';

/** Entró como soporte de la plataforma (0.44.0), no por la agencia. */
export function isPlatformSupport(ws: Pick<Workspace, 'support' | 'support_via'>): boolean {
    return ws.support === true && ws.support_via === 'platform';
}

/**
 * A dónde lleva «Volver»: al panel de agencia desde el que se entró; si no se sabe, al de un negocio propio de la persona
 * con el panel de agencia; si no, al del negocio en que está (el panel es de la cuenta). Como soporte de la plataforma
 * (0.44.0), a Plataforma: dentro de un negocio propio o, si no tiene, sola (0.84.0). null: no está como soporte.
 */
export function supportReturnPath(me: Pick<Me, 'workspaces'>, current: Workspace, origin: string | null): string | null {
    if (current.support !== true) {
        return null;
    }
    if (isPlatformSupport(current)) {
        const own = me.workspaces.find((w) => w.id !== current.id && w.support !== true && w.status !== 'closed');
        return own ? `/w/${own.id}/plataforma` : '/plataforma';
    }
    const target =
        me.workspaces.find((w) => w.id === origin && agencyPanel(w)) ??
        me.workspaces.find((w) => w.id !== current.id && w.support !== true && agencyPanel(w)) ??
        (agencyPanel(current) ? current : undefined);
    return target ? `/w/${target.id}/agencia` : '/';
}
