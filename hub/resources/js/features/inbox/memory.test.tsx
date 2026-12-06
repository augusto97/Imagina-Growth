import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ContactPanel } from './ContactPanel';
import type { AiMemory, ContactPanelData } from './types';

/* «Lo que recuerda la IA» (0.12.0): lo que el agente anotó de la persona, en el perfil del chat, y cómo se olvida. */

const workspace = {
    id: 'ws_1',
    name: 'Imagina La Web',
    slug: 'imagina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: false, services: true },
    business_type: 'services',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function panel(memory: AiMemory | null): ContactPanelData {
    return {
        contact: {
            id: 'cnt_1',
            name: 'Laura Gómez',
            phone: '+57 300 *** 4567',
            city: 'Manizales',
            lifecycle_stage: 'lead',
            orders_count: 0,
            revenue_total: '0',
            rfm_segment: null,
            points: 0,
            tier: null,
            wallet: '0',
        },
        orders: [],
        cart: null,
        segments: [],
        last_product_viewed: null,
        origin: { ad: false, source: null, first_source: null },
        lead: null,
        ai_memory: memory,
    };
}

const memory: AiMemory = {
    facts: ['Quiere una página informativa.', 'Quiere recibir pedidos por WhatsApp.', 'Empieza desde cero, sin página.'],
    pending: 'Le iba a mandar los planes con precios.',
    updated_at: '2026-12-04T15:00:00Z',
};

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

// El perfil del chat también pide los destacados y los datos propuestos (0.19.0): cada ruta responde lo suyo.
function answer(data: unknown) {
    return (path: string) =>
        Promise.resolve(
            path.endsWith('/panel')
                ? data
                : path.endsWith('/contact-suggestions')
                  ? { data: [] }
                  : path.endsWith('/highlights')
                    ? { kind: 'store', items: [] }
                    : { lines: [], source: 'fallback', generated_at: null, kind: 'store' },
        );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo que recuerda la IA en el perfil del chat', () => {
    it('muestra lo que anotó y lo que quedó pendiente, y olvida un dato', async () => {
        vi.spyOn(api, 'get').mockImplementation(answer(panel(memory)));
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ ai_memory: { ...memory, facts: memory.facts.slice(1) } });
        const user = userEvent.setup();
        render(wrap(<ContactPanel id="cnv_1" />));

        const title = await screen.findByRole('heading', { name: 'Lo que recuerda la IA' });
        const box = title.closest('section') as HTMLElement;
        expect(within(box).getByText('Quiere recibir pedidos por WhatsApp.')).toBeTruthy();
        expect(within(box).getByText('Le iba a mandar los planes con precios.')).toBeTruthy();

        await user.click(within(box).getByRole('button', { name: 'Olvidar «Quiere una página informativa.»' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-memory?index=0'));
        await waitFor(() => expect(useToasts.getState().toasts.map((t) => t.title)).toContain('La IA lo olvidó.'));
    });

    it('olvidar todo pide confirmación antes', async () => {
        vi.spyOn(api, 'get').mockImplementation(answer(panel(memory)));
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ ai_memory: null });
        const user = userEvent.setup();
        render(wrap(<ContactPanel id="cnv_1" />));

        await user.click(await screen.findByRole('button', { name: 'Olvidar todo' }));
        expect(del).not.toHaveBeenCalled();
        const dialog = await screen.findByRole('alertdialog');
        expect(within(dialog).getByText('¿Olvidar todo lo que recuerda de esta persona?')).toBeTruthy();
        await user.click(within(dialog).getByRole('button', { name: 'Olvidar todo' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-memory'));
    });

    it('sin nada que recordar, no aparece', async () => {
        vi.spyOn(api, 'get').mockImplementation(answer(panel(null)));
        render(wrap(<ContactPanel id="cnv_1" />));

        expect(await screen.findByText('Laura Gómez')).toBeTruthy();
        expect(screen.queryByRole('heading', { name: 'Lo que recuerda la IA' })).toBeNull();
    });
});
