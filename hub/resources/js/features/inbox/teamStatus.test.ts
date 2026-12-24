import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { type ClockContext, clockText, type PersonStatus, proposedMinutes, STATUS_CHOICES, statusText, timeText } from './teamStatus';

/* 0.88.0: en qué anda cada persona, dicho igual en todas las pantallas y en la hora del negocio. */

const at = (iso: string, timeZone = 'America/Bogota', locale = 'es-CO'): ClockContext => ({ t: i18n.t, locale, timeZone, now: new Date(iso) });
const out = (status: PersonStatus['status'], back_at: string | null = null): PersonStatus => ({ status, back_at, online: false });
const said = (text: string) => text.replace(/\s/g, ' ');

beforeEach(() => i18n.changeLanguage('es-CO'));

describe('a qué hora vuelve', () => {
    it('se dice con la hora del negocio, y la una va en singular', () => {
        expect(said(timeText('2026-12-24T19:00:00Z', at('2026-12-24T18:00:00Z')))).toBe('2:00 p. m.');
        expect(said(clockText('2026-12-24T19:00:00Z', at('2026-12-24T18:00:00Z')))).toBe('a las 2:00 p. m.');
        expect(said(clockText('2026-12-24T18:15:00Z', at('2026-12-24T18:00:00Z')))).toBe('a la 1:15 p. m.');
        expect(said(clockText('2026-12-24T17:00:00Z', at('2026-12-24T16:30:00Z')))).toBe('a las 12:00 p. m.');
        // El mismo instante en la Ciudad de México y en Caracas.
        expect(said(clockText('2026-12-24T19:00:00Z', at('2026-12-24T18:00:00Z', 'America/Mexico_City')))).toBe('a la 1:00 p. m.');
        expect(said(clockText('2026-12-24T19:00:00Z', at('2026-12-24T18:00:00Z', 'America/Caracas')))).toBe('a las 3:00 p. m.');
    });

    it('cerca de la medianoche dice el día, con el calendario del negocio y no el del aparato', () => {
        // 11:50 p. m. del 24 en Bogotá; en el reloj del servidor ya es el 25.
        const night = at('2026-12-25T04:50:00Z');
        expect(said(clockText('2026-12-25T04:58:00Z', night))).toBe('a las 11:58 p. m.');
        expect(said(clockText('2026-12-25T05:10:00Z', night))).toBe('mañana a las 12:10 a. m.');
        // Y a las 12:20 a. m. la que se puso para las 11:55 era de ayer.
        expect(said(clockText('2026-12-25T04:55:00Z', at('2026-12-25T05:20:00Z')))).toBe('ayer a las 11:55 p. m.');
        expect(said(clockText('2026-12-21T19:00:00Z', at('2026-12-24T18:00:00Z')))).toBe('el lunes, 21 de diciembre a las 2:00 p. m.');
    });

    it('una fecha que no se entiende no dice nada', () => {
        expect(clockText('nada', at('2026-12-24T18:00:00Z'))).toBe('');
    });
});

describe('en qué anda', () => {
    const now = at('2026-12-24T18:00:00Z');

    it('dice por qué no está y hasta cuándo; pasada la hora, a qué hora dijo que volvía', () => {
        expect(said(statusText(out('lunch', '2026-12-24T19:00:00Z'), now))).toBe('Almuerzo, vuelve a las 2:00 p. m.');
        expect(said(statusText(out('meeting', '2026-12-24T17:30:00Z'), now))).toBe('En reunión, dijo que volvía a las 12:30 p. m.');
        expect(statusText(out('pause'), now)).toBe('En pausa');
        expect(statusText(out('off'), now)).toBe('No disponible');
        expect(statusText(out('absent', '2026-12-24T19:00:00Z'), now)).toBe('Ausente');
    });

    it('«Disponible» con la app cerrada no recibe chats, y se dice; quien ya no atiende también', () => {
        expect(statusText({ status: 'available', back_at: null, online: true }, now)).toBe('Disponible');
        expect(statusText(out('available'), now)).toBe('Con la app cerrada');
        expect(statusText(out(null), now)).toBe('Ya no atiende');
    });

    it('en México el almuerzo es la comida', async () => {
        await i18n.changeLanguage('es-MX');
        expect(said(statusText(out('lunch', '2026-12-24T20:00:00Z'), at('2026-12-24T18:00:00Z', 'America/Mexico_City', 'es-MX')))).toBe('Comida, vuelve a las 2:00 p. m.');
    });
});

it('los que piden hora proponen una, y son los mismos del hub', () => {
    expect(STATUS_CHOICES.map((s) => [s, proposedMinutes(s)])).toEqual([['available', null], ['pause', 15], ['lunch', 60], ['meeting', 30], ['off', null]]);
    expect(proposedMinutes('absent')).toBeNull();
    expect(proposedMinutes(null)).toBeNull();
});
