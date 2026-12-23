import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ContactPanel } from './ContactPanel';
import type { ContactPanelData } from './types';

/* El panel de la persona (0.84.0): solo lo que hay, cada dato una vez y sin cajas vacías. */

const workspace = {
    id: 'ws_1', name: 'Pinturas Andinas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'viewAllContacts'], capabilities: { store: true, services: false }, modules: ['inbox'],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

function panel(extra: Partial<Omit<ContactPanelData, 'contact'>> = {}, contact: Partial<ContactPanelData['contact']> = {}): ContactPanelData {
    return {
        contact: { id: 'cnt_1', name: 'Camila Ríos', phone: '+57 300 *** 4567', city: 'Pereira', lifecycle_stage: 'customer', orders_count: 3, revenue_total: '450000', rfm_segment: null, points: 0, tier: null, wallet: '0', ...contact },
        orders: [], cart: null, segments: [], last_product_viewed: null, origin: { ad: false, source: null, first_source: null }, lead: null, lead_offer: false, ai_memory: null,
        ...extra,
    };
}

function serve(data: ContactPanelData, highlights: unknown[] = []) {
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.endsWith('/panel')
                ? data
                : path.endsWith('/highlights')
                  ? { kind: 'store', items: highlights }
                  : path.endsWith('/contact-suggestions') || path.endsWith('/boards')
                    ? { data: [] }
                    : { data: null, lines: [], source: 'fallback', generated_at: null, kind: 'store' },
        ),
    );
}

function mount(node: ReactNode = <ContactPanel id="cnv_1" />) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el panel de la persona', () => {
    it('lleva a su perfil completo y no pinta apartados vacíos', async () => {
        serve(panel());
        mount();
        expect(await screen.findByRole('link', { name: 'Ver perfil completo' })).toHaveAttribute('href', '/w/ws_1/contactos/cnt_1');
        for (const empty of ['Carrito', 'Últimos pedidos', 'Último producto visto', 'Grupos', 'Paquetes']) {
            expect(screen.queryByRole('heading', { name: empty })).toBeNull();
        }
        expect(screen.queryByText(/Saldo a favor/)).toBeNull();
    });

    it('con saldo a favor lo dice arriba, junto a la persona', async () => {
        serve(panel({}, { wallet: '25000' }));
        mount();
        expect(await screen.findByText(/Saldo a favor: \$\s?25\.000/)).toBeInTheDocument();
    });

    it('dice cuánto ha comprado si los destacados no lo dicen', async () => {
        serve(panel());
        mount();
        expect(await screen.findByText(/^\$\s?450\.000$/)).toBeInTheDocument();
    });

    it('y no lo repite cuando los destacados ya lo dicen', async () => {
        serve(panel(), [{ key: 'value', value: { amount: '450000', orders: 3 } }]);
        mount();
        await screen.findByRole('link', { name: 'Ver perfil completo' });
        await waitFor(() => expect(screen.getByRole('heading', { name: 'Destacados' })).toBeInTheDocument());
        await waitFor(() => expect(screen.getAllByText(/450\.000/)).toHaveLength(1));
    });

    it('en una tienda, cada dato va una vez: el grupo por sus compras junto al nombre y lo que falta en el sitio al final', async () => {
        const blocked = { cancel: 'plugin_old', address: 'plugin_old' } as const;
        const order = (id: string, number: string) => ({ id, number, status: 'processing', total: '90000', currency: 'COP', created_at: null, can_pay: false, can_confirm: false, confirm_blocked: null, shipment: null, actions: blocked });
        serve(
            panel(
                {
                    segments: ['Campeones', 'Nunca usan cupón'],
                    last_product_viewed: { name: 'Vinilo blanco', at: new Date(Date.now() - 3 * 86_400_000).toISOString() },
                    orders: [order('ord_1', '101'), order('ord_2', '102')],
                } as Partial<Omit<ContactPanelData, 'contact'>>,
                { rfm_segment: 'champions' },
            ),
        );
        mount();
        expect(await screen.findByText('#101')).toBeTruthy();
        expect(screen.getAllByText('Campeones')).toHaveLength(1);
        expect(screen.getByText('Nunca usan cupón')).toBeTruthy();
        expect(screen.getByText(/hace 3 días/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Cancelar' })).toBeNull();
        expect(screen.getAllByText(/actualiza el plugin de tu sitio/)).toHaveLength(1);
    });
});
