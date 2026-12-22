import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ProgramTab } from './ProgramTab';
import type { Program } from './types';

/* Invitar a referir en la página de gracias (0.34.0, W7): el texto como burbuja de WhatsApp, la casilla y el aviso del plugin. */

const workspace = {
    id: 'ws_1', name: 'Moda Andina', slug: 'andina', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'manageMarketing'], requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const program = (over: Partial<Program> = {}): Program => ({
    exists: true,
    id: 'rp_1',
    status: 'active',
    friend_reward: { kind: 'percent', amount: '10.00', expires_days: 30, minimum_amount: null },
    referrer_reward: { type: 'wallet', amount: '20000.00' },
    rules: { min_order: null, monthly_limit: 10, return_days: 15, qualify_on: 'completed', review_suspicious: true, signal_window_days: 30, invite_on_thanks: true },
    share_text: 'Te regalo {regalo} en {tienda}: {enlace}',
    default_share_text: '¡Hola! Te regalo {regalo} en tu primera compra en {tienda}. Entra aquí: {enlace}',
    labels: { friend_reward: '10% en su primera compra', referrer_reward: '$ 20.000 de saldo a favor', share_preview: '', example_link: 'https://tienda.co/?ref=ANA7K2' },
    loyalty_active: false,
    currency: 'COP',
    plugin: { version: '0.1.12', old_sites: [{ id: 'st_1', name: 'tienda.co', plugin_version: '0.1.11' }] },
    ...over,
} as Program);

let bodies: Record<string, unknown>[] = [];
let current: Program;

beforeEach(() => {
    bodies = [];
    current = program();
    vi.stubGlobal(
        'fetch',
        vi.fn((_input: RequestInfo | URL, init?: RequestInit) => {
            if (typeof init?.body === 'string') bodies.push(JSON.parse(init.body) as Record<string, unknown>);
            return Promise.resolve(new Response(JSON.stringify(current), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <ProgramTab />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('Invitar a referir en la página de gracias', () => {
    it('muestra el texto como burbuja de WhatsApp, avisa del plugin y guarda la casilla', async () => {
        const user = userEvent.setup();
        show();
        const bubble = await screen.findByTestId('share-bubble');
        expect(bubble.textContent).toContain('Te regalo 10% en Moda Andina: https://tienda.co/?ref=ANA7K2');
        expect(screen.getByText(/Actualízalo en: tienda\.co/)).toBeTruthy();
        const box = screen.getByRole('checkbox', { name: /Invitar a referir en la página de gracias/ });
        expect((box as HTMLInputElement).checked).toBe(true);
        await user.click(box);
        expect(screen.queryByText(/Actualízalo en/)).toBeNull();
        await user.click(screen.getByRole('button', { name: /Guardar/ }));
        await waitFor(() => expect(bodies).toHaveLength(1));
        expect((bodies[0]?.['rules'] as Record<string, unknown>)['invite_on_thanks']).toBe(false);
    });

    it('muestra en vivo la oferta, la tarjeta de «Mis recompensas» y la invitación después de comprar (0.61.0)', async () => {
        const user = userEvent.setup();
        show();
        await screen.findByTestId('share-bubble');
        expect(screen.getByText(/Tu amigo recibe 10% en su primera compra y tú ganas \$\s?20\.000 de saldo a favor\./)).toBeTruthy();
        await user.click(screen.getByRole('radio', { name: 'Valor fijo' }));
        await user.clear(screen.getByLabelText('Valor en COP', { selector: '#rp-friend-amount' }));
        await user.type(screen.getByLabelText('Valor en COP', { selector: '#rp-friend-amount' }), '15000');
        await user.click(screen.getByRole('radio', { name: 'Mis recompensas' }));
        const card = screen.getByTestId('referral-preview');
        expect(card.textContent).toContain('Invita a tus amigos');
        expect(card.textContent).toMatch(/Tu amigo recibe \$\s?15\.000 en su primera compra/);
        await user.click(screen.getByRole('radio', { name: 'Después de comprar' }));
        expect(screen.getByTestId('referral-preview').textContent).toContain('¿Le cuentas a un amigo?');
        // Sin la invitación de la página de gracias, esa vista ya no se ofrece.
        await user.click(screen.getByRole('checkbox', { name: /Invitar a referir en la página de gracias/ }));
        expect(screen.queryByRole('radio', { name: 'Después de comprar' })).toBeNull();
    });

    it('avisa si la tienda casi nunca completa sus pedidos, y no si cuenta desde el pago (0.78.0)', async () => {
        const user = userEvent.setup();
        current = program({ rarely_completes: true });
        show();
        await screen.findByTestId('share-bubble');
        expect(screen.getByText(/llegan 45 días después del pago/)).toBeTruthy();
        await user.selectOptions(screen.getByLabelText('Cuenta desde que el pedido'), 'paid');
        expect(screen.queryByText(/días después del pago\. Marca/)).toBeNull();
    });

    it('sin sitios con un plugin anterior no avisa', async () => {
        current = program({ plugin: { version: '0.1.12', old_sites: [] } });
        show();
        await screen.findByTestId('share-bubble');
        expect(screen.queryByText(/Actualízalo en/)).toBeNull();
    });
});
