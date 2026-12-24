import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChatHeader } from './ChatPane';
import type { ConversationDetail } from './types';

/* La cabecera del chat (0.63.1): el botón del perfil está también en el celular (en la 0.59.0 se escondió y el perfil
 * quedó detrás de la foto, sin ninguna pista), el nombre también abre el perfil y «Relación, etiquetas y notas» se abre
 * desde «Más». */

const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    slug: 'envios',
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
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const c = {
    id: 'cnv_1',
    contact: { id: 'cnt_1', name: 'Claudia Rodríguez Montoya', relationship: null },
    channel: 'whatsapp',
    window_state: 'open',
    human_agent_until: null,
    status: 'open',
    assignee: null,
    labels: [],
    intent: null,
    ai_mode: 'off',
    ai_hold: null,
    handoff_reason: null,
    unread_count: 0,
    last_message_at: new Date().toISOString(),
    awaiting_since: null,
    window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
    window_open: true,
    first_response_seconds: null,
    preview: null,
    ai_agent: null,
    messages: [],
    has_more: false,
    notes: [],
} as unknown as ConversationDetail;

function renderHeader(panelOpen = false, over: Partial<ConversationDetail> = {}, ws: Workspace = workspace) {
    const onTogglePanel = vi.fn();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(['me'], me);
    const wrap = (node: ReactNode) => (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
    render(wrap(<ChatHeader c={{ ...c, ...over }} onBack={vi.fn()} onTogglePanel={onTogglePanel} panelOpen={panelOpen} onOpenPrefs={vi.fn()} />));
    return onTogglePanel;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('la cabecera del chat', () => {
    it('muestra el botón del perfil en cualquier pantalla, también en el celular', async () => {
        const toggle = renderHeader();
        // La foto también abre el perfil (sin entrar en el orden del teclado); el botón es el que se ve y se enfoca.
        const buttons = screen.getAllByRole('button', { name: 'Ver perfil' });
        expect(buttons).toHaveLength(2);
        const [photo, button] = buttons as [HTMLElement, HTMLElement];
        expect(photo).toHaveAttribute('tabindex', '-1');
        // Ninguna clase lo esconde por tamaño de pantalla (antes llevaba `igr:max-md:hidden`).
        expect(button.className).not.toMatch(/(max-|md:|sm:|lg:|^| igr:)hidden/);
        expect(button).toHaveAttribute('aria-pressed', 'false');
        await userEvent.click(button);
        expect(toggle).toHaveBeenCalledTimes(1);
    });

    it('con el perfil abierto, el botón dice «Ocultar el perfil» y está presionado', () => {
        renderHeader(true);
        expect(screen.getAllByRole('button', { name: 'Ocultar el perfil' })[1]).toHaveAttribute('aria-pressed', 'true');
    });

    it('al asignar se ve en qué anda cada quien y cuándo vuelve, y se le puede asignar igual (0.88.0)', async () => {
        const back = new Date(Date.now() + 40 * 60_000).toISOString();
        vi.mocked(api.get).mockImplementation((path: string) =>
            Promise.resolve(
                path === '/api/me' ? me : path.endsWith('/inbox/agents')
                    ? { data: [{ id: 'usr_1', name: 'Dueño', status: 'available', back_at: null, online: true, version: 'a' }, { id: 'usr_2', name: 'Laura Gómez', status: 'lunch', back_at: back, online: false, version: 'b' }, { id: 'usr_3', name: 'Mateo Ruiz', status: 'available', back_at: null, online: false, version: 'c' }] }
                    : { data: [] },
            ),
        );
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...c, assignee: { id: 'usr_2', name: 'Laura Gómez' } });
        const user = userEvent.setup();
        renderHeader(false, {}, { ...workspace, abilities: [...workspace.abilities, 'viewAllContacts'] });
        await user.click(screen.getByRole('button', { name: /^Asignar a|^Asignado a|Sin asignar/ }));
        expect(await screen.findByRole('menuitem', { name: /Laura Gómez\s*Almuerzo, vuelve (mañana )?a las? \d/ })).toBeInTheDocument();
        expect(screen.getByRole('menuitem', { name: /Mateo Ruiz\s*Con la app cerrada/ })).toBeInTheDocument();
        await user.click(screen.getByRole('menuitem', { name: /Laura Gómez/ }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(expect.stringContaining('/conversations/cnv_1/assign'), expect.objectContaining({ user_id: 'usr_2' })));
    });

    it('tocar el nombre también abre el perfil, como en WhatsApp', async () => {
        const toggle = renderHeader();
        await userEvent.click(screen.getByRole('button', { name: 'Claudia Rodríguez Montoya' }));
        expect(toggle).toHaveBeenCalledTimes(1);
        expect(screen.getByRole('heading', { name: /Claudia Rodríguez Montoya/ })).toBeInTheDocument();
    });

    it('«Relación, etiquetas y notas» se abre y se cierra desde «Más» (en el celular va plegado)', async () => {
        const user = userEvent.setup();
        renderHeader();
        const strip = document.getElementById('chat-tools-cnv_1');
        expect(strip?.className).toMatch(/igr:max-md:hidden/);
        // Ya no hay un botón suelto en la cabecera para esto.
        expect(screen.queryByRole('button', { name: /Relación, etiquetas y notas/ })).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        const show = screen.getByRole('menuitem', { name: 'Ver relación, etiquetas y notas' });
        // Solo en el celular: en pantallas grandes la franja siempre está a la vista.
        expect(show.className).toMatch(/igr:md:hidden/);
        await user.click(show);
        expect(document.getElementById('chat-tools-cnv_1')?.className).not.toMatch(/igr:max-md:hidden/);

        await user.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        await user.click(screen.getByRole('menuitem', { name: 'Ocultar relación, etiquetas y notas' }));
        expect(document.getElementById('chat-tools-cnv_1')?.className).toMatch(/igr:max-md:hidden/);
    });

    it('en el celular el estado se cambia desde «Más», con palabras (arriba era un círculo sin texto, 0.84.0)', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ ...c, status: 'closed' });
        const user = userEvent.setup();
        renderHeader();
        await user.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        const close = screen.getByRole('menuitem', { name: 'Cerrar el chat' });
        expect(close.parentElement?.className).toMatch(/igr:md:hidden/);
        expect(screen.getByRole('menuitem', { name: 'Dejar en espera' })).toBeInTheDocument();
        // Ya está abierto: eso no se ofrece.
        expect(screen.queryByRole('menuitem', { name: 'Pasar a abiertas' })).toBeNull();
        await user.click(close);
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1', { status: 'closed' }));
    });

    it('en el computador el estado se lee sin abrir nada', () => {
        renderHeader();
        const status = screen.getByRole('button', { name: /Estado/ });
        expect(status).toHaveTextContent('Abierta');
        expect(status.className).toMatch(/igr:max-md:hidden/);
    });

    it('un chat en espera lo dice junto al canal en el celular', () => {
        renderHeader(false, { status: 'pending' });
        const said = screen.getAllByText('En espera').find((el) => el.className.includes('igr:md:hidden'));
        expect(said).toBeDefined();
    });

    it('en el celular el nombre es el título de la página', () => {
        renderHeader();
        expect(screen.getByRole('heading', { level: 2, name: /Claudia/ })).toBeInTheDocument();
        cleanup();
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('max-width: 767px'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
        renderHeader();
        expect(screen.getByRole('heading', { level: 1, name: /Claudia/ })).toBeInTheDocument();
    });
});
