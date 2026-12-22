import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { Appointment, AppointmentAction, AppointmentDetail, BookingMetrics, BookingOverview, BookingSettings, CalendarProvider, HandOverResult, PageImages, Service, Slot, Staff } from './types';

export const agendaKeys = {
    all: (ws: string) => ['ws', ws, 'bookings'] as const,
    overview: (ws: string) => ['ws', ws, 'bookings', 'overview'] as const,
    appointments: (ws: string, from: string, to: string, staff: string) => ['ws', ws, 'bookings', 'appointments', from, to, staff] as const,
    metrics: (ws: string, days: number) => ['ws', ws, 'bookings', 'metrics', days] as const,
    slots: (ws: string, service: string, date: string, staff: string, moving: string) => ['ws', ws, 'bookings', 'slots', service, date, staff, moving] as const,
    detail: (ws: string, id: string) => ['ws', ws, 'bookings', 'appointment', id] as const,
};

const base = (ws: string) => `${wsPath(ws)}/bookings`;

export function useBookings(ws: string) {
    return useQuery({
        queryKey: agendaKeys.overview(ws),
        queryFn: ({ signal }) => api.get<BookingOverview>(base(ws), signal),
    });
}

export function useAppointments(ws: string, from: string, to: string, staff: string) {
    const qs = new URLSearchParams({ from, to });
    if (staff !== '') qs.set('staff', staff);
    return useQuery({
        queryKey: agendaKeys.appointments(ws, from, to, staff),
        queryFn: ({ signal }) => api.get<{ data: Appointment[] }>(`${base(ws)}/appointments?${qs.toString()}`, signal),
        placeholderData: keepPreviousData,
        refetchInterval: 60_000,
    });
}

export function useBookingMetrics(ws: string, days = 30) {
    return useQuery({
        queryKey: agendaKeys.metrics(ws, days),
        queryFn: ({ signal }) => api.get<BookingMetrics>(`${base(ws)}/metrics?days=${days}`, signal),
    });
}

/** Los horarios libres; con `moving`, los de esa cita que cambia de hora (con quien la atiende y sin contar la suya). */
export function useSlots(ws: string, service: string, date: string, staff: string, enabled: boolean, moving = '') {
    const qs = new URLSearchParams({ service, date, days: '7' });
    if (staff !== '') qs.set('staff', staff);
    if (moving !== '') qs.set('moving', moving);
    return useQuery({
        queryKey: agendaKeys.slots(ws, service, date, staff, moving),
        queryFn: ({ signal }) => api.get<{ data: Slot[] }>(`${base(ws)}/slots?${qs.toString()}`, signal),
        enabled: enabled && service !== '',
    });
}

/** El detalle de una cita para el panel lateral (nota, respuestas, lugar y enlace de la persona). */
export function useAppointmentDetail(ws: string, id: string | null) {
    return useQuery({
        queryKey: agendaKeys.detail(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<AppointmentDetail>(`${base(ws)}/appointments/${encodeURIComponent(id ?? '')}`, signal),
        enabled: id !== null,
    });
}

type SettingsResponse = { settings: BookingSettings; images: PageImages };

/** Todo cambio de la agenda refresca el módulo entero (overview, citas, horarios y métricas). */
export function useAgendaMutations(ws: string) {
    const qc = useQueryClient();
    const done = () => void qc.invalidateQueries({ queryKey: agendaKeys.all(ws) });
    const enc = encodeURIComponent;
    return {
        saveSettings: useMutation({
            mutationFn: (data: Partial<BookingSettings>) => api.put<SettingsResponse>(`${base(ws)}/settings`, data),
            onSuccess: done,
        }),
        /** La vista previa en vivo con los ajustes sin guardar: devuelve la página con `?vista=…` (no agenda). */
        preview: useMutation({
            mutationFn: (data: Partial<BookingSettings>) => api.post<{ token: string; url: string }>(`${base(ws)}/page-preview`, data),
        }),
        uploadImage: useMutation({
            mutationFn: ({ kind, file }: { kind: keyof PageImages; file: File }) => {
                const body = new FormData();
                body.append('kind', kind);
                body.append('file', file);
                return api.post<SettingsResponse>(`${base(ws)}/page/images`, body);
            },
            onSuccess: done,
        }),
        deleteImage: useMutation({
            mutationFn: (kind: keyof PageImages) => api.delete<SettingsResponse>(`${base(ws)}/page/images/${kind}`),
            onSuccess: done,
        }),
        saveService: useMutation({
            mutationFn: ({ id, data }: { id: string | null; data: Partial<Service> }) =>
                id === null ? api.post<Service>(`${base(ws)}/services`, data) : api.patch<Service>(`${base(ws)}/services/${enc(id)}`, data),
            onSuccess: done,
        }),
        deleteService: useMutation({
            mutationFn: (id: string) => api.delete<null>(`${base(ws)}/services/${enc(id)}`),
            onSuccess: done,
        }),
        saveStaff: useMutation({
            mutationFn: ({ id, data }: { id: string | null; data: Partial<Staff> }) =>
                id === null ? api.post<Staff>(`${base(ws)}/staff`, data) : api.patch<Staff>(`${base(ws)}/staff/${enc(id)}`, data),
            onSuccess: done,
        }),
        deleteStaff: useMutation({
            mutationFn: ({ id, moveTo }: { id: string; moveTo: string | null }) =>
                api.delete<HandOverResult | null>(`${base(ws)}/staff/${enc(id)}${moveTo !== null ? `?move_to=${enc(moveTo)}` : ''}`),
            onSuccess: done,
        }),
        /** Conectar el calendario de Google o de Microsoft (0.60.0): devuelve la dirección para entrar con la cuenta. */
        connectCalendar: useMutation({
            mutationFn: ({ id, provider }: { id: string; provider: CalendarProvider }) =>
                api.post<{ url: string }>(`${base(ws)}/staff/${enc(id)}/calendar/${provider}`, {}),
        }),
        disconnectCalendar: useMutation({
            mutationFn: (id: string) => api.delete<Staff>(`${base(ws)}/staff/${enc(id)}/calendar`),
            onSuccess: done,
        }),
        saveAvailability: useMutation({
            mutationFn: (data: { staff_id: string | null; rows: { weekday: number; start: string; end: string }[]; exceptions: unknown[] }) =>
                api.put<BookingOverview>(`${base(ws)}/availability`, data),
            onSuccess: (data) => {
                qc.setQueryData(agendaKeys.overview(ws), data);
                done();
            },
        }),
        book: useMutation({
            mutationFn: (data: { contact_id: string; service_id: string; start: string; staff_id?: string | null; notes?: string; other_time?: boolean }) =>
                api.post<Appointment>(`${base(ws)}/appointments`, data),
            onSuccess: done,
        }),
        change: useMutation({
            mutationFn: ({ id, action, data }: { id: string; action: AppointmentAction; data?: { start: string; other_time?: boolean } | { staff_id: string } }) =>
                api.post<Appointment>(`${base(ws)}/appointments/${enc(id)}/${action}`, data ?? {}),
            onSuccess: done,
        }),
    };
}
