import { beforeEach, describe, expect, it, vi } from 'vitest';
import i18n from '@/lib/i18n';
import { ago, inboxNow, NOW, person, transfer } from './now.fixtures';
import { createNowRefresher, defaultScope, type Figure, figureFilters, nowActions, peopleInOrder, peopleShown, transferText, waitedFor, waitedText, waitLimit } from './now';

/* «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5): qué pide actuar, en qué orden van las personas y qué lista abre cada cifra. */

const t = i18n.getFixedT('es-CO');
const kinds = (now: ReturnType<typeof inboxNow>) => nowActions(now).map((a) => (a.kind === 'away' || a.kind === 'gone' ? `${a.kind}:${a.person.name}` : a.kind));

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

describe('lo que pide actuar', () => {
    it('sin nadie que lleve mucho no pide nada, aunque haya clientes esperando', () => {
        expect(nowActions(inboxNow())).toEqual([]);
        expect(nowActions(inboxNow({ waiting: { total: 4, late: 0, since: ago(6), rows: [] }, ownerless: { waiting: 2, late: 0, since: ago(6) } }))).toEqual([]);
    });

    it('va primero lo del cliente: los que llevan mucho, los que nadie tiene, la IA y quien no está con clientes esperándole', () => {
        const now = inboxNow({
            waiting: { total: 9, late: 6, since: ago(80), rows: [] },
            ownerless: { waiting: 3, late: 2, since: ago(40) },
            ai: { state: 'no_ai', reason: 'budget', team_hours: false, alone: 0 },
            people: [person('usr_1', 'Ana', { me: true }), person('usr_2', 'Laura', { status: 'lunch', online: false, waiting: 4, late: 3, open: 7, since: ago(80) })],
        });
        expect(nowActions(now)).toMatchObject([{ kind: 'late', count: 6 }, { kind: 'ownerless', count: 3, nobody: false }, { kind: 'ai', reason: 'budget' }, { kind: 'away', person: { name: 'Laura' } }]);
    });

    it('los que nadie tiene cuentan desde que llevan mucho, o enseguida si no hay nadie disponible', () => {
        const ownerless = { waiting: 2, late: 0, since: ago(3) };
        expect(nowActions(inboxNow({ ownerless, online: 1 }))).toEqual([]);
        expect(nowActions(inboxNow({ ownerless, online: 0 }))).toEqual([{ kind: 'ownerless', count: 2, nobody: true }]);
    });

    it('una pausa con clientes de hace poco no pide nada; con clientes que llevan mucho, sí, si hay a quién pasárselos', () => {
        const laura = (over: object) => person('usr_2', 'Laura', { status: 'pause', online: false, waiting: 2, open: 5, ...over });
        const people = (over: object, ana = {}) => [person('usr_1', 'Ana', { me: true, ...ana }), laura(over)];
        expect(kinds(inboxNow({ people: people({ late: 0 }) }))).toEqual([]);
        expect(kinds(inboxNow({ people: people({ late: 1 }) }))).toEqual(['away:Laura']);
        expect(kinds(inboxNow({ people: people({ late: 1 }, { online: false, status: 'off' }), online: 0 }))).toEqual([]);
        // Quien sí está atendiendo no es «alguien que no está».
        expect(kinds(inboxNow({ people: people({ late: 1, online: true, status: 'available' }) }))).toEqual([]);
    });

    it('quien ya no atiende y dejó chats abiertos sale siempre: nadie más los mira', () => {
        const pedro = person('usr_3', 'Pedro', { status: null, online: false, version: null, open: 8 });
        expect(kinds(inboxNow({ people: [person('usr_1', 'Ana', { online: false, status: 'off' }), pedro], online: 0 }))).toEqual(['gone:Pedro']);
        expect(kinds(inboxNow({ people: [{ ...pedro, open: 0 }] }))).toEqual([]);
    });

    it('son cuatro como mucho, y de las personas, las dos con más clientes esperando', () => {
        const out = (id: string, name: string, late: number) => person(id, name, { status: 'off', online: false, waiting: late, late, open: late });
        const people = [person('usr_1', 'Ana'), out('usr_2', 'Laura', 1), out('usr_3', 'Pedro', 5), out('usr_4', 'Sofía', 3)];
        expect(kinds(inboxNow({ people }))).toEqual(['away:Pedro', 'away:Sofía']);
        const all = inboxNow({ people, waiting: { total: 12, late: 9, since: ago(90), rows: [] }, ownerless: { waiting: 3, late: 1, since: ago(30) }, ai: { state: 'no_ai', reason: null, team_hours: false, alone: 0 } });
        expect(kinds(all)).toEqual(['late', 'ownerless', 'ai', 'away:Pedro']);
    });
});

