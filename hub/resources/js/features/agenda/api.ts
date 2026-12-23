import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { CalendarFilters } from './model';
import type { Appointment, AppointmentAction, AppointmentDays, AppointmentDetail, AppointmentsPage, BookingHold, BookingMetrics, BookingOverview, BookingSettings, BookResult, CalendarProvider, HandOverResult, PageImages, PaymentCounts, Service, ServiceInput, Slot, Staff } from './types';

export const agendaKeys = {
    all: (ws: string) => ['ws', ws, 'bookings'] as const,
    overview: (ws: string) => ['ws', ws, 'bookings', 'overview'] as const,
    hours: (ws: string) => ['ws', ws, 'bookings', 'hours'] as const,
    appointments: (ws: string, query: string) => ['ws', ws, 'bookings', 'appointments', query] as const,
    days: (ws: string, query: string) => ['ws', ws, 'bookings', 'appointment-days', query] as const,
    payment: (ws: string, filter: string) => ['ws', ws, 'bookings', 'payment', filter] as const,
    metrics: (ws: string, days: number) => ['ws', ws, 'bookings', 'metrics', days] as const,
    slots: (ws: string, service: string, date: string, staff: string, moving: string) => ['ws', ws, 'bookings', 'slots', service, date, staff, moving] as const,
    detail: (ws: string, id: string) => ['ws', ws, 'bookings', 'appointment', id] as const,
};

export interface BookPayload {
    contact_id: string;
    service_id: string;
    start: string;
    staff_id?: string | null;
    notes?: string;
    other_time?: boolean;
    /** «Agendar de todas formas» y «Agendar sin cobrar» (0.79.0): de quien configura la agenda. */
    skip_rule?: boolean;
    waive?: boolean;
    waive_reason?: string;
    /** «Cobrarla aparte» (0.83.0): no usa la sesión de su paquete. */
    use_package?: boolean;
}

const base = (ws: string) => `${wsPath(ws)}/bookings`;

export function useBookings(ws: string) {
    return useQuery({
        queryKey: agendaKeys.overview(ws),
        queryFn: ({ signal }) => api.get<BookingOverview>(base(ws), signal),
    });
}

/** Lo que se eligió ver en el calendario; sin `statuses`, todos los estados. */
export type AgendaPick = Pick<CalendarFilters, 'staff' | 'services'> & Partial<Pick<CalendarFilters, 'statuses'>>;

/** «Sin persona» y «ningún estado» van como `none`: vacío es todo. */
function agendaQuery(range: { from: string; to: string }, pick: AgendaPick): URLSearchParams {
    const qs = new URLSearchParams({ from: range.from, to: range.to });
    if (pick.staff.length > 0) qs.set('staff', pick.staff.map((id) => id || 'none').join(','));
    if (pick.services.length > 0) qs.set('services', pick.services.join(','));
    if (pick.statuses) qs.set('statuses', pick.statuses.join(',') || 'none');
    return qs;
}

/** Las citas de un rango: el día y la semana, o las que siguen (`limit`). */
export function useAppointments(ws: string, range: { from: string; to: string }, { pick, limit, enabled = true }: { pick: AgendaPick; limit?: number; enabled?: boolean }) {
    const query = agendaQuery(range, pick);
    if (limit !== undefined) query.set('limit', String(limit));
    const qs = query.toString();
    return useQuery({
        queryKey: agendaKeys.appointments(ws, qs),
        queryFn: ({ signal }) => api.get<AppointmentsPage>(`${base(ws)}/appointments?${qs}`, signal),
        placeholderData: keepPreviousData,
        refetchInterval: 60_000,
        enabled,
    });
}

/** Cuántas hay cada día (0.84.0): los puntos del calendario chico y, con `top`, la vista del mes con las primeras de cada día. */
export function useAppointmentDays(ws: string, range: { from: string; to: string }, { pick, top = 0 }: { pick: AgendaPick; top?: number }) {
    const query = agendaQuery(range, pick);
    if (top > 0) query.set('top', String(top));
    const qs = query.toString();
    return useQuery({
        queryKey: agendaKeys.days(ws, qs),
        queryFn: ({ signal }) => api.get<AppointmentDays>(`${base(ws)}/appointment-days?${qs}`, signal),
        placeholderData: keepPreviousData,
        refetchInterval: top > 0 ? 60_000 : 300_000,
    });
}

/** Las horas y las citas con un pago por resolver (0.79.0), sin importar la fecha que se esté mirando. */
export function usePaymentList(ws: string, filter: keyof PaymentCounts | null) {
    return useQuery({
        queryKey: agendaKeys.payment(ws, filter ?? ''),
        queryFn: ({ signal }) => api.get<AppointmentsPage>(`${base(ws)}/appointments?payment=${filter ?? ''}`, signal),
        enabled: filter !== null,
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
            mutationFn: ({ id, data }: { id: string | null; data: ServiceInput }) =>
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
            mutationFn: (data: BookPayload) => api.post<BookResult>(`${base(ws)}/appointments`, data),
            onSuccess: done,
        }),
        change: useMutation({
            mutationFn: ({ id, action, data }: { id: string; action: AppointmentAction; data?: { start: string; other_time?: boolean } | { staff_id: string } | { refund: boolean } }) =>
                api.post<Appointment>(`${base(ws)}/appointments/${enc(id)}/${action}`, data ?? {}),
            onSuccess: done,
        }),
        /** Las horas apartadas (0.79.0). Al fallar también se refresca: casi siempre es que ya se pagó o se venció. */
        resendHold: useMutation({
            mutationFn: (id: string) => api.post<{ hold: BookingHold; sent_via: 'chat' | 'email' }>(`${base(ws)}/holds/${enc(id)}/resend`, {}),
            onSettled: done,
        }),
        releaseHold: useMutation({
            mutationFn: (id: string) => api.post<{ hold: BookingHold }>(`${base(ws)}/holds/${enc(id)}/release`, {}),
            onSettled: done,
        }),
        placeHold: useMutation({
            mutationFn: ({ id, ...data }: { id: string; start: string; staff_id?: string | null; other_time?: boolean }) => api.post<Appointment>(`${base(ws)}/holds/${enc(id)}/place`, data),
            onSettled: done,
        }),
        /** «Ya la devolví» de un pago que se quedó sin hora: se devuelve completo. El de una cita es `useAppointmentRefund`. */
        refundedHold: useMutation({
            mutationFn: (id: string) => api.post<{ hold: BookingHold }>(`${base(ws)}/holds/${enc(id)}/refunded`, {}),
            onSettled: done,
        }),
    };
}
