import { readdirSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/flows.json';
import { EVENT_GROUPS, groupedEvents, HIDDEN_EVENTS } from './eventGroups';

/* Lo que puede pasar (0.84.0, revisión M15): todo evento del contrato tiene grupo y nombre propio, o no se ofrece. */

const contract = readdirSync('resources/schemas/events')
    .filter((f) => f.endsWith('.json') && !f.startsWith('_') && !/^(flow|catalog|site)\./.test(f))
    .map((f) => f.replace(/\.json$/, ''))
    .filter((e) => e.includes('.'));
const grouped: string[] = Object.values(EVENT_GROUPS).flat();
const names = texts.flows.events as Record<string, string>;
const nameOf = (e: string) => names[e.replace('.', '_')];

describe('lo que puede pasar', () => {
    it('cada evento del contrato está en un solo grupo o no se ofrece', () => {
        expect(contract.length).toBeGreaterThan(80);
        expect(contract.filter((e) => !grouped.includes(e) && !HIDDEN_EVENTS.includes(e))).toEqual([]);
        expect(new Set([...grouped, ...HIDDEN_EVENTS]).size).toBe(grouped.length + HIDDEN_EVENTS.length);
    });

    it('todos tienen nombre y ninguno se repite', () => {
        expect(grouped.filter((e) => !nameOf(e))).toEqual([]);
        const all = grouped.map(nameOf);
        expect(all.filter((n, i) => all.indexOf(n) !== i)).toEqual([]);
        expect(Object.keys(EVENT_GROUPS).filter((g) => !(g in texts.flows.eventGroups))).toEqual([]);
    });

    it('lo del negocio va primero y lo ya elegido sale aunque no se ofrezca', () => {
        const events = ['order.paid', 'appointment.booked', 'order.updated'];
        expect(groupedEvents(events, 'store').map((g) => g.group)).toEqual(['orders', 'appointments']);
        expect(groupedEvents(events, 'services').map((g) => g.group)).toEqual(['appointments', 'orders']);
        expect(groupedEvents(events, 'store').flatMap((g) => g.events)).not.toContain('order.updated');
        expect(groupedEvents(events, 'store', 'order.updated')[0]).toEqual({ group: null, events: ['order.updated'] });
    });
});
