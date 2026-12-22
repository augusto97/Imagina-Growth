import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agendaKeys } from './api';
import type { AccessLink, ActiveAccessLink, ServiceForContact } from './types';

/*
 * Reglas de los servicios (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.2 y §5.3): qué puede agendar una persona y sus
 * enlaces personales.
 */

const base = (ws: string) => `${wsPath(ws)}/bookings`;
// Debajo de `agendaKeys.all`: guardar un servicio también refresca la prueba.
const forKey = (ws: string, contact: string) => [...agendaKeys.all(ws), 'for', contact] as const;

export function useServicesFor(ws: string, contact: string | null) {
    return useQuery({
        queryKey: forKey(ws, contact ?? ''),
        queryFn: ({ signal }) => api.get<{ data: ServiceForContact[]; links: ActiveAccessLink[] }>(`${base(ws)}/services/for/${encodeURIComponent(contact ?? '')}`, signal),
        enabled: contact !== null,
    });
}

export function useAccessLinks(ws: string, contact: string) {
    const qc = useQueryClient();
    const refresh = () => void qc.invalidateQueries({ queryKey: forKey(ws, contact) });
    return {
        /** La dirección solo viene en esta respuesta. */
        create: useMutation({
            mutationFn: (via: 'email' | null) => api.post<AccessLink>(`${base(ws)}/access-links`, { contact, via }),
            onSuccess: refresh,
        }),
        revoke: useMutation({
            mutationFn: (id: string) => api.delete<null>(`${base(ws)}/access-links/${encodeURIComponent(id)}`),
            onSuccess: refresh,
        }),
    };
}
