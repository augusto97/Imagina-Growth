import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Entrar como soporte a un negocio de un cliente desde Plataforma → Clientes (0.44.0, modulos.md M22). El servidor
 * (App\Domain\Platform\Support\PlatformSupport) da el rol de administrador mientras la entrada esté abierta: con
 * actividad en la última hora y hasta 8 horas desde que se entró. Rutas en hub/routes/platform.php.
 */

const base = '/api/platform';

/** Lo mismo que PlatformSupport::REASON_MIN y REASON_MAX. */
export const SUPPORT_REASON_MIN = 5;
export const SUPPORT_REASON_MAX = 255;

export interface OpenSupportEntry {
    workspace_id: string;
    workspace_name: string;
    reason: string;
    started_at: string;
    expires_at: string;
}

export interface EnterSupportResult {
    workspace_id: string;
    support_session: string | null;
    expires_at: string | null;
}

/** El motivo antes de mandarlo: null si sirve; si no, la clave del texto que lo explica. */
export function reasonProblem(reason: string): 'reasonShort' | 'reasonLong' | null {
    const clean = reason.trim();
    if (clean.length < SUPPORT_REASON_MIN) {
        return 'reasonShort';
    }
    return clean.length > SUPPORT_REASON_MAX ? 'reasonLong' : null;
}

export function useOpenSupport(enabled = true) {
    return useQuery({
        queryKey: ['platform', 'support'],
        queryFn: () => api.get<{ data: OpenSupportEntry[] }>(`${base}/support`).then((r) => r.data),
        enabled,
        staleTime: 30_000,
    });
}

/**
 * Entra con un motivo. Antes de ir al negocio se vuelve a pedir `/api/me`: el negocio aparece en la lista de la persona
 * solo con la entrada abierta, y sin él la pantalla diría que no existe.
 */
export function useEnterSupport() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ workspace, reason }: { workspace: string; reason: string }) => {
            const res = await api.post<EnterSupportResult>(`${base}/workspaces/${encodeURIComponent(workspace)}/support`, { reason: reason.trim() });
            await qc.refetchQueries({ queryKey: keys.me });
            void qc.invalidateQueries({ queryKey: ['platform', 'support'] });
            return res;
        },
    });
}

/** «Salir del soporte»: cierra la entrada y quita el negocio de la lista de la persona. */
export function useLeaveSupport() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (workspace: string) => {
            const res = await api.delete<{ closed: boolean }>(`${base}/workspaces/${encodeURIComponent(workspace)}/support`);
            await qc.refetchQueries({ queryKey: keys.me });
            void qc.invalidateQueries({ queryKey: ['platform', 'support'] });
            return res;
        },
    });
}
