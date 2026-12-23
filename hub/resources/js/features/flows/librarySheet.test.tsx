import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { LibraryCard } from './LibraryGallery';
import { LibraryPreviewSheet } from './LibraryPreviewSheet';
import type { LibraryFlow, LibraryFlowPreview, LibraryMessage } from './types';

/*
 * 0.84.0, revisión M14: «Carrito abandonado» se activaba de un toque y le daba un cupón del 10 % a cada persona sin decirlo. Ahora la
 * tarjeta lo dice y, antes de activarla, se ve qué va a salir, cuándo y el descuento, que se cambia o se quita.
 */

const cart: LibraryFlow = {
    key: 'abandoned_cart', number: 2, name: 'Carrito abandonado', description: 'Le recuerda su carrito.', phase: 2, available: true, module: null, trigger: null, templates: [], missing_templates: [], created_flow_id: null,
    steps: 6, goal_event: 'order.paid', goal: 'recover_sales', audience: 'store', verticals: null, rank: null, strategy: null, channels: ['whatsapp', 'email'], messages: 3, discount: 10,
};

const message = (id: string, channel: 'whatsapp' | 'email', text: string, coupon = false): LibraryMessage => ({
    node_id: id, channel, template_key: id, name: id, kind: 'marketing', subject: channel === 'email' ? text : null, preheader: null, text, buttons: [], in_library: true, coupon,
});

function preview(discount: number | null): LibraryFlowPreview {
    const given = discount !== 0;
    const wait = (id: string, value: number) => ({ id, type: 'wait', config: { mode: 'duration', duration: { value, unit: 'hours' } } });
    return {
        key: 'abandoned_cart', number: 2, name: cart.name, description: cart.description, module: null, trigger: { type: 'event', event: 'cart.abandoned', filters: [] }, goal: { event: 'order.paid', filters: [], window_days: 7 },
        reentry_policy: { mode: 'always' },
        graph: {
            nodes: [
                { id: 'trigger', type: 'trigger', config: {} }, wait('w1', 1), { id: 'wa', type: 'send_whatsapp', config: {} },
                ...(given ? [wait('w2', 23), { id: 'cpn', type: 'coupon', config: { kind: 'percent', amount: String(discount ?? 10), expires_in_days: 2 } }, { id: 'wa2', type: 'send_whatsapp', config: {} }, { id: 'em2', type: 'send_email', config: {} }] : []),
            ],
            edges: [{ from: 'trigger', to: 'w1' }, { from: 'w1', to: 'wa' }, ...(given ? [{ from: 'wa', to: 'w2' }, { from: 'w2', to: 'cpn' }, { from: 'cpn', to: 'wa2' }, { from: 'wa2', to: 'em2', branch: 'failed' }] : [])],
        },
        messages: [message('wa', 'whatsapp', 'Hola Laura, dejaste algo en tu carrito.'), ...(given ? [message('wa2', 'whatsapp', `Tu carrito sigue esperando y ahora tiene ${discount ?? 10}%.`, true), message('em2', 'email', 'Vuelve con un regalo', true)] : [])],
        discount: { percent: 10, expires_in_days: 2, removable: true }, coupons_available: true, whatsapp_connected: true, needs_approval: false,
    } as LibraryFlowPreview;
}

let answer: (discount: number | null) => LibraryFlowPreview = preview;