describe('cada cifra abre su lista', () => {
    const laura = person('usr_2', 'Laura');
    it.each<[Figure, object]>([
        // Los mismos filtros con que `InboxNowTest` comprueba que la cifra y la lista dicen lo mismo.
        [{ of: 'late', minutes: 20 }, { view: 'needs_person', sort: 'waiting', waited: 20 }],
        [{ of: 'waiting' }, { view: 'needs_person', sort: 'waiting' }],
        [{ of: 'ownerless' }, { view: 'needs_person', sort: 'waiting', assignee: 'none' }],
        [{ of: 'team', team: { id: 'itm_1', name: 'Ventas' } }, { view: 'needs_person', sort: 'waiting', assignee: 'none', team: 'itm_1', teamName: 'Ventas' }],
        [{ of: 'open', person: laura }, { assignee: 'usr_2', assigneeName: 'Laura' }],
        [{ of: 'theirs', person: laura }, { view: 'needs_person', sort: 'waiting', assignee: 'usr_2', assigneeName: 'Laura' }],
        [{ of: 'ai' }, { ai_alone: true }],
    ])('%o', (figure, filters) => {
        expect(figureFilters(figure)).toEqual(filters);
    });
});

describe('las personas', () => {
    it('en un orden que no salta: disponibles, ausentes, los que dijeron por qué no están, los demás y quien ya no atiende', () => {
        const people = [
            person('usr_1', 'Zoe'),
            person('usr_2', 'Luis', { status: null, online: false, open: 2 }),
            person('usr_3', 'Eva', { status: 'off', online: false }),
            person('usr_4', 'Ágata', { status: 'available', online: false }),
            person('usr_5', 'Iván', { status: 'meeting', online: false }),
            person('usr_6', 'Rosa', { status: 'absent', online: false }),
            person('usr_7', 'Álvaro', { waiting: 9, late: 9 }),
        ];
        expect(peopleInOrder(people, 'es-CO').map((p) => p.name)).toEqual(['Álvaro', 'Zoe', 'Rosa', 'Iván', 'Ágata', 'Eva', 'Luis']);
    });

    it('en un equipo grande se guardan las que no están y no tienen chats; en uno pequeño salen todas', () => {
        const away = (n: number, over = {}) => Array.from({ length: n }, (_, i) => person(`usr_9${i}`, `Persona ${i}`, { status: 'off', online: false, ...over }));
        const few = [person('usr_1', 'Ana'), ...away(4)];
        expect(peopleShown(few)).toEqual({ shown: few, more: 0 });
        const many = [person('usr_1', 'Ana'), ...away(9), person('usr_2', 'Laura', { status: 'off', online: false, open: 1 }), person('usr_3', 'Pedro', { status: 'lunch', online: false })];
        const { shown, more } = peopleShown(many);
        expect(shown.map((p) => p.name)).toEqual(['Ana', 'Laura', 'Pedro']);
        expect(more).toBe(9);
    });

    it('a quien vuelve en un rato se le proponen los que esperan; a quien no, todos', () => {
        const of = (over: object) => defaultScope(person('usr_2', 'Laura', { open: 6, waiting: 2, ...over }));
        expect(of({ status: 'lunch', online: false })).toBe('waiting');
        expect(of({ status: 'available', online: true })).toBe('waiting');
        expect(of({ status: 'off', online: false })).toBe('all');
        expect(of({ status: null, online: false })).toBe('all');
        expect(of({ status: 'lunch', online: false, waiting: 0 })).toBe('all');
    });
});

