import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import type { CaseClock } from './cases';
import { aDetail, anEvent } from './cases.fixtures';
import { arrived, eventText, eventWho, sentText } from './history';
import type { CaseEvent } from './types';

/* Lo que dice la historia de un caso (0.91.0): las mismas palabras que el PDF (`CaseRecord::step`), y nunca un nombre donde no se sabe quién fue. */

const clock: CaseClock = { t: i18n.t.bind(i18n), locale: 'es-CO', timeZone: 'America/Bogota', now: new Date('2026-12-24T15:00:00Z') };
const c = aDetail();
const says = (over: { kind: CaseEvent['kind'] } & Record<string, unknown>, via: 'chat' | 'form' | 'agent' | 'team' | 'api' = 'chat') => eventText(anEvent(over), via, clock);

describe('Qué pasó en cada paso', () => {
    it('cómo se abrió', () => {
        expect(says({ kind: 'opened' })).toBe('Se abrió el caso');
        expect(says({ kind: 'opened' }, 'form')).toBe('El cliente lo escribió en tu página');
        expect(says({ kind: 'opened' }, 'agent')).toBe('El agente con IA lo abrió en el chat');
        expect(says({ kind: 'opened' }, 'api')).toBe('Llegó desde otro sistema');
    });

    it('quién quedó a cargo', () => {
        const none = { owner: null, team: null };
        expect(says({ kind: 'assigned', from: none, to: { owner: 'Luisa Ortiz', team: null } })).toBe('Quedó a cargo de Luisa Ortiz');
        expect(says({ kind: 'assigned', from: { owner: 'Luisa Ortiz', team: null }, to: { owner: null, team: 'Soporte' } })).toBe('Pasó de Luisa Ortiz a Soporte');
        expect(says({ kind: 'assigned', from: { owner: 'Luisa Ortiz', team: null }, to: none })).toBe('Quedó sin responsable');
        // Del equipo a una de sus personas: se dice la persona.
        expect(says({ kind: 'assigned', from: { owner: null, team: 'Soporte' }, to: { owner: 'Pedro Gil', team: 'Soporte' } })).toBe('Pasó de Soporte a Pedro Gil');
    });

    it('lo que cambió, a quién se espera y las fechas', () => {
        expect(says({ kind: 'edited', fields: ['kind'], kinds: ['complaint', 'claim'] })).toBe('Pasó de queja a reclamo');
        expect(says({ kind: 'edited', fields: ['subject'], kinds: null })).toBe('Se corrigieron sus datos');
        expect(says({ kind: 'waiting', on: 'customer', check_on: null })).toBe('Quedó esperando al cliente');
        expect(says({ kind: 'waiting', on: 'other', check_on: null })).toBe('Quedó esperando a otra empresa');
        expect(says({ kind: 'waiting', on: 'other', check_on: '2027-01-05' })).toBe('Quedó esperando a otra empresa, para volver a mirarlo el 5 de enero');
        expect(says({ kind: 'extended', from: '2027-01-14', until: '2027-01-28' })).toBe('Se dio más tiempo: del 14 de enero al 28 de enero');
        expect(says({ kind: 'extended', from: null, until: '2027-01-28' })).toBe('Se dio más tiempo: hasta el 28 de enero');
        expect(says({ kind: 'step', done: true })).toBe('Paso hecho');
        expect(says({ kind: 'step', done: false })).toBe('Paso que se volvió a dejar pendiente');
    });

    it('cómo terminó, y si se volvió a abrir', () => {
        expect(says({ kind: 'resolved', on_time: true, took: 4 })).toBe('Se respondió a tiempo, en 4 días hábiles');
        expect(says({ kind: 'resolved', on_time: false, took: 17 })).toBe('Se respondió después de la fecha, en 17 días hábiles');
        expect(says({ kind: 'resolved', on_time: true, took: 0 })).toBe('Se respondió a tiempo, el mismo día');
        expect(says({ kind: 'resolved', on_time: null, took: null })).toBe('Se respondió');
        expect(says({ kind: 'reopened' })).toBe('Se volvió a abrir');
        expect(says({ kind: 'reopened', actor: 'customer' })).toBe('El cliente dijo que no quedó resuelto');
        expect(says({ kind: 'reopened', actor: 'agent' })).toBe('El cliente dijo que no quedó resuelto'); // se lo dijo al agente
        expect(says({ kind: 'rated', rating: 5 })).toBe('El cliente calificó la respuesta con 5 de 5');
        expect(says({ kind: 'cancelled' })).toBe('Se anuló');
    });

    it('lo que se escribió, y a quién', () => {
        expect(says({ kind: 'note' })).toBe('Nota del equipo');
        expect(says({ kind: 'told' })).toBe('Se le escribió al cliente');
        expect(says({ kind: 'added', actor: 'customer' })).toBe('El cliente agregó algo');
        expect(says({ kind: 'reviewing' })).toBe('Quedó en revisión');
    });
});

