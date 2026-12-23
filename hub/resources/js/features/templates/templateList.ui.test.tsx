import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { TemplateSummary } from './api';
import { TemplatesPage } from './TemplatesPage';

/*
 * Plantillas → «Tus plantillas» (0.84.0): lo aprobado se dice con una palabra y lo que necesita atención con la frase entera; en el
 * celular, una fila con buscar y «Filtros»; y nada se queda «cargando» fuera de la pantalla.
 */

const workspace = { id: 'ws_1', name: 'Café Andino', locale: 'es-CO', timezone: 'America/Bogota', role: 'owner', abilities: ['manageMarketing', 'manageWorkspace'], modules: ['ai'], connections: { channels: ['whatsapp'] } } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as never;

const tpl = (over: Partial<TemplateSummary>): TemplateSummary => ({
    id: 'tpl_1',
    channel: 'whatsapp',
    name: 'Carrito abandonado · recordatorio por WhatsApp',
    category: 'marketing',
    subject: null,
    excerpt: 'Hola {{ contacto.nombre }}',
    preview: 'Hola {{ contacto.nombre }}',
    status: 'draft',
    library_key: 'wa_abandoned_cart_1',
    wa_template_name: 'igr_abandoned_cart_1',
    wa_status: 'APPROVED',
    wa_rejected_reason: null,
    usage: { flows: 0, campaigns: 0 },
    created_at: '2026-12-20T10:00:00Z',
    updated_at: '2026-12-20T10:00:00Z',
    ...over,
});

const rows = [
    tpl({}),
    tpl({ id: 'tpl_2', name: 'Bienvenida', wa_status: 'PENDING', usage: { flows: 2, campaigns: 0 } }),
    tpl({ id: 'tpl_3', name: 'Novedades del mes', channel: 'email', subject: 'Novedades', wa_status: null, status: 'ready', category: 'utility', library_key: null }),
];

function phone(on: boolean) {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: on && query.includes('max-width'), addEventListener: () => undefined, removeEventListener: () => undefined }));
}

function mount(path = '/w/ws_1/plantillas') {
    const router = createMemoryRouter([{ path: '/w/:workspaceId/*', element: <TemplatesPage /> }], { initialEntries: [path] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return router;
}

const item = async (name: string) => (await screen.findByRole('link', { name })).closest('li') as HTMLElement;

beforeEach(() => {
    vi.spyOn(api, 'get').mockImplementation((url: string) =>
        Promise.resolve((/\/templates(\?|$)/.test(url) ? { data: rows, meta: { whatsapp_connected: true, whatsapp_text_only: false } } : { groups: [], data: [] }) as never),
    );
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('Tus plantillas', () => {
    it('lo aprobado va en una palabra; lo que espera a Meta, con la frase entera', async () => {
        phone(false);
        mount();
        const approved = await item('Carrito abandonado · recordatorio por WhatsApp');
        expect(within(approved).getByText('Aprobada')).toBeInTheDocument();
        expect(within(approved).getByTitle('Aprobada por Meta: lista para enviar')).toBeInTheDocument();
        expect(within(approved).queryByText(/Sin usar/)).not.toBeInTheDocument();
        const waiting = await item('Bienvenida');
        expect(within(waiting).getByText('En revisión de Meta')).toBeInTheDocument();
        expect(within(waiting).getByText(/2 automatizaciones/)).toBeInTheDocument();
    });

    it('los filtros de Meta salen solo si hay algo que mirar y se combinan con el canal en una sola fila', async () => {
        phone(false);
        const user = userEvent.setup();
        const router = mount();
        const chips = await screen.findByRole('group', { name: 'Qué plantillas ver' });
        expect(within(chips).getAllByRole('button').map((b) => b.textContent)).toEqual(['Todas3', 'WhatsApp2', 'Correo1', 'En revisión1']);
        await user.click(within(chips).getByRole('button', { name: /En revisión/ }));
        expect(screen.queryByRole('link', { name: 'Novedades del mes' })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Bienvenida' })).toBeInTheDocument();
        expect(router.state.location.search).toBe('?meta=pending');
        // Sin resultados: una salida.
        await user.click(within(chips).getByRole('button', { name: /Todas/ }));
        expect(router.state.location.search).toBe('');
    });

    it('en el celular los controles son una fila: buscar y «Filtros»', async () => {
        phone(true);
        const user = userEvent.setup();
        mount();
        await item('Bienvenida');
        expect(screen.queryByRole('combobox', { name: 'Estado' })).not.toBeInTheDocument();
        expect(screen.queryByRole('radiogroup', { name: 'Ver como' })).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Filtros' }));
        const sheet = await screen.findByRole('dialog', { name: 'Filtros' });
        await user.selectOptions(within(sheet).getByRole('combobox', { name: 'Estado' }), 'archived');
        await waitFor(() => expect(vi.mocked(api.get).mock.calls.some(([url]) => url.endsWith('/templates?status=archived'))).toBe(true));
    });

    it('«Más» va al final del encabezado', async () => {
        phone(false);
        mount();
        await item('Bienvenida');
        const create = screen.getByRole('button', { name: 'Nueva plantilla' });
        const more = screen.getByRole('button', { name: 'Más acciones' });
        expect(create.compareDocumentPosition(more) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('un correo que todavía no se ve no parece que siga cargando', async () => {
        phone(false);
        vi.stubGlobal(
            'IntersectionObserver',
            class {
                observe() {}
                disconnect() {}
            },
        );
        mount();
        const email = await item('Novedades del mes');
        expect(email.querySelector('.igr-skeleton')).toBeNull();
    });
});