describe('cómo se dice', () => {
    const now = new Date(NOW);

    it('cuánto lleva esperando', () => {
        expect([ago(18), ago(0.4), null].map((since) => waitedFor(since, now))).toEqual(['18 min', '', '']);
        expect(waitedText(ago(0.4), now, t)).toBe('ahora mismo');
        expect(waitedText(ago(18), now, t)).toBe('hace 18 min');
        expect(waitedText(ago(65), now, t)).toBe('hace 1 h 5 min');
        expect(waitedText(ago(60 * 24 * 3), now, t)).toBe('hace 3 d');
        // El reloj del aparato puede ir atrás del hub.
        expect(waitedText(new Date(now.getTime() + 30_000).toISOString(), now, t)).toBe('ahora mismo');
        expect(waitedText(null, now, t)).toBe('');
    });

    it('desde cuándo es mucho', () => {
        expect(waitLimit(15, t)).toBe('15 minutos');
        expect(waitLimit(1, t)).toBe('1 minuto');
        expect(waitLimit(60, t)).toBe('1 hora');
        expect(waitLimit(120, t)).toBe('2 horas');
        expect(waitLimit(90, t)).toBe('90 minutos');
    });

    it('cómo terminó un traspaso, con lo que no se movió y por qué', () => {
        expect(transferText(transfer(), t)).toEqual({ title: '12 chats de Laura pasaron a Pedro', detail: '' });
        expect(transferText(transfer({ to: null, moved: 10, unplaced: 2 }), t)).toEqual({
            title: '10 chats de Laura se repartieron entre el equipo', detail: '2 se quedaron como estaban: nadie disponible tenía cupo.',
        });
        expect(transferText(transfer({ moved: 1, total: 2, position: 2 }), t)).toEqual({ title: '1 chat de Laura pasó a Pedro', detail: '1 se quedó como estaba: alguien lo tomó o lo cerró mientras tanto.' });
        expect(transferText(transfer({ from: null, to: null, moved: 4, total: 4 }), t).title).toBe('Se repartieron 4 chats que esperaban sin asignar');
        expect(transferText(transfer({ from: null, to: null, team: 'Ventas', moved: 1, total: 1 }), t).title).toBe('Se repartió 1 chat que esperaba en Ventas');
        expect(transferText(transfer({ moved: 0, unplaced: 12 }), t).title).toBe('No se movió ningún chat');
        expect(transferText(transfer({ status: 'failed', moved: 50, position: 50, total: 120 }), t)).toEqual({ title: '50 chats de Laura pasaron a Pedro', detail: 'No se pudo terminar: los otros 70 siguen como estaban.' });
    });

    it('mientras se mueven, por dónde va; y al deshacer, cuántos volvieron y cuántos no', () => {
        expect(transferText(transfer({ status: 'running', position: 50, moved: 48, total: 120 }), t)).toEqual({ title: 'Pasando los chats de Laura a Pedro', detail: '50 de 120' });
        expect(transferText(transfer({ status: 'running', from: null, to: null, position: 0, total: 60 }), t)).toEqual({ title: 'Repartiendo los chats que esperan', detail: '0 de 60' });
        expect(transferText(transfer({ status: 'undoing', position: 5 }), t)).toEqual({ title: 'Devolviendo los chats', detail: '5 de 12' });
        expect(transferText(transfer({ status: 'undone', undone: 10 }), t)).toEqual({ title: '10 chats volvieron a Laura', detail: '2 se quedaron donde están: ya los respondieron o cambiaron de dueño.' });
        expect(transferText(transfer({ status: 'undone', from: null, to: null, undone: 12 }), t)).toEqual({ title: '12 chats volvieron a «Sin asignar»', detail: '' });
        expect(transferText(transfer({ status: 'undone', undone: 0 }), t).title).toBe('No volvió ningún chat');
    });
});

describe('los avisos en vivo', () => {
    it('pide enseguida y otra vez cuando el hub ya no recuerda lo de antes; con muchos avisos, una vez cada 5 segundos', () => {
        vi.useFakeTimers();
        try {
            const refetch = vi.fn();
            const live = createNowRefresher(refetch, 5_000);
            live.push();
            live.push();
            expect(refetch).toHaveBeenCalledTimes(1);
            vi.advanceTimersByTime(4_999);
            expect(refetch).toHaveBeenCalledTimes(1);
            vi.advanceTimersByTime(1);
            expect(refetch).toHaveBeenCalledTimes(2);
            // Nada más llegó: no sigue pidiendo.
            vi.advanceTimersByTime(60_000);
            expect(refetch).toHaveBeenCalledTimes(2);
            // Avisos seguidos durante 20 segundos: uno al empezar y uno cada 5, con el último cambio siempre incluido.
            for (let s = 0; s < 20; s += 1) {
                live.push();
                vi.advanceTimersByTime(1_000);
            }
            vi.advanceTimersByTime(60_000);
            expect(refetch).toHaveBeenCalledTimes(2 + 6);
            live.push();
            live.cancel();
            vi.advanceTimersByTime(60_000);
            expect(refetch).toHaveBeenCalledTimes(9);
        } finally {
            vi.useRealTimers();
        }
    });
});
