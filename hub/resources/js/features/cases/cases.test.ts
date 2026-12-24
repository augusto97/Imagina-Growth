import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { forgetTab } from '@/lib/tabMemory';
import { businessDay, caseDay, caseDraft, checkText, clearCaseDraft, customerName, deadline, draftFiles, extendDates, fits, isOpen, keepCaseDraft, momentText, newsFrom, parsePeriod, parseState, routeKey, statusKey, stepsLeft, toCustomer, weight } from './cases';
import { aDetail, aRow, anEvent } from './cases.fixtures';

const t = i18n.t.bind(i18n);
const ctx = { t, locale: 'es-CO', timeZone: 'America/Bogota', now: new Date('2026-12-24T20:00:00Z') };

describe('el filtro de la dirección', () => {
    it('sin nada, los abiertos; al buscar, todos', () => {
        expect(parseState(null, '')).toBe('open');
        expect(parseState(null, '1042')).toBe('all');
        expect(parseState('late', '1042')).toBe('late');
        expect(parseState('cualquiera', '')).toBe('open');
    });

    it('el periodo, si es uno de los que hay', () => {
        expect(parsePeriod(null)).toBe(30);
        expect(parsePeriod('0')).toBe(0);
        expect(parsePeriod('365')).toBe(365);
        expect(parsePeriod('7')).toBe(30);
    });
});

describe('el plazo en palabras', () => {
    it('dice cuánto falta en días hábiles y qué tan urgente es', () => {
        expect(deadline(aRow({ tone: 'ok', left: 14 }), ctx)).toEqual({ text: 'Quedan 14 días hábiles', tone: 'ok' });
        expect(deadline(aRow({ tone: 'soon', left: 1 }), ctx)).toEqual({ text: 'Queda 1 día hábil', tone: 'soon' });
        expect(deadline(aRow({ tone: 'today', left: 0 }), ctx)).toEqual({ text: 'Se vence hoy', tone: 'today' });
    });

    it('uno vencido dice hace cuánto; si pasó un fin de semana, el día', () => {
        expect(deadline(aRow({ tone: 'late', left: -1 }), ctx)).toEqual({ text: 'Se venció hace 1 día hábil', tone: 'late' });
        expect(deadline(aRow({ tone: 'late', left: -23 }), ctx)).toEqual({ text: 'Se venció hace 23 días hábiles', tone: 'late' });
        expect(deadline(aRow({ tone: 'late', left: 0, due_on: '2026-12-18' }), ctx)).toEqual({ text: 'Se venció el 18 de diciembre', tone: 'late' });
    });

    it('el que ya se cerró dice cómo terminó', () => {
        const done = { status: 'resolved' as const, tone: null, left: null, resolved_at: '2026-12-22T15:00:00Z' };
        expect(deadline(aRow({ ...done, on_time: true, took: 4 }), ctx)).toEqual({ text: 'A tiempo, en 4 días hábiles', tone: null });
        expect(deadline(aRow({ ...done, on_time: true, took: 0 }), ctx)).toEqual({ text: 'A tiempo, el mismo día', tone: null });
        expect(deadline(aRow({ ...done, on_time: false, took: 21 }), ctx)).toEqual({ text: 'Después de la fecha, en 21 días hábiles', tone: 'soon' });
        expect(deadline(aRow({ status: 'cancelled', tone: null, left: null }), ctx)).toEqual({ text: 'No cuenta en las cifras', tone: null });
    });

    it('el día se dice como en el mensaje del cliente; con el año solo si queda lejos', () => {
        expect(caseDay('2027-01-19', ctx)).toBe('19 de enero');
        expect(caseDay('2026-12-30', ctx)).toBe('30 de diciembre');
        expect(caseDay('2025-12-30', ctx)).toBe('30 de diciembre de 2025');
        expect(caseDay('2027-12-01', ctx)).toBe('1 de diciembre de 2027');
    });

    it('la hora es la del negocio', () => {
        expect(momentText('2026-12-24T20:15:00Z', ctx)).toBe('24 de diciembre, 3:15\u00a0p.\u00a0m.');
        expect(momentText('2026-12-23T04:30:00Z', ctx)).toBe('22 de diciembre, 11:30\u00a0p.\u00a0m.');
    });
});

describe('en qué va', () => {
    it('esperar dice a quién', () => {
        expect(statusKey(aRow({ status: 'received' }))).toBe('received');
        expect(statusKey(aRow({ status: 'waiting', waiting_on: 'customer' }))).toBe('waiting_customer');
        expect(statusKey(aRow({ status: 'waiting', waiting_on: 'other' }))).toBe('waiting_other');
        expect(isOpen('waiting')).toBe(true);
        expect(isOpen('resolved')).toBe(false);
    });

    it('cuántos pasos faltan', () => {
        const step = (done_at: string | null) => ({ key: 'a', label: 'Recibir', done_at, by: null });
        expect(stepsLeft([step(null), step('2026-12-24T10:00:00Z'), step(null)])).toBe(2);
        expect(stepsLeft([])).toBe(0);
    });
});

