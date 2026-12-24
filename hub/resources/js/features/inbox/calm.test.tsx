import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { type ConversationListQuery, type ListFilters, listQuery } from './api';
import { CalmCenter } from './Calm';
import { ChatMoreMenu } from './ChatPane';
import { activeFilterCount, centerState, narrowed } from './calm';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import type { ConversationDetail, ConversationList, ConversationSummary } from './types';

/* Menos ruido en la bandeja (C8, 0.27.0): el panel sin chat elegido dice quién espera y abre el siguiente, la lista se
 * filtra por etiqueta y el número de filtros cuenta la etiqueta. */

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
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function summary(id: string, labels: string[] = []): ConversationSummary {
    return {
        id,
        contact: { id: `cnt_${id}`, name: `Cliente ${id}`, relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        status: 'open',
        assignee: null,
        labels,
        intent: null,
        ai_mode: 'off',
        ai_hold: null,
        unread_count: 0,
        last_message_at: '2026-12-10T15:00:00Z',
        awaiting_since: null,
        preview: null,
    } as unknown as ConversationSummary;
}

function list(ids: string[], counts: Partial<ConversationList['counts']> = {}, next: string | null = null): ConversationList {
    return { data: ids.map((id) => summary(id)), next_before: null, next_waiting: next, counts: { mine: 0, unassigned: 0, unread: 0, ...counts }, accounts: [], ai_agents: [] };
}

function wrap(node: ReactNode, ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

/** El celular: `useMedia(PHONE_QUERY)` lee `matchMedia`, que jsdom no trae. */
function phone() {
    vi.stubGlobal('matchMedia', (query: string) => ({
        matches: query.includes('max-width: 767px'),
        media: query,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
    }));
}

describe('el panel sin chat elegido', () => {
    it('decide qué mostrar: abriendo, quién espera, nadie espera o ningún chat todavía', () => {
        expect(centerState(list([]), DEFAULT_FILTERS, true)).toEqual({ kind: 'opening' });
        expect(centerState(undefined, DEFAULT_FILTERS, false)).toEqual({ kind: 'loading' });
        expect(centerState(list(['cnv_a'], { needs_person: 3 }, 'cnv_b'), DEFAULT_FILTERS, false)).toEqual({ kind: 'waiting', count: 3, next: 'cnv_b' });
        expect(centerState(list(['cnv_a'], { unassigned: 4 }), DEFAULT_FILTERS, false)).toEqual({ kind: 'clear', unassigned: 4 });
        // Sin chats con «Todas»: cómo llegan los mensajes; con un filtro que recorta, no.
        expect(centerState(list([]), { ...DEFAULT_FILTERS, status: 'all' }, false)).toEqual({ kind: 'empty' });
        expect(centerState(list([]), { ...DEFAULT_FILTERS, status: 'all', label: 'vip' }, false)).toEqual({ kind: 'clear', unassigned: 0 });
    });

    it('«N esperan · Atender el siguiente» abre el que lleva más esperando y lleva a la vista de los que esperan', async () => {
        const onOpen = vi.fn();
        const onView = vi.fn();
        render(wrap(<CalmCenter list={list(['cnv_a'], { needs_person: 3 }, 'cnv_old')} filters={DEFAULT_FILTERS} opening={false} onOpen={onOpen} onView={onView} />));
        expect(screen.getByText('3 esperan a una persona')).toBeInTheDocument();
        expect(screen.queryByText(/ventana de 24 h/)).not.toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Atender el siguiente' }));
        expect(onOpen).toHaveBeenCalledWith('cnv_old');
        await userEvent.click(screen.getByRole('button', { name: 'Ver todos los que esperan' }));
        expect(onView).toHaveBeenCalledWith('needs_person');
    });

    it('sin nadie esperando, ofrece ver los chats sin asignar', async () => {
        const onView = vi.fn();
        render(wrap(<CalmCenter list={list(['cnv_a'], { unassigned: 2 })} filters={DEFAULT_FILTERS} opening={false} onOpen={vi.fn()} onView={onView} />));
        expect(screen.getByText('Nadie está esperando')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Ver las 2 sin asignar' }));
        expect(onView).toHaveBeenCalledWith('unassigned');
    });
});

describe('el orden «Quién lleva más esperando»', () => {
    it('va a la API solo si no es el de siempre y cuenta en el número de filtros', () => {
        expect(listQuery({ ...DEFAULT_FILTERS, sort: 'waiting' }, 'x|cnv_1')).toBe('?status=open&sort=waiting&before=x%7Ccnv_1');
        expect(listQuery(DEFAULT_FILTERS)).toBe('?status=open');
        expect(activeFilterCount({ ...DEFAULT_FILTERS, sort: 'waiting' })).toBe(1);
        expect(narrowed({ ...DEFAULT_FILTERS, sort: 'waiting' })).toBe(false);
    });

    it('se elige en los filtros de la lista', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
        let last: ListFilters = DEFAULT_FILTERS;
        function Pane() {
            const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
            last = filters;
            const q: ConversationListQuery = { data: list(['cnv_a']), isPending: false, isError: false, error: null, refetch: () => undefined };
            return <ConversationListPane selected={undefined} onSelect={() => undefined} list={q} filters={filters} onFiltersChange={setFilters} />;
        }
        render(wrap(<Pane />));
        await userEvent.click(screen.getByRole('button', { name: 'Filtros' }));
        await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Orden' }), 'Quién lleva más esperando');
        await waitFor(() => expect(last.sort).toBe('waiting'));
        await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Orden' }), 'Lo más reciente primero');
        await waitFor(() => expect(last.sort).toBeUndefined());
    });
});

describe('el filtro por etiqueta', () => {
    it('la etiqueta cuenta como filtro y recorta la lista', () => {
        expect(activeFilterCount({ ...DEFAULT_FILTERS, label: 'vip' })).toBe(1);
        expect(narrowed({ ...DEFAULT_FILTERS, label: 'vip' })).toBe(true);
        expect(narrowed(DEFAULT_FILTERS)).toBe(false);
    });

    it('pide las etiquetas al abrir los filtros y filtra la lista por la elegida', async () => {
        const get = vi
            .spyOn(api, 'get')
            .mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : path.endsWith('/inbox/labels') ? { data: ['vip', 'mayorista'] } : { data: [] }));
        let last: ListFilters = DEFAULT_FILTERS;
        function Pane() {
            const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
            last = filters;
            const q: ConversationListQuery = { data: list(['cnv_a']), isPending: false, isError: false, error: null, refetch: () => undefined };
            return <ConversationListPane selected={undefined} onSelect={() => undefined} list={q} filters={filters} onFiltersChange={setFilters} />;
        }
        render(wrap(<Pane />));
        expect(get).not.toHaveBeenCalledWith('/api/w/ws_1/inbox/labels', expect.anything());
        await userEvent.click(screen.getByRole('button', { name: 'Filtros' }));
        const select = await screen.findByRole('combobox', { name: 'Etiqueta' });
        await userEvent.selectOptions(select, 'vip');
        await waitFor(() => expect(last.label).toBe('vip'));
        expect(screen.getByRole('button', { name: 'Filtros (1 activo)' })).toBeInTheDocument();
    });
});