beforeEach(() => {
    answer = preview;
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const found = /library\/abandoned_cart(?:\?discount=(\d+))?$/.exec(path);
        return found ? Promise.resolve(answer(found[1] === undefined ? null : Number(found[1]))) : new Promise(() => undefined);
    });
    vi.spyOn(api, 'post').mockResolvedValue({ id: 'fl_1', name: cart.name, status: 'active', activated: true, existing: false, issues: {} });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function show(ui: React.ReactNode, abilities = ['viewDashboards', 'manageMarketing']) {
    const workspace = { id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>{ui}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('la tarjeta de la biblioteca', () => {
    it('dice el cupón que da y no se activa de un toque: primero se ve qué va a salir', async () => {
        const user = userEvent.setup();
        const onPreview = vi.fn();
        show(<LibraryCard flow={cart} onPreview={onPreview} />);
        expect(screen.getByText(/con un cupón del 10 %/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Activar' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Ver y activar' }));
        expect(onPreview).toHaveBeenCalledOnce();
        expect(api.post).not.toHaveBeenCalled();
    });
});

describe('antes de activarla', () => {
    it('dice cada mensaje con su momento y se abre para verlo como llega', async () => {
        const user = userEvent.setup();
        show(<LibraryPreviewSheet flow={cart} onClose={() => undefined} />);
        const first = await screen.findByRole('button', { name: /1 hora después · WhatsApp/ });
        const last = screen.getByRole('button', { name: /1 día después · WhatsApp o, si no se puede, correo/ });
        expect(within(last).getByText('Con el cupón del 10 %')).toBeInTheDocument();
        expect(within(first).queryByText(/Con el cupón/)).toBeNull();
        await user.click(last);
        expect(last).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByText('Si no se puede, Correo:')).toBeInTheDocument();
        // Lo que no se ve de una vez está a un toque.
        expect(screen.getByRole('button', { name: 'Ver el recorrido completo' })).toHaveAttribute('aria-expanded', 'false');
    });

    it('el descuento se cambia ahí mismo y con ese se activa', async () => {
        const user = userEvent.setup();
        show(<LibraryPreviewSheet flow={cart} onClose={() => undefined} />);
        const percent = await screen.findByLabelText('Porcentaje de descuento');
        expect(percent).toHaveValue(10);
        await user.clear(percent);
        await user.type(percent, '150');
        expect(screen.getByRole('alert')).toHaveTextContent('Escribe un número entero entre 1 y 100.');
        await user.click(screen.getByRole('button', { name: 'Activar' }));
        expect(api.post).not.toHaveBeenCalled();

        await user.clear(percent);
        await user.type(percent, '20');
        expect(await screen.findByText(/ahora tiene 20%/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Activar' }));
        expect(api.post).toHaveBeenCalledWith('/api/w/ws_1/flows/library/abandoned_cart', { activate: true, discount: 20 });
    });

    it('se puede quitar: los mensajes del cupón dejan de estar en la lista', async () => {
        const user = userEvent.setup();
        show(<LibraryPreviewSheet flow={cart} onClose={() => undefined} />);
        await user.click(await screen.findByRole('switch', { name: 'Dar un cupón de descuento' }));
        await waitFor(() => expect(screen.queryByText(/ahora tiene/)).toBeNull());
        expect(screen.getByText('Sin el cupón no salen los mensajes que lo anuncian.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Personalizar' }));
        expect(api.post).toHaveBeenCalledWith('/api/w/ws_1/flows/library/abandoned_cart', { activate: false, discount: 0 });
    });

    it('sin tocar nada se crea con el de la biblioteca', async () => {
        const user = userEvent.setup();
        show(<LibraryPreviewSheet flow={cart} onClose={() => undefined} />);
        await screen.findByLabelText('Porcentaje de descuento');
        await user.click(screen.getByRole('button', { name: 'Activar' }));
        expect(api.post).toHaveBeenCalledWith('/api/w/ws_1/flows/library/abandoned_cart', { activate: true });
    });

    it('avisa si Meta la revisa primero y si falta la tienda que crea los cupones', async () => {
        answer = (d) => ({ ...preview(d), needs_approval: true, coupons_available: false });
        show(<LibraryPreviewSheet flow={cart} onClose={() => undefined} />);
        expect(await screen.findByText(/Meta revisa estos mensajes antes del primer envío/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Conectar la tienda' })).toHaveAttribute('href', '/w/ws_1/sitios');
    });

    it('quien no administra el marketing la ve, sin botones para crearla', async () => {
        show(<LibraryPreviewSheet flow={cart} onClose={() => undefined} />, ['viewDashboards']);
        expect(await screen.findByText('Un cupón del 10 %')).toBeInTheDocument();
        expect(screen.queryByLabelText('Porcentaje de descuento')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Activar' })).toBeNull();
    });
});
