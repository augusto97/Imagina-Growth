import type { HiddenOrderSource } from './types';

/**
 * Dónde se abre en la app cada cosa que usa el agente (0.87.0): para ir de «esto dice» a «aquí se cambia». Los enlaces son para quien
 * administra el agente.
 */

/** Una fuente de la biblioteca: abre lo que leyó de ella. */
export const libraryLink = (workspace: string, id: string): string => `/w/${workspace}/bandeja/agente?seccion=conocimiento&fuente=${id}`;

export const actionsLink = (workspace: string): string => `/w/${workspace}/bandeja/agente?seccion=atiende&parte=acciones`;

export interface OriginLink {
    to: string;
    /** Clave del texto del botón. */
    label: string;
    external: boolean;
}

/** Dónde revisar un texto que intenta darle órdenes al agente; `null` si no hay un lugar claro. */
export function hiddenOrderLink(source: HiddenOrderSource, workspace: string): OriginLink | null {
    switch (source.type) {
        case 'page':
            return source.url ? { to: source.url, label: 'agent.proposals.hiddenOpen.page', external: true } : { to: libraryLink(workspace, source.ref), label: 'agent.proposals.hiddenOpen.file', external: false };
        case 'file':
            return { to: libraryLink(workspace, source.ref), label: 'agent.proposals.hiddenOpen.file', external: false };
        case 'review':
            return { to: `/w/${workspace}/resenas`, label: 'agent.proposals.hiddenOpen.review', external: false };
        case 'system':
            return { to: actionsLink(workspace), label: 'agent.proposals.hiddenOpen.system', external: false };
        default:
            return source.url ? { to: source.url, label: 'agent.proposals.hiddenOpen.product', external: true } : null;
    }
}