describe('el menú «Más» del chat', () => {
    const c = { id: 'cnv_1', contact: { id: 'cnt_1', name: 'Laura', relationship: null } } as unknown as ConversationDetail;

    it('lleva «Convertir en procedimiento» y «Guardar como caso de prueba» para quien administra la bandeja', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ procedure: { id: 'apr_1' } });
        const onOpenPrefs = vi.fn();
        render(wrap(<ChatMoreMenu c={c} onOpenPrefs={onOpenPrefs} />));
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        const items = screen.getAllByRole('menuitem').map((i) => i.textContent);
        // «Buscar en este chat» (0.88.0) y «Recuérdame» (0.32.0, C7) van primero: son de quien atiende, no cambian nada de la IA.
        expect(items.slice(0, 3)).toEqual(['Buscar en este chatCtrlF', 'Recuérdame', 'Apariencia del chat']);
        expect(items.some((x) => x.startsWith('Convertir en procedimiento'))).toBe(true);
        expect(items.some((x) => x.startsWith('Guardar como caso de prueba'))).toBe(true);
        await userEvent.click(screen.getByRole('menuitem', { name: /Convertir en procedimiento/ }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/procedures/from-chat', { conversation: 'cnv_1' }));
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        await userEvent.click(screen.getByRole('menuitem', { name: 'Apariencia del chat' }));
        expect(onOpenPrefs).toHaveBeenCalled();
    });

    it('quien solo atiende ve «Buscar en este chat» (0.88.0), «Recuérdame», la apariencia y «Bloquear» (0.80.0), no lo que cambia a la IA', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
        const agent = { ...workspace, abilities: ['viewWorkspace', 'useInbox'] } as unknown as Workspace;
        render(wrap(<ChatMoreMenu c={c} onOpenPrefs={vi.fn()} />, agent));
        await userEvent.click(screen.getByRole('button', { name: 'Más opciones de este chat' }));
        expect(screen.getAllByRole('menuitem').map((i) => i.textContent)).toEqual(['Buscar en este chatCtrlF', 'Recuérdame', 'Apariencia del chat', 'Bloquear']);
    });
});

describe('la lista en el celular', () => {
    it('deja la búsqueda y un botón con la vista; las vistas y los filtros van en una hoja', async () => {
        phone();
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
        let last: ListFilters = DEFAULT_FILTERS;
        function Pane() {
            const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
            last = filters;
            const q: ConversationListQuery = { data: list(['cnv_a'], { needs_person: 2 }), isPending: false, isError: false, error: null, refetch: () => undefined };
            return <ConversationListPane selected={undefined} onSelect={() => undefined} list={q} filters={filters} onFiltersChange={setFilters} />;
        }
        render(wrap(<Pane />));
        // Arriba de la lista: la búsqueda y el botón; las vistas no ocupan líneas.
        expect(screen.getByRole('textbox', { name: 'Buscar por nombre, correo o celular' })).toBeInTheDocument();
        expect(screen.queryByRole('tablist')).not.toBeInTheDocument();
        const button = screen.getByRole('button', { name: 'Vista y filtros: Todas. Hay chats que esperan a una persona' });
        await userEvent.click(button);
        const sheet = await screen.findByRole('dialog', { name: 'Vista y filtros' });
        await userEvent.click(within(sheet).getByRole('button', { name: /Necesitan a una persona/ }));
        await waitFor(() => expect(last.view).toBe('needs_person'));
        await userEvent.selectOptions(within(sheet).getByRole('combobox', { name: 'Orden' }), 'Quién lleva más esperando');
        await waitFor(() => expect(last.sort).toBe('waiting'));
        await userEvent.click(within(sheet).getByRole('button', { name: 'Ver las conversaciones' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
        expect(screen.getByRole('button', { name: 'Vista y filtros: Necesitan a una persona. Filtros (1 activo)' })).toBeInTheDocument();
    });
});
