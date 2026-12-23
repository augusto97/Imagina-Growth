import { render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { loadTexts } from '@/lib/i18n';
import { couponBefore, fitTemplates, triggerData } from './templateFit';
import { NodePanel } from './builder/NodePanel';
import type { FlowOptions, Graph, TemplateOption } from './types';

/* Los mensajes que sirven para como empieza la automatización van primero (0.84.0, M7). */

vi.mock('@/hooks/useWorkspace', () => ({
    useWorkspace: () => ({ workspace: { id: 'ws_1', name: 'Demo', currency: 'COP', locale: 'es-CO', business_type: 'store' } }),
    useCan: () => true,
}));

const tpl = (id: string, name: string, about: string[] = [], needs: string[] = []): TemplateOption => ({ id, name, channel: 'email', category: 'marketing', library_key: null, status: 'ready', about, needs });
const templates = [tpl('a', 'Aviso de cita', ['cita'], ['cita']), tpl('b', 'Boletín'), tpl('c', 'Carrito', ['carrito'], ['carrito']), tpl('d', 'Cumpleaños', ['cupon'], ['cupon']), tpl('e', 'Recompra', ['carrito'], [])];
const graph: Graph = {
    nodes: ['trigger', 'coupon', 'wait', 'send_email'].map((type, i) => ({ id: `n${i}`, type, config: {} })),
    edges: [
        { from: 'n0', to: 'n1' },
        { from: 'n1', to: 'n2' },
        { from: 'n2', to: 'n3' },
    ],
};
const options = { event_data: { 'cart.abandoned': ['carrito'] }, date_data: { expected_next_order_at: ['carrito', 'producto'] } };

describe('los mensajes de un paso de envío', () => {
    it('sabe qué trae cada inicio; de otro sistema no se sabe', () => {
        expect(triggerData({ type: 'event', event: 'cart.abandoned', filters: [] }, options)).toEqual(['carrito']);
        expect(triggerData({ type: 'event', event: 'customer.registered', filters: [] }, options)).toEqual([]);
        expect(triggerData({ type: 'date', attribute: 'expected_next_order_at', offset_days: 0, hour: 9 }, options)).toEqual(['carrito', 'producto']);
        expect(triggerData({ type: 'manual' }, options)).toEqual([]);
        expect(triggerData({ type: 'webhook' }, options)).toBeNull();
    });

    it('mira si se pasa por un cupón antes del paso', () => {
        expect(couponBefore(graph, 'n3')).toBe(true);
        expect(couponBefore(graph, 'n1')).toBe(false);
    });

    it('primero los que hablan de lo que trae el inicio, después los de siempre y al final los que necesitan otra cosa', () => {
        const fitted = fitTemplates(templates, ['carrito'], false);
        expect(fitted.map((f) => f.template.id)).toEqual(['c', 'e', 'b', 'a', 'd']);
        expect(fitted.map((f) => f.missing)).toEqual([[], [], [], ['cita'], ['cupon']]);
        // Sin saber qué manda el otro sistema no se descarta ninguno, salvo el cupón, que lo crea un paso.
        expect(fitTemplates(templates, null, true).every((f) => f.missing.length === 0)).toBe(true);
    });

    it('el panel del paso los separa y dice qué necesita cada uno', async () => {
        await loadTexts(['flows', 'templates']);
        const all: FlowOptions = { nodes: [], events: [], templates, segments: [], flows: [], date_attributes: [], threshold_metrics: [], ...options };
        render(
            <NodePanel
                node={{ id: 'n3', type: 'send_email', config: {} }}
                options={all}
                issues={[]}
                readOnly={false}
                webhookSecret={null}
                onChange={() => undefined}
                onDelete={() => undefined}
                trigger={{ type: 'event', event: 'cart.abandoned', filters: [] }}
                graph={graph}
            />,
        );
        const others = screen.getByRole('group', { name: 'Necesitan datos que esta automatización no tiene' });
        expect(within(others).getAllByRole('option').map((o) => o.textContent)).toEqual(['Aviso de cita (necesita una cita)']);
        expect(within(screen.getByLabelText('Plantilla')).getAllByRole('option').map((o) => o.textContent)).toEqual(['Elige una plantilla', 'Carrito', 'Cumpleaños', 'Recompra', 'Boletín', 'Aviso de cita (necesita una cita)']);
    });
});