describe('Quién fue', () => {
    it('la persona del equipo, tú, el cliente, el agente o la app', () => {
        expect(eventWho(anEvent({ kind: 'note' }), c, clock.t)).toBe('Luisa Ortiz');
        expect(eventWho(anEvent({ kind: 'note', mine: true }), c, clock.t)).toBe('Tú');
        expect(eventWho(anEvent({ kind: 'note', by: null }), c, clock.t)).toBe('Alguien del equipo');
        expect(eventWho(anEvent({ kind: 'added', actor: 'customer', by: null }), c, clock.t)).toBe('Ana Rojas');
        expect(eventWho(anEvent({ kind: 'added', actor: 'customer', by: null }), aDetail({ contact: null }), clock.t)).toBe('El cliente');
        expect(eventWho(anEvent({ kind: 'opened', actor: 'agent', by: null }), c, clock.t)).toBe('Agente con IA');
        expect(eventWho(anEvent({ kind: 'assigned', actor: 'app', by: null }), c, clock.t)).toBe('Automático');
    });
});

it('lo que llegó del cliente cuenta aunque lo haya escrito el agente por él; lo que hace la app sola, no', () => {
    expect(arrived(anEvent({ kind: 'added', actor: 'customer' }))).toBe(true);
    expect(arrived(anEvent({ kind: 'added', actor: 'agent' }))).toBe(true);
    expect(arrived(anEvent({ kind: 'opened', actor: 'app' }))).toBe(true); // vino de otro sistema
    expect(arrived(anEvent({ kind: 'reviewing', actor: 'app' }))).toBe(false);
    expect(arrived(anEvent({ kind: 'note' }))).toBe(false);
});

describe('Si le llegó', () => {
    const sent = (via: string, state: string, problem: string | null = null) => sentText({ via, state, problem } as never, clock.t);

    it('por dónde y en qué quedó', () => {
        expect(sent('', 'waiting')).toEqual({ text: 'En camino', tone: 'muted' });
        expect(sent('chat', 'sent')).toEqual({ text: 'Enviado por el chat', tone: 'muted' });
        expect(sent('template', 'delivered')).toEqual({ text: 'Entregado por WhatsApp', tone: 'muted' });
        expect(sent('whatsapp', 'read')).toEqual({ text: 'Leído en WhatsApp', tone: 'read' });
        expect(sent('chat', 'read')).toEqual({ text: 'Leído en el chat', tone: 'read' });
        expect(sent('email', 'sent')).toEqual({ text: 'Enviado por correo', tone: 'muted' });
        expect(sent('page', 'page')).toEqual({ text: 'Quedó en la página de su caso', tone: 'muted' });
    });

    it('si falló, por qué y dónde lo ve', () => {
        expect(sent('chat', 'failed', 'Ese número ya no tiene WhatsApp.')).toEqual({ text: 'No le llegó: Ese número ya no tiene WhatsApp. Lo ve en la página de su caso.', tone: 'failed' });
        expect(sent('email', 'failed')).toEqual({ text: 'No le llegó. Lo ve en la página de su caso.', tone: 'failed' });
    });
});
