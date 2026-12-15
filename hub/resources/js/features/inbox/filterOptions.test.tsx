import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ConversationListQuery, ListFilters } from './api';
import { filterChoices, INTENT_OPTIONS, offeredViews, showChannelFilter } from './calm';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { INBOX_CHANNELS } from './lib';
import type { ConversationList, FilterAvailability } from './types';

/* Los filtros de la lista solo con lo que existe en el negocio (0.59.2): canales conectados, intenciones que hay, la nota
 * si hay chats calificados y las vistas «Con IA» y «No son clientes»; lo que está elegido siempre queda a la vista. */

const workspace = {
    id: 'ws_1',
    name: 'Imagina La WEB',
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
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const only: FilterAvailability = { channels: ['whatsapp'], intents: [], quality: false, ai: false, personal: false };

function list(available?: FilterAvailability): ConversationListQuery {
    const data: ConversationList = { data: [], next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0 }, accounts: [], ai_agents: [], available };
    return { data, isPending: false, isError: false, error: null, refetch: () => undefined };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const pane = (filters: ListFilters, available?: FilterAvailability) => (
    <ConversationListPane selected={undefined} onSelect={() => undefined} list={list(available)} filters={filters} onFiltersChange={() => undefined} />
);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('qué opciones se ofrecen', () => {
    it('solo las que existen, más la elegida; sin el dato del hub, todas', () => {
        expect(filterChoices(INBOX_CHANNELS, ['instagram', 'whatsapp'], '')).toEqual(['whatsapp', 'instagram']);
        // Un canal que se desconectó y sigue elegido no desaparece (se puede quitar).
        expect(filterChoices(INBOX_CHANNELS, ['whatsapp'], 'messenger')).toEqual(['whatsapp', 'messenger']);
        expect(filterChoices(INBOX_CHANNELS, undefined, '')).toEqual([...INBOX_CHANNELS]);
        expect(filterChoices(INTENT_OPTIONS, [], '')).toEqual([]);
        expect(showChannelFilter(['whatsapp'], '')).toBe(false);
        expect(showChannelFilter(['whatsapp'], 'whatsapp')).toBe(true);
        expect(showChannelFilter(['whatsapp', 'web'], '')).toBe(true);
    });

    it('«Con IA» y «No son clientes» solo si traen algo o están puestas', () => {
        const views = ['unassigned', 'ai', 'personal'] as const;
        expect(offeredViews(views, only, 'all')).toEqual(['unassigned']);
        expect(offeredViews(views, only, 'personal')).toEqual(['unassigned', 'personal']);
        expect(offeredViews(views, { ...only, ai: true, personal: true }, 'all')).toEqual(['unassigned', 'ai', 'personal']);
        expect(offeredViews(views, undefined, 'all')).toEqual(['unassigned', 'ai', 'personal']);
    });
});

describe('la lista', () => {
    it('con solo WhatsApp y nada clasificado no muestra canal, intención ni nota, ni las vistas vacías', () => {
        render(wrap(pane(DEFAULT_FILTERS, only)));
        expect(screen.queryByRole('combobox', { name: 'Canal' })).not.toBeInTheDocument();
        expect(screen.queryByRole('combobox', { name: 'Intención' })).not.toBeInTheDocument();
        expect(screen.queryByRole('combobox', { name: 'Nota' })).not.toBeInTheDocument();
        expect(screen.getByRole('combobox', { name: 'Estado' })).toBeInTheDocument();
    });

    it('con dos canales y chats clasificados ofrece solo esos', () => {
        render(wrap(pane(DEFAULT_FILTERS, { channels: ['whatsapp', 'messenger'], intents: ['purchase'], quality: true, ai: true, personal: false })));
        const channel = screen.getByRole('combobox', { name: 'Canal' });
        expect(within(channel).getAllByRole('option').map((o) => o.textContent)).toEqual(['Todos los canales', 'WhatsApp', 'Messenger']);
        const intent = screen.getByRole('combobox', { name: 'Intención' });
        expect(within(intent).getAllByRole('option')).toHaveLength(2);
        expect(screen.getByRole('combobox', { name: 'Nota' })).toBeInTheDocument();
    });

    it('un filtro puesto sigue a la vista aunque ya no exista', () => {
        render(wrap(pane({ ...DEFAULT_FILTERS, channel: 'instagram', intent: 'complaint', quality: 'low' }, only)));
        expect(within(screen.getByRole('combobox', { name: 'Canal' })).getAllByRole('option').map((o) => o.getAttribute('value'))).toEqual(['', 'whatsapp', 'instagram']);
        expect(screen.getByRole('combobox', { name: 'Intención' })).toHaveValue('complaint');
        expect(screen.getByRole('combobox', { name: 'Nota' })).toHaveValue('low');
    });
});
