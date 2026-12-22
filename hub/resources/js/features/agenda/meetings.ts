import type { CalendarProvider, MeetingIssue, MeetingProvider, Service, Staff } from './types';

/*
 * Reuniones en línea de la agenda (0.60.0), sin React: qué calendarios se pueden conectar, qué reunión se ofrece en un
 * servicio en línea y quién de las personas del servicio no podría crearla. Es el espejo de `MeetingLinks::blocker`
 * del hub: Meet lo crea Google Calendar y Teams el calendario de Microsoft 365.
 */

export const CALENDAR_PROVIDERS: readonly CalendarProvider[] = ['google', 'microsoft'];

export const MEETING_PROVIDERS: readonly MeetingProvider[] = ['google_meet', 'teams'];

/** Qué calendario crea cada reunión. */
export const MEETING_CALENDAR: Record<MeetingProvider, CalendarProvider> = { google_meet: 'google', teams: 'microsoft' };

/** Los calendarios que se pueden conectar ahora (los que la plataforma tiene configurados), en orden fijo. */
export function calendarChoices(calendars: Partial<Record<CalendarProvider, boolean>> | undefined): CalendarProvider[] {
    return CALENDAR_PROVIDERS.filter((p) => calendars?.[p] === true);
}

/** Las reuniones que se ofrecen en el editor: las de los calendarios configurados y, siempre, la que ya tiene el servicio. */
export function meetingChoices(calendars: Partial<Record<CalendarProvider, boolean>> | undefined, current: MeetingProvider | null): MeetingProvider[] {
    return MEETING_PROVIDERS.filter((m) => m === current || calendars?.[MEETING_CALENDAR[m]] === true);
}

/** El calendario conectado de una persona (null si no conectó o su app ya no está configurada). */
export function staffCalendar(staff: Pick<Staff, 'calendar_connected' | 'calendar_provider'>, calendars?: Partial<Record<CalendarProvider, boolean>>): CalendarProvider | null {
    if (!staff.calendar_connected) return null;
    const provider = staff.calendar_provider ?? 'google';
    return calendars === undefined || calendars[provider] === true ? provider : null;
}

/** Por qué esa persona no crearía la reunión (o null si sí puede). */
export function staffBlocker(
    meeting: MeetingProvider,
    staff: Pick<Staff, 'calendar_connected' | 'calendar_provider' | 'calendar_status' | 'teams'>,
    calendars?: Partial<Record<CalendarProvider, boolean>>,
): Exclude<MeetingIssue, 'pending' | 'no_staff'> | null {
    const provider = staffCalendar(staff, calendars);
    if (provider === null) return 'no_calendar';
    if (provider !== MEETING_CALENDAR[meeting]) return 'other_calendar';
    if (staff.calendar_status === 'reconnect') return 'reconnect';
    if (meeting === 'teams' && staff.teams === false) return 'teams_unavailable';
    return null;
}

export interface MeetingWarning {
    issue: Exclude<MeetingIssue, 'pending'>;
    /** Las personas a las que les pasa (vacío con `no_staff`). */
    names: string[];
}

/**
 * Los avisos del editor del servicio: quién de las personas que atienden ese servicio (las elegidas o, si no eligió
 * ninguna, todas las activas) no crearía la reunión, agrupado por motivo. Sin personas en la agenda, `no_staff`.
 */
export function meetingWarnings(
    meeting: MeetingProvider | null,
    staffIds: string[],
    staff: Pick<Staff, 'id' | 'name' | 'active' | 'calendar_connected' | 'calendar_provider' | 'calendar_status' | 'teams'>[],
    calendars?: Partial<Record<CalendarProvider, boolean>>,
): MeetingWarning[] {
    if (meeting === null) return [];
    const active = staff.filter((s) => s.active);
    const people = staffIds.length > 0 ? active.filter((s) => staffIds.includes(s.id)) : active;
    if (people.length === 0) return [{ issue: 'no_staff', names: [] }];
    const out: MeetingWarning[] = [];
    for (const s of people) {
        const issue = staffBlocker(meeting, s, calendars);
        if (issue === null) continue;
        const found = out.find((w) => w.issue === issue);
        if (found) found.names.push(s.name);
        else out.push({ issue, names: [s.name] });
    }
    return out;
}

/** Lo que se guarda: la reunión solo vale en un servicio en línea. */
export function meetingFor(location: Service['location'], meeting: MeetingProvider | null): MeetingProvider | null {
    return location === 'online' ? meeting : null;
}

/** «Google Meet» o «Microsoft Teams» (nombres de producto, sin traducir). */
export function meetingLabel(meeting: MeetingProvider | null | undefined): string | null {
    if (meeting === 'google_meet') return 'Google Meet';
    if (meeting === 'teams') return 'Microsoft Teams';
    return null;
}

/** Solo se abre un enlace https (el hub ya lo exige; aquí no se confía). */
export function safeMeetingUrl(url: string | null | undefined): string | null {
    if (typeof url !== 'string') return null;
    try {
        return new URL(url).protocol === 'https:' ? url : null;
    } catch {
        return null;
    }
}

/** La vuelta del consentimiento de Google o Microsoft en la dirección (`?google=` o `?microsoft=`), la primera que venga. */
export function calendarReturn(params: URLSearchParams): { provider: CalendarProvider; status: 'ok' | 'cancelled' | 'error' } | null {
    for (const provider of CALENDAR_PROVIDERS) {
        const raw = params.get(provider);
        if (raw === null) continue;
        return { provider, status: raw === 'ok' ? 'ok' : raw === 'cancelado' ? 'cancelled' : 'error' };
    }
    return null;
}

/**
 * Por qué no se conectó el calendario, para el aviso que se queda en la agenda (0.81.0). Sin ningún permiso marcado Google
 * vuelve sin código: en la agenda siempre son los dos del calendario.
 */
export function calendarFailure(params: URLSearchParams): { provider: CalendarProvider; motivo: string | null; detalle: string | null } | null {
    const back = calendarReturn(params);
    if (back?.status !== 'error') return null;
    const motivo = params.get('motivo');
    return { provider: back.provider, motivo, detalle: params.get('detalle') ?? (back.provider === 'google' && motivo === 'scopes' ? 'calendar_scopes' : null) };
}

/**
 * ¿Mostrar el enlace para que el administrador de la empresa apruebe la app de Microsoft? (0.69.7). `required` si
 * Microsoft dijo que hace falta; `maybe` si la persona canceló (pudo ser la pantalla «Se necesita la aprobación del
 * administrador»). Solo con Microsoft; la pantalla lo muestra si tiene el enlace (`microsoft_admin_consent_url`).
 */
export function adminConsentNotice(
    back: { provider: CalendarProvider; status: 'ok' | 'cancelled' | 'error' } | null,
    detalle: string | null,
): 'required' | 'maybe' | null {
    if (back === null || back.provider !== 'microsoft') return null;
    if (back.status === 'error' && detalle === 'admin_consent_required') return 'required';
    return back.status === 'cancelled' ? 'maybe' : null;
}
