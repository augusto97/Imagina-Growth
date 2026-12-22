import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agendaKeys } from './api';
import type { Appointment } from './types';

/** Las citas que alguien movió o borró en su Google Calendar u Outlook y esperan una respuesta (0.80.0). */
export function useCalendarChanges(ws: string, enabled = true) {
    return useQuery({
        queryKey: [...agendaKeys.all(ws), 'calendar-changes'],
        queryFn: ({ signal }) => api.get<{ data: Appointment[] }>(`${wsPath(ws)}/bookings/calendar-changes`, signal),
        refetchInterval: 60_000,
        enabled,
    });
}

/** Dejar la cita como estaba: el evento vuelve a su hora en el calendario y al cliente no se le escribe. */
export function useKeepAppointment(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<Appointment>(`${wsPath(ws)}/bookings/appointments/${encodeURIComponent(id)}/calendar-keep`, {}),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agendaKeys.all(ws) }),
    });
}