describe('por dónde le llega', () => {
    it('cada camino tiene sus palabras, y el que no hay dice qué hacer', () => {
        expect(routeKey({ via: 'chat', channel: 'whatsapp', account: 'Tienda', away: false, missing: [], to: null })).toBe('chat');
        expect(routeKey({ via: 'chat', channel: 'web', account: 'Web', away: true, missing: [], to: null })).toBe('away');
        expect(routeKey({ via: 'whatsapp', channel: 'whatsapp', account: 'Tienda', away: false, missing: [], to: null })).toBe('whatsapp');
        expect(routeKey({ via: 'template', channel: 'whatsapp', account: 'Tienda', away: false, missing: [], to: null })).toBe('template');
        expect(routeKey({ via: 'email', channel: 'email', account: null, away: false, missing: [], to: null })).toBe('email');
        expect(routeKey({ via: 'page', channel: null, account: null, away: false, missing: ['blocked', 'template'], to: null })).toBe('blocked');
        expect(routeKey({ via: 'page', channel: null, account: null, away: false, missing: ['template', 'address'], to: null })).toBe('template_missing');
        expect(routeKey({ via: 'page', channel: null, account: null, away: false, missing: ['known'], to: null })).toBe('known');
        expect(routeKey({ via: 'page', channel: null, account: null, away: false, missing: ['address'], to: null })).toBe('address');
        expect(routeKey({ via: 'page', channel: null, account: null, away: false, missing: ['email_account'], to: null })).toBe('email_account');
        expect(routeKey(null)).toBe('erased');
    });
});

describe('los borradores', () => {
    beforeEach(() => forgetTab());

    it('cada puerta guarda el suyo: lo del equipo nunca aparece en lo del cliente', () => {
        keepCaseDraft('case_1', 'note', 'Bodega dice que llegó roto');
        expect(caseDraft('case_1', 'note')).toBe('Bodega dice que llegó roto');
        expect(caseDraft('case_1', 'tell')).toBe('');
        expect(caseDraft('case_2', 'note')).toBe('');
        clearCaseDraft('case_1', 'note');
        expect(caseDraft('case_1', 'note')).toBe('');
    });

    it('lo vacío no se guarda y solo quedan los últimos', () => {
        keepCaseDraft('case_1', 'tell', 'Hola');
        keepCaseDraft('case_1', 'tell', '   ');
        expect(caseDraft('case_1', 'tell')).toBe('');
        for (let i = 0; i < 45; i += 1) keepCaseDraft(`case_${i}`, 'tell', `Texto ${i}`);
        expect(caseDraft('case_0', 'tell')).toBe('');
        expect(caseDraft('case_44', 'tell')).toBe('Texto 44');
    });

    it('los archivos elegidos también se quedan, sin salir de la memoria de la pestaña', () => {
        const photo = new File(['x'], 'correa.jpg', { type: 'image/jpeg' });
        keepCaseDraft('case_1', 'tell', '', [photo]);
        expect(draftFiles('case_1', 'tell')).toEqual([photo]);
        expect(draftFiles('case_1', 'note')).toEqual([]);
        expect(JSON.stringify(window.sessionStorage)).not.toContain('correa');
        clearCaseDraft('case_1', 'tell');
        expect(draftFiles('case_1', 'tell')).toEqual([]);
        // Si entra otra persona en la misma pestaña, no los ve.
        keepCaseDraft('case_1', 'tell', 'Mira', [photo]);
        forgetTab();
        expect(draftFiles('case_1', 'tell')).toEqual([]);
        expect(caseDraft('case_1', 'tell')).toBe('');
    });
});

describe('lo que cambió mientras se escribía', () => {
    it('solo lo que hizo otra persona o el cliente después de lo último que se vio', () => {
        const history = [
            anEvent({ id: 'cev_1', kind: 'opened' }),
            anEvent({ id: 'cev_2', kind: 'note', mine: true }),
            anEvent({ id: 'cev_3', kind: 'added', actor: 'customer', mine: false }),
            anEvent({ id: 'cev_4', kind: 'told', mine: false, by: 'Luis' }),
        ];
        expect(newsFrom(aDetail({ history }), 'cev_1').map((e) => e.id)).toEqual(['cev_3', 'cev_4']);
        expect(newsFrom(aDetail({ history }), 'cev_4')).toEqual([]);
        expect(newsFrom(aDetail({ history }), null)).toEqual([]);
    });
});

