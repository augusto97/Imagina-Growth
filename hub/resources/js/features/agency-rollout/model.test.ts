import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { client, rollout, row, unit } from './fixtures';
import { countsText, decide, defaultChoice, inUse, isOn, lookalikes, pending, picksOf, planOf, progress, publishableNow, shown, stateCounts, tally, toggle, toReview, undoable, urgent } from './model';
import { happens, low, tallyText } from './words';

const t = i18n.t.bind(i18n);
const same = client('ws_a', 'Alfa');
const changed = client('ws_b', 'Bravo', [{ state: 'changed', changed: true }]);
const missing = client('ws_c', 'Café', [{ state: 'missing', version: null, piece: null }]);
const all = [same, changed, missing];

describe('qué se le lleva a cada cliente', () => {
    it('viene elegido lo que no le quita nada a nadie; a quien no la tiene, solo si alguien lo pide', () => {
        expect(all.map((c) => isOn(c, {}))).toEqual([true, true, false]);
        expect(picksOf(all, {})).toEqual([
            { id: 'ws_a', unit: 'main', action: 'update' },
            { id: 'ws_b', unit: 'main', action: 'merge' },
        ]);
        expect(picksOf(all, toggle({}, missing, true)).at(-1)).toEqual({ id: 'ws_c', unit: 'main', action: 'add' });
    });

    it('lo que ya la tiene, no se puede, espera a Meta o sigue por su lado no se elige', () => {
        for (const state of ['current', 'blocked', 'waiting', 'draft', 'running', 'detached', 'lookalike', 'checking'] as const) {
            expect(isOn(client('ws_x', 'X', [{ state }]), { ws_x: { on: true } })).toBe(false);
        }
    });

    it('«Dejarla como está» lo saca de la lista, y marcarlo otra vez vuelve a lo sugerido', () => {
        const left = decide({}, changed, { main: 'leave' });
        expect(isOn(changed, left)).toBe(false);
        expect(picksOf([changed], toggle(left, changed, true))).toEqual([{ id: 'ws_b', unit: 'main', action: 'merge' }]);
    });

    it('lo que se eligió deja de valer si ya no es posible', () => {
        const decisions = decide({}, changed, { main: 'replace' });
        expect(planOf(changed, decisions)[0]?.choice).toBe('replace');
        // Mientras tanto el cliente deshizo su cambio: ahora solo se pone al día.
        expect(planOf(client('ws_b', 'Bravo'), decisions)[0]?.choice).toBe('update');
    });

    it('en un kit, la pieza que el cliente borró o que se parece a otra suya espera a que alguien lo diga', () => {
        expect(defaultChoice(unit({ state: 'missing', deleted: true }), true)).toBe('leave');
        expect(defaultChoice(unit({ state: 'missing', maybe: { id: 'fl_9', name: 'Bienvenida' } }), true)).toBe('leave');
        expect(defaultChoice(unit({ state: 'missing' }), true)).toBe('add');
        // Sola, elegir al cliente ya es pedirla.
        expect(defaultChoice(unit({ state: 'missing', deleted: true }), false)).toBe('add');
    });

    it('cuenta a cada cliente una vez, por lo que más lo cambia', () => {
        const picks = [
            { id: 'ws_a', unit: 'p1', action: 'update' as const },
            { id: 'ws_a', unit: 'p2', action: 'merge' as const },
            { id: 'ws_b', unit: 'p1', action: 'add' as const },
        ];
        const { clients, by } = tally(picks);
        expect(clients).toBe(2);
        expect(by).toEqual({ update: 0, merge: 1, replace: 0, add: 1 });
        expect(tallyText(t, by)).toBe('1 suma lo nuevo a lo suyo · 1 la recibe por primera vez');
        expect(publishableNow(picks)).toBe(1);
    });

    it('un grupo en uso avisa solo donde se publicaría de una vez', () => {
        const uses = '2 campañas';
        const groups = [client('ws_a', 'Alfa', [{ kind: 'segment', uses }]), client('ws_b', 'Bravo', [{ kind: 'segment', state: 'changed', uses }])];
        expect(inUse(groups, picksOf(groups, {}))).toEqual([{ id: 'ws_a', name: 'Alfa', unit: 'main', uses }]);
    });
});

