import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChannelsStep } from './steps/ChannelsStep';
import type { Onboarding } from './types';

/* Para qué conecta sus canales, según lo que su web sí puede (0.95.0): sin los pedidos no se prometen carritos ni segundas compras. */

vi.mock('@/lib/api', async (original) => ({ ...(await original<object>()), api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));

const state = { business_type: 'store', steps: [{ key: 'channels', done: false, channels: { whatsapp: null, email: null } }], recommended: [], timeline: [] } as unknown as Onboarding;

function show(orders: boolean | null) {
    const workspace = {
        id: 'ws_1', name: 'Tienda', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', business_type: 'store', abilities: ['manageWorkspace'],
        capabilities: { store: true, services: false, can: orders === false ? ['widgets', 'visits'] : null, orders },
    } as unknown as Workspace;
    const { container } = render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: {} } as never}>
                    <TooltipProvider>
                        <ChannelsStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} busy={false} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return container;
}

beforeEach(() => {
    void i18n.changeLanguage('es-CO');
    vi.mocked(api.get).mockResolvedValue({ data: [], meta: { embedded_signup: { configured: false } } });
});

afterEach(cleanup);

describe('para qué conecta sus canales', () => {
    it('una tienda que manda sus pedidos recupera carritos', () => {
        expect(show(true)).toHaveTextContent('Recupera carritos y cobra pagos pendientes');
    });

    it('una tienda que vende en el chat no ve carritos ni pedidos', () => {
        const page = show(false);
        expect(page.textContent).not.toMatch(/carrito|segunda compra|pagos pendientes/i);
        expect(screen.getByText('Cobra con un enlace de pago dentro del chat.')).toBeInTheDocument();
    });
});
