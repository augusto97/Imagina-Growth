import { useMutation, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import type { Me, Workspace } from '@/api/types';
import { api } from '@/lib/api';

/*
 * «Cerrar este negocio» (0.34.0, revisión de módulos A14, modulos.md M01; cumplimiento.md §10): el dueño lo cierra
 * escribiendo el nombre; durante 30 días solo él lo ve, descarga sus datos o lo vuelve a abrir, y a los 60 se borra todo.
 */

const normalize = (value: string): string => value.trim().toLocaleLowerCase('es');

/** El nombre escrito es el del negocio: sin espacios a los lados ni mayúsculas (la misma regla de `CloseWorkspace`). */
export function nameMatches(typed: string, name: string): boolean {
    return normalize(typed) !== '' && normalize(typed) === normalize(name);
}

export function isClosed(workspace: Pick<Workspace, 'status'>): boolean {
    return workspace.status === 'closed';
}

/** A dónde va «/»: al último negocio abierto o al primero abierto; uno cerrado solo si no hay otro. */
export function landingWorkspace(me: Pick<Me, 'workspaces'>, last: string | null): Workspace | null {
    const open = me.workspaces.filter((w) => !isClosed(w));
    return open.find((w) => w.id === last) ?? open[0] ?? me.workspaces.find((w) => w.id === last) ?? me.workspaces[0] ?? null;
}

/**
 * El negocio propio de la persona (0.84.0), no uno al que entró a ayudar: el último que usó o el primero abierto. Sin uno, quien
 * administra la plataforma entra a su panel (`/plataforma`) y no a crear un negocio.
 */
export function ownWorkspace(me: Pick<Me, 'workspaces'>, last: string | null): Workspace | null {
    const own = me.workspaces.filter((w) => w.support !== true && !isClosed(w));
    return own.find((w) => w.id === last) ?? own[0] ?? null;
}

/** Las descargas que siguen abiertas con el negocio cerrado (`WorkspaceClosure::ALLOWED`). */
export function closedDownloads(ws: string): { contacts: string; activity: string } {
    return { contacts: `${wsPath(ws)}/contacts/export?all=1`, activity: `${wsPath(ws)}/audit-logs/export` };
}

export function useCloseWorkspace(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (confirmName: string) => api.post<Workspace>(`${wsPath(ws)}/close`, { confirm_name: confirmName }),
        onSuccess: async () => {
            // Primero el negocio cerrado (la pantalla cambia), después se olvida lo que ya no se puede pedir.
            await qc.invalidateQueries({ queryKey: keys.me });
            qc.removeQueries({ queryKey: keys.workspace(ws) });
        },
    });
}

export function useReopenWorkspace(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<Workspace>(`${wsPath(ws)}/reopen`),
        onSuccess: async () => {
            qc.removeQueries({ queryKey: keys.workspace(ws) });
            await qc.invalidateQueries({ queryKey: keys.me });
        },
    });
}