describe('la lista de clientes', () => {
    it('primero los que piden mirarlos; busca sin tildes', () => {
        expect(shown(all, 'all', '').map((c) => c.name)).toEqual(['Bravo', 'Alfa', 'Café']);
        expect(shown(all, 'all', 'cafe').map((c) => c.name)).toEqual(['Café']);
        expect(shown(all, 'missing', '').map((c) => c.name)).toEqual(['Café']);
        expect(stateCounts(all)).toEqual([
            { state: 'changed', count: 1 },
            { state: 'update', count: 1 },
            { state: 'missing', count: 1 },
        ]);
        expect(toReview(all).map((c) => c.name)).toEqual(['Bravo']);
    });

    it('propone unir solo las iguales, con el nombre que tienen allá', () => {
        const twin = client('ws_d', 'Delta', [{ state: 'lookalike', maybe: { id: 'fl_7', name: 'Citas' } }]);
        const alike = client('ws_e', 'Eco', [{ state: 'missing', maybe: { id: 'fl_8', name: 'Recordatorio de cita' } }]);
        expect(lookalikes([twin, alike])).toEqual([{ id: 'ws_d', name: 'Delta', unit: 'main', piece: 'fl_7', pieceName: 'Citas', version: 1 }]);
    });

    it('dice qué va a pasar en cada uno, y cambia con lo que se elige', () => {
        expect(happens(t, same, {})).toEqual(['Queda al día']);
        expect(happens(t, changed, {})).toEqual(['Se suma lo nuevo y lo suyo se queda']);
        expect(happens(t, changed, decide({}, changed, { main: 'replace' }))).toEqual(['Se pone la nueva; la de antes se guarda']);
        expect(happens(t, changed, toggle({}, changed, false))).toEqual(['Se queda como está']);
        expect(happens(t, missing, {})).toEqual(['Se la puedes agregar']);
        expect(happens(t, client('ws_f', 'Fe', [{ state: 'missing', deleted: true }]), toggle({}, client('ws_f', 'Fe', [{ state: 'missing', deleted: true }]), true))).toEqual(['La borró: se agrega de nuevo']);
        expect(happens(t, client('ws_g', 'Gol', [{ state: 'blocked', why: 'No tiene WhatsApp conectado' }]), {})).toEqual(['No tiene WhatsApp conectado']);
        expect(happens(t, client('ws_h', 'Hoy', [{ state: 'changed', kind: 'agent', own: true, version: null }]), {})).toEqual(['Se suma a su agente y lo suyo se queda']);
    });

    it('en un kit dice qué pasa con cada pieza y por qué falta una', () => {
        const kit = client('ws_k', 'Kilo', [
            { unit: 'agent', kind: 'agent', name: 'El agente', state: 'changed' },
            { unit: 'p1', name: 'Bienvenida', state: 'update' },
            { unit: 'p2', name: 'Pide reseñas', state: 'missing', version: null, piece: null },
            { unit: 'p3', name: 'Cumpleaños', state: 'missing', deleted: true },
            { unit: 'p4', name: 'Carrito', state: 'blocked', why: 'No vende en línea' },
            { unit: 'p5', name: 'Citas', state: 'lookalike', maybe: { id: 'fl_7', name: 'Mis citas' } },
        ]);
        expect(happens(t, kit, {})).toEqual([
            'Queda al día: Bienvenida',
            'Se suma lo nuevo a lo suyo: El agente',
            'Se agrega: Pide reseñas',
            'Sin «Cumpleaños»: la borró',
            'Sin «Carrito»: no vende en línea',
            'Tiene una «Mis citas» igual: únela para llevarle lo nuevo',
        ]);
        expect(low('No tiene')).toBe('no tiene');
        // Todo en lo mismo: una sola línea.
        const away = client('ws_m', 'Mía', [{ unit: 'agent', state: 'detached' }, { unit: 'p1', state: 'detached' }]);
        expect(happens(t, away, {})).toEqual(['No se le lleva nada']);
        expect(happens(t, client('ws_n', 'Nora', [{ unit: 'agent', state: 'current' }, { unit: 'p1', state: 'current', changed: true }]), {})).toEqual(['Está al día, con cambios suyos']);
        expect(happens(t, client('ws_o', 'Olga', [{ unit: 'p1', state: 'blocked', why: 'No tiene WhatsApp conectado' }, { unit: 'p2', state: 'blocked', why: 'No vende en línea' }]), {})).toHaveLength(2);
    });
});

describe('cómo va un envío', () => {
    it('cuenta por cliente, en palabras', () => {
        const r = rollout({ counts: { total: 6, doing: 1, draft: 2, waiting: 1, live: 1, failed: 1, skipped: 0, undone: 0 } });
        expect(countsText(t, r)).toBe('1 listo · 2 por publicar · 1 en revisión de Meta · 1 falló');
        expect(progress(r)).toBeCloseTo(5 / 6);
        expect(progress(rollout({ counts: { total: 0, doing: 0, draft: 0, waiting: 0, live: 0, failed: 0, skipped: 0, undone: 0 } }))).toBe(1);
    });

    it('al entrar muestra el que corre, o el último si dejó algo pendiente', () => {
        const done = rollout({ id: 'aro_done', counts: { ...rollout().counts, draft: 0, live: 1 } });
        const old = rollout({ id: 'aro_old' });
        expect(pending([done, old])).toBeUndefined();
        expect(pending([old, done])?.id).toBe('aro_old');
        expect(pending([done, { ...old, busy: true }])?.id).toBe('aro_old');
    });

    it('pide mirar lo que falló y lo que hay que decidir', () => {
        const c = (over: Parameters<typeof row>[0]) => ({ id: 'ws', name: 'X', pieces: [row(over)] });
        expect(urgent(c({ status: 'failed' }))).toBe(true);
        expect(urgent(c({ status: 'failed', doing: 'apply' }))).toBe(false);
        expect(urgent(c({ status: 'live', ask: 'changed_since' }))).toBe(true);
        expect(urgent(c({}))).toBe(false);
        // «Deshacer en todos» no vuelve a pedir lo que ya se preguntó: eso se decide en cada cliente.
        expect(undoable(rollout({ clients: [c({ can_undo: false }), c({}), c({ ask: 'changed_since' })] }))).toBe(1);
    });
});