describe('los archivos', () => {
    const limits = { files: 5, fileMb: 10, totalMb: 24, types: ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'] };
    const file = (name: string, type: string, mb: number) => ({ name, type, size: mb * 1024 * 1024 });

    it('dice por qué no sirve uno, y los demás quedan', () => {
        const out = fits([file('a.jpg', 'image/jpeg', 2), file('b.mov', 'video/quicktime', 1), file('c.pdf', 'application/pdf', 11)], [], limits);
        expect(out.ok.map((f) => f.name)).toEqual(['a.jpg']);
        expect(out.skipped).toEqual({ type: ['b.mov'], size: ['c.pdf'], many: [], total: [] });
    });

    it('lo que pesa uno se lee sin sacar cuentas', () => {
        expect([0, 300, 820 * 1024, 3.4 * 1024 * 1024].map((bytes) => weight(bytes, 'es-CO'))).toEqual(['1 KB', '1 KB', '820 KB', '3,4 MB']);
    });

    it('cuenta los que ya estaban y lo que pesan juntos', () => {
        const have = [file('1.jpg', 'image/jpeg', 9), file('2.jpg', 'image/jpeg', 9)];
        const out = fits([file('3.jpg', 'image/jpeg', 9), file('4.jpg', 'image/jpeg', 1)], have, limits);
        expect(out.ok.map((f) => f.name)).toEqual(['4.jpg']);
        expect(out.skipped.total).toEqual(['3.jpg']);
        const full = fits([file('6.jpg', 'image/jpeg', 1)], Array.from({ length: 5 }, (_, i) => file(`${i}.jpg`, 'image/jpeg', 1)), limits);
        expect(full.ok).toEqual([]);
        expect(full.skipped.many).toEqual(['6.jpg']);
    });
});

describe('el nombre con el que se le escribe', () => {
    it('el primer nombre, si hay', () => {
        expect(customerName(aRow({ contact: { id: 'ct_1', name: 'Ana María Rojas', phone: null, can_open: true } }), t)).toBe('Ana');
        expect(customerName(aRow({ contact: { id: 'ct_1', name: '+57 300 123 4567', phone: null, can_open: true } }), t)).toBe('el cliente');
        expect(customerName(aRow({ contact: null }), t)).toBe('el cliente');
    });
});

describe('Las fechas que se proponen', () => {
    const at = (iso: string, timeZone = 'America/Bogota') => ({ now: new Date(iso), timeZone });

    it('hoy es el día del negocio, no el del navegador', () => {
        expect(businessDay(at('2026-12-25T03:30:00Z'))).toBe('2026-12-24');
        expect(businessDay(at('2026-12-25T03:30:00Z', 'Europe/Madrid'))).toBe('2026-12-25');
    });

    it('más tiempo: una semana después de la que tiene, sin caer en fin de semana', () => {
        // Jueves 14 de enero → jueves 21.
        expect(extendDates('2027-01-14', '2026-12-24')).toEqual({ min: '2027-01-15', value: '2027-01-21', max: '2027-06-23' });
        // Una fecha en sábado o domingo pasa al lunes.
        expect(extendDates('2027-01-16', '2026-12-24').value).toBe('2027-01-25');
    });

    it('si ya se venció, se cuenta desde hoy: nadie promete una fecha pasada', () => {
        // Se venció el 20 de noviembre y hoy es jueves 24 de diciembre.
        expect(extendDates('2026-11-20', '2026-12-24')).toEqual({ min: '2026-12-24', value: '2026-12-31', max: '2027-06-23' });
    });

    it('el día para volver a mirarlo: por venir, hoy o ya pasado', () => {
        const t = i18n.t.bind(i18n);
        const c = (now: string) => ({ t, locale: 'es-CO', timeZone: 'America/Bogota', now: new Date(now) });
        expect(checkText('2027-01-05', c('2026-12-24T15:00:00Z'))).toEqual({ text: 'Volver a mirarlo el 5 de enero', due: false });
        expect(checkText('2027-01-05', c('2027-01-05T15:00:00Z'))).toEqual({ text: 'Hoy toca volver a mirarlo', due: true });
        expect(checkText('2027-01-05', c('2027-01-07T15:00:00Z'))).toEqual({ text: 'Había que volver a mirarlo el 5 de enero', due: true });
    });
});

it('a quién le llega, bien dicho con nombre y sin él', () => {
    const t = i18n.t.bind(i18n);
    expect(toCustomer(aRow({ contact: { id: 'ct_1', name: 'Ana María Rojas', phone: null, can_open: true } }), t)).toBe('a Ana');
    expect(toCustomer(aRow({ contact: { id: 'ct_1', name: '+57 300 123 4567', phone: null, can_open: true } }), t)).toBe('al cliente');
});
