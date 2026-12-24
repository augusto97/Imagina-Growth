import { describe, expect, it } from 'vitest';
import { stepFunnel } from './builder/stepFunnel';
import { byAttention, changeVs, filterFlows, hasTrend, isStatusFilter, lastDays, plain, statusCounts } from './listView';
import { miniDiagram } from './miniDiagram';
import type { FlowHealth, FlowHealthState, FlowShape, Graph, NodeStats } from './types';

/* La lista de automatizaciones, la miniatura de la biblioteca y «Paso a paso» de los resultados (0.61.0). */

const health = (state: FlowHealthState): FlowHealth => ({ state, cause: null, message: '', hint: null, action: null, since: null, failing: [], can_accept: false });

const flows = [
    { name: 'Carrito abandonado', description: 'Recupera la compra', status: 'active' as const, health: health('working') },
    { name: 'Segunda compra', description: null, status: 'paused' as const },
    { name: 'Recuperación de pagos', description: 'PSE y Efecty', status: 'draft' as const },
    { name: 'Vieja', description: null, status: 'archived' as const },
];

describe('la lista de automatizaciones', () => {
    it('cuenta cuántas hay en cada estado (las archivadas solo en «Todas»)', () => {
        expect(statusCounts(flows)).toEqual({ all: 4, stopped: 0, review: 0, working: 1, waiting: 0, paused: 1, draft: 1 });
    });

    it('una activa que todavía no se revisa espera a la primera persona (0.89.0)', () => {
        expect(statusCounts([{ status: 'active', health: null }, { status: 'active' }]).waiting).toBe(2);
    });

    it('primero las que no envían y las que hay que revisar; las demás no cambian de lugar (0.89.0)', () => {
        const list = [
            { id: 1, status: 'draft' as const },
            { id: 2, status: 'active' as const, health: health('review') },
            { id: 3, status: 'active' as const, health: health('working') },
            { id: 4, status: 'active' as const, health: health('stopped') },
            { id: 5, status: 'active' as const, health: health('waiting') },
            { id: 6, status: 'active' as const, health: health('stopped') },
        ];
        expect(byAttention(list).map((f) => f.id)).toEqual([4, 6, 2, 1, 3, 5]);
        expect([isStatusFilter('stopped'), isStatusFilter('active'), isStatusFilter(null)]).toEqual([true, false, false]);
    });

    it('filtra por estado y busca por nombre o por lo que hace, sin tildes ni mayúsculas', () => {
        expect(filterFlows(flows, 'paused', '').map((f) => f.name)).toEqual(['Segunda compra']);
        expect(filterFlows(flows, 'all', 'recuperacion').map((f) => f.name)).toEqual(['Recuperación de pagos']);
        expect(filterFlows(flows, 'all', 'efecty').map((f) => f.name)).toEqual(['Recuperación de pagos']);
        expect(filterFlows(flows, 'working', 'pagos')).toEqual([]);
        expect(filterFlows(flows, 'working', '').map((f) => f.name)).toEqual(['Carrito abandonado']);
        expect(plain('  Ñandú ÁRBOL ')).toBe('nandu arbol');
    });

    it('compara con el mes anterior solo si entonces hubo algo', () => {
        expect(changeVs(150, 100)).toBeCloseTo(0.5);
        expect(changeVs(50, 100)).toBeCloseTo(-0.5);
        expect(changeVs(10, 0)).toBeNull();
        expect(changeVs(10, undefined)).toBeNull();
        expect(changeVs(10, Number.NaN)).toBeNull();
    });

    it('la minigráfica se muestra con al menos un día con gente', () => {
        expect(hasTrend([0, 0, 0])).toBe(false);
        expect(hasTrend(undefined)).toBe(false);
        expect(hasTrend([0, 2, 0])).toBe(true);
        expect(lastDays([1, 2, 3, 4], 2)).toBe(7);
        expect(lastDays(undefined, 30)).toBe(0);
    });
});

describe('la miniatura del recorrido', () => {
    const cart: FlowShape = {
        nodes: [
            { id: 'trigger', type: 'trigger' },
            { id: 'wait', type: 'wait' },
            { id: 'wa', type: 'send_whatsapp' },
            { id: 'mail', type: 'send_email' },
            { id: 'end', type: 'exit' },
        ],
        edges: [
            { from: 'trigger', to: 'wait', branch: null },
            { from: 'wait', to: 'wa', branch: null },
            { from: 'wa', to: 'end', branch: null },
            { from: 'wa', to: 'mail', branch: 'failed' },
        ],
    };

    it('acuesta el lienzo: el tiempo de izquierda a derecha y las ramas hacia abajo', () => {
        const model = miniDiagram(cart);
        expect(model).not.toBeNull();
        const at = (id: string) => model?.steps.find((s) => s.id === id);
        expect(at('trigger')?.level).toBe(0);
        expect(at('wait')?.level).toBe(1);
        expect(at('wa')?.level).toBe(2);
        // El «Si no se envía» se abre en otro carril, en el nivel siguiente.
        expect(at('mail')?.level).toBe(3);
        expect(at('end')?.level).toBe(3);
        expect(at('mail')?.lane).not.toBe(at('end')?.lane);
        expect(model?.levels).toBe(4);
        expect(model?.lanes).toBeGreaterThanOrEqual(2);
        expect(model?.links).toHaveLength(4);
        expect(model?.links.find((l) => l.to.id === 'mail')?.branch).toBe('failed');
    });

    it('sin forma (las que hace su módulo) no dibuja nada', () => {
        expect(miniDiagram(null)).toBeNull();
        expect(miniDiagram({ nodes: [], edges: [] })).toBeNull();
    });
});

describe('«Paso a paso» de los resultados', () => {
    const graph: Graph = {
        nodes: [
            { id: 'trigger', type: 'trigger', config: {} },
            { id: 'wa', type: 'send_whatsapp', config: {} },
            { id: 'wait', type: 'wait', config: {} },
        ],
        edges: [
            { from: 'trigger', to: 'wait' },
            { from: 'wait', to: 'wa' },
        ],
    };
    const stats: Record<string, NodeStats> = {
        wait: { reached: 40, outcomes: {}, converted: 0, messages: {} },
        wa: { reached: 30, outcomes: { denied: 2, failed: 1 }, converted: 6, messages: { sent: 27, clicked: 9 } },
    };

    it('va en el orden del lienzo, sin el disparador, y dice qué parte de los que entraron llegó', () => {
        const steps = stepFunnel(graph, stats, 40);
        expect(steps.map((s) => s.id)).toEqual(['wait', 'wa']);
        expect(steps[0]?.share).toBe(1);
        expect(steps[1]).toMatchObject({ reached: 30, share: 0.75, sent: 27, notSent: 3, clicked: 9, converted: 6 });
    });

    it('sin nadie que entrara no hay porcentaje y sin datos no hay pasos', () => {
        expect(stepFunnel(graph, stats, 0)[0]?.share).toBeNull();
        expect(stepFunnel(graph, null, 10)).toEqual([]);
    });
});
