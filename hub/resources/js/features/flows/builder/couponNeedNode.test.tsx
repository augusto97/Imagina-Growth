import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n, { loadTexts } from '@/lib/i18n';
import { branchesOf, branchLabel } from '../catalog';
import { sendMoments } from '../moments';
import type { FlowOptions, Graph, GraphNode } from '../types';
import { describeNode } from './describe';
import { NodePanel } from './NodePanel';
import { stepFunnel } from './stepFunnel';

/* El paso «Cupón» solo para quien lo necesita (0.94.0): la regla a la vista, su propia salida y lo que dicen los resultados. */

const t = i18n.t.bind(i18n);

const options = {
    nodes: [],
    events: [],
    templates: [],
    segments: [],
    flows: [],
    date_attributes: [],
    threshold_metrics: [],
    coupon_need: { share: 50, min_orders: 2, days: 90 },
} as FlowOptions;

const workspace = { id: 'ws_1', name: 'Tenis del Eje', slug: 'eje', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'manageMarketing'], requires_two_factor: false } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

const coupon = (config: Record<string, unknown> = {}): GraphNode => ({ id: 'c1', type: 'coupon', config: { kind: 'percent', amount: '10', expires_in_days: 7, prefix: 'IGR', ...config } });
const send = (id: string): GraphNode => ({ id, type: 'send_email', config: { template_id: `tpl_${id}`, kind: 'marketing' } });

let last: Record<string, unknown> = {};

function Panel({ config, graph, whatsapp }: { config?: Record<string, unknown>; graph?: Graph; whatsapp?: FlowOptions['whatsapp'] }) {
    const [node, setNode] = useState(coupon(config));
    return (
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <NodePanel
                        node={node}
                        options={{ ...options, whatsapp: whatsapp ?? null }}
                        issues={[]}
                        readOnly={false}
                        webhookSecret={null}
                        graph={graph}
                        onChange={(next) => {
                            last = next;
                            setNode({ ...node, config: next });
                        }}
                        onDelete={() => undefined}
                    />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeAll(() => loadTexts(['flows', 'campaigns-pace']));

afterEach(() => {
    cleanup();
    last = {};
});

describe('solo para quien lo necesita', () => {
    it('viene apagado: el paso tiene las salidas de siempre', () => {
        render(<Panel />);
        expect(screen.getByRole('switch', { name: 'Solo para quien lo necesita' })).not.toBeChecked();
        expect(screen.queryByLabelText('Cuántas veces te ha comprado')).toBeNull();
        expect(branchesOf(coupon())).toEqual([null, 'failed']);
    });

    it('al prenderlo guarda la regla del negocio, la muestra escrita y dice qué le llega a quien compra sin descuento', async () => {
        const user = userEvent.setup();
        render(<Panel />);
        await user.click(screen.getByRole('switch', { name: 'Solo para quien lo necesita' }));
        expect(last).toMatchObject({ only_if_needed: true, need: { share: 50, min_orders: 2, days: 90 }, amount: '10' });
        expect(screen.getByText(/Compra sin descuento quien te ha comprado 2 veces o más, pagó sin descuento más de la mitad de las veces y compró en los últimos 3 meses\./)).toBeInTheDocument();
        expect(screen.getByText(/el correo o el SMS le llega sin lo que habla del cupón/)).toBeInTheDocument();
        expect(screen.getByText(/conecta esa salida con otro mensaje, sin cupón/)).toBeInTheDocument();

        await user.selectOptions(screen.getByLabelText('Cuántas de esas veces pagó sin descuento'), 'Todas');
        expect(last).toMatchObject({ need: { share: 100, min_orders: 2, days: 90 } });

        // Se apaga sin perder la regla que se eligió.
        await user.click(screen.getByRole('switch', { name: 'Solo para quien lo necesita' }));
        expect(last).toMatchObject({ only_if_needed: false, need: { share: 100, min_orders: 2, days: 90 } });
        expect(screen.queryByLabelText('Cuántas veces te ha comprado')).toBeNull();
    });

    it('con la salida conectada ya no hace falta la explicación, y un WhatsApp sin plantillas también se recorta', () => {
        const on = { only_if_needed: true, need: { share: 80, min_orders: 1, days: 180 } };
        const graph: Graph = { nodes: [coupon(on), send('m1')], edges: [{ from: 'c1', to: 'm1', branch: 'not_needed' }] };
        const { unmount } = render(<Panel config={on} graph={graph} />);
        expect(screen.queryByText(/Si no conectas esa salida/)).toBeNull();
        unmount();
        render(<Panel config={on} whatsapp={{ name: 'Zender', provider: 'zender', official: false, marketing: false, templates: false, buttons: false, media: true }} />);
        expect(screen.getByText(/Si no conectas esa salida/)).toBeInTheDocument();
        expect(screen.queryByText(/aprobado por Meta no se puede recortar/)).toBeNull();
    });

    it('tiene una salida más, con el nombre que usa el aviso al publicar, y el paso lo dice', () => {
        const node = coupon({ only_if_needed: true });
        expect(branchesOf(node)).toEqual([null, 'failed', 'not_needed']);
        expect(branchLabel(t, 'coupon', 'not_needed')).toBe('Si compra sin descuento');
        expect(describeNode(t, node, { options }).details).toEqual(['Solo para quien lo necesita']);
        expect(describeNode(t, coupon(), { options }).details).toEqual([]);
    });

    it('«Qué va a salir» dice que a cada quien le toca un mensaje', () => {
        const on = { only_if_needed: true };
        const graph = (config: Record<string, unknown>): Graph => ({
            nodes: [{ id: 'trigger', type: 'trigger', config: {} }, coupon(config), send('m1'), send('m2')],
            edges: [
                { from: 'trigger', to: 'c1' },
                { from: 'c1', to: 'm1' },
                { from: 'c1', to: 'm2', branch: 'not_needed' },
            ],
        });
        expect(sendMoments(graph(on)).map((m) => [m.sends[0]?.id, m.choice])).toEqual([
            ['m1', true],
            ['m2', true],
        ]);
        // Apagado, esa salida no existe: solo sale el de siempre.
        expect(sendMoments(graph({})).map((m) => [m.sends[0]?.id, m.choice])).toEqual([['m1', false]]);
    });

    it('los resultados cuentan aparte a quienes compran sin descuento', () => {
        const stats = { c1: { reached: 30, outcomes: { continue: 18, skipped: 10, failed: 2 }, converted: 0, messages: {} } };
        const step = (config: Record<string, unknown>) => stepFunnel({ nodes: [coupon(config)], edges: [] }, stats, 30)[0];
        expect(step({ only_if_needed: true })).toMatchObject({ notSent: 2, spared: 10 });
        expect(step({})).toMatchObject({ notSent: 2, spared: 0 });
        expect(t('flows.test.reasons.buys_full_price')).toBe('Compra sin descuento: el cupón es solo para quien lo necesita');
    });
});
