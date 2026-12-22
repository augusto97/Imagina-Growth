import { describe, expect, it } from 'vitest';
import { adminConsentNotice, calendarChoices, calendarFailure, calendarReturn, meetingChoices, meetingFor, meetingWarnings, safeMeetingUrl, staffBlocker } from './meetings';
import type { Staff } from './types';

const person = (over: Partial<Staff> = {}): Staff => ({
    id: 'sf_1',
    name: 'Laura',
    email: null,
    timezone: 'America/Bogota',
    color: null,
    user_id: null,
    active: true,
    calendar_connected: false,
    calendar_provider: null,
    calendar_email: null,
    teams: null,
    ...over,
});
const both = { google: true, microsoft: true };

describe('reuniones de la agenda (espejo de MeetingLinks::blocker)', () => {
    it('ofrece solo los calendarios y reuniones configurados, y siempre la que ya tiene el servicio', () => {
        expect(calendarChoices(both)).toEqual(['google', 'microsoft']);
        expect(calendarChoices({ google: false, microsoft: true })).toEqual(['microsoft']);
        expect(calendarChoices(undefined)).toEqual([]);
        expect(meetingChoices({ google: true, microsoft: false }, null)).toEqual(['google_meet']);
        expect(meetingChoices({ google: false, microsoft: false }, 'teams')).toEqual(['teams']);
    });

    it('dice por qué una persona no crea la reunión', () => {
        expect(staffBlocker('google_meet', person(), both)).toBe('no_calendar');
        expect(staffBlocker('google_meet', person({ calendar_connected: true, calendar_provider: 'microsoft' }), both)).toBe('other_calendar');
        expect(staffBlocker('teams', person({ calendar_connected: true, calendar_provider: 'microsoft', teams: false }), both)).toBe('teams_unavailable');
        expect(staffBlocker('teams', person({ calendar_connected: true, calendar_provider: 'microsoft', teams: null }), both)).toBeNull();
        // Google o Microsoft dejaron de aceptar el acceso (0.77.0); si además es el otro calendario, eso va primero.
        expect(staffBlocker('google_meet', person({ calendar_connected: true, calendar_provider: 'google', calendar_status: 'reconnect' }), both)).toBe('reconnect');
        expect(staffBlocker('teams', person({ calendar_connected: true, calendar_provider: 'google', calendar_status: 'reconnect' }), both)).toBe('other_calendar');
        // Una conexión de antes no tiene proveedor: es Google.
        expect(staffBlocker('google_meet', person({ calendar_connected: true, calendar_provider: null }), both)).toBeNull();
        // Si la plataforma ya no tiene la app configurada, es como no tenerlo.
        expect(staffBlocker('google_meet', person({ calendar_connected: true, calendar_provider: 'google' }), { google: false, microsoft: true })).toBe('no_calendar');
    });

    it('agrupa los avisos por motivo entre las personas del servicio (o todas las activas)', () => {
        const staff = [
            person({ id: 'a', name: 'Ana' }),
            person({ id: 'b', name: 'Beto', calendar_connected: true, calendar_provider: 'google' }),
            person({ id: 'c', name: 'Caro' }),
            person({ id: 'd', name: 'Dani', active: false }),
        ];
        expect(meetingWarnings('google_meet', [], staff, both)).toEqual([{ issue: 'no_calendar', names: ['Ana', 'Caro'] }]);
        expect(meetingWarnings('google_meet', ['b'], staff, both)).toEqual([]);
        expect(meetingWarnings('teams', ['b'], staff, both)).toEqual([{ issue: 'other_calendar', names: ['Beto'] }]);
        expect(meetingWarnings('teams', ['d'], staff, both)).toEqual([{ issue: 'no_staff', names: [] }]);
        expect(meetingWarnings(null, [], staff, both)).toEqual([]);
    });

    it('la reunión solo se guarda en un servicio en línea y solo se abre un enlace https', () => {
        expect(meetingFor('online', 'teams')).toBe('teams');
        expect(meetingFor('onsite', 'teams')).toBeNull();
        expect(safeMeetingUrl('https://meet.google.com/abc-defg-hij')).toBe('https://meet.google.com/abc-defg-hij');
        expect(safeMeetingUrl('javascript:alert(1)')).toBeNull();
        expect(safeMeetingUrl('http://meet.google.com/x')).toBeNull();
        expect(safeMeetingUrl(null)).toBeNull();
    });

    it('guarda por qué no se conectó el calendario, y sin código de Google nombra las casillas (0.81.0)', () => {
        expect(calendarFailure(new URLSearchParams('microsoft=error&motivo=provider&detalle=admin_consent_required'))).toEqual({ provider: 'microsoft', motivo: 'provider', detalle: 'admin_consent_required' });
        expect(calendarFailure(new URLSearchParams('google=error&motivo=scopes'))).toEqual({ provider: 'google', motivo: 'scopes', detalle: 'calendar_scopes' });
        expect(calendarFailure(new URLSearchParams('google=cancelado'))).toBeNull();
        expect(calendarFailure(new URLSearchParams())).toBeNull();
    });

    it('lee la vuelta del consentimiento de Google o Microsoft', () => {
        expect(calendarReturn(new URLSearchParams('microsoft=ok'))).toEqual({ provider: 'microsoft', status: 'ok' });
        expect(calendarReturn(new URLSearchParams('google=cancelado'))).toEqual({ provider: 'google', status: 'cancelled' });
        expect(calendarReturn(new URLSearchParams('microsoft=error&motivo=x'))).toEqual({ provider: 'microsoft', status: 'error' });
        expect(calendarReturn(new URLSearchParams('pestana=personas'))).toBeNull();
    });

    it('ofrece el enlace para el administrador solo con Microsoft (0.69.7)', () => {
        const back = (q: string) => calendarReturn(new URLSearchParams(q));
        expect(adminConsentNotice(back('microsoft=error&motivo=provider&detalle=admin_consent_required'), 'admin_consent_required')).toBe('required');
        expect(adminConsentNotice(back('microsoft=cancelado'), null)).toBe('maybe');
        expect(adminConsentNotice(back('microsoft=error&motivo=asset&detalle=no_mailbox'), 'no_mailbox')).toBeNull();
        expect(adminConsentNotice(back('microsoft=ok'), null)).toBeNull();
        expect(adminConsentNotice(back('google=cancelado'), null)).toBeNull();
        expect(adminConsentNotice(null, null)).toBeNull();
    });
});
