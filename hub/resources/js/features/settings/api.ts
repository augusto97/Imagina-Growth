import { useMutation, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import type { Workspace } from '@/api/types';
import { api } from '@/lib/api';
import type { BusinessHours } from './hours';

/**
 * Guarda el único horario de atención, un horario por día y «cerrado en festivos» (`PATCH /api/w/{ws}` con
 * `business_hours`, en `workspace.settings`). Refresca `/api/me` (de ahí lo lee la pantalla) y los ajustes del agente con
 * IA, que lo muestran y lo usan fuera de horario.
 */
export function useSaveBusinessHours(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (hours: BusinessHours) => api.patch<Workspace>(wsPath(ws), { business_hours: hours }),
        // Espera a que llegue lo guardado (0.84.0): si no, el editor mostraba por un momento el horario de antes.
        onSuccess: async () => {
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'agent', 'settings'] });
            // La agenda sigue este horario (0.84.0).
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'bookings'] });
            await qc.invalidateQueries({ queryKey: keys.me });
        },
    });
}
