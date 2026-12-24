import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import { useEffect, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { ConversationListQuery, ListFilters } from '../api';
import { ConversationListPane, DEFAULT_FILTERS } from '../ConversationListPane';
import type { RowExtras } from '../ListRowExtras';
import type { ConversationList, ConversationSummary } from '../types';

/* La lista de chats de mentira para las pruebas de «Varios chats a la vez» (0.88.0). */

export const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'manager',
    abilities: ['viewWorkspace', 'useInbox', 'viewAllContacts'],
    capabilities: { store: true, services: false },
} as unknown as Workspace;
export const me = { user: { id: 'usr_1', name: 'Laura', email: 'laura@imagina.co', locale: 'es-CO', is_platform_admin: false }, workspaces: [workspace], require_two_factor: false } as never;

export const names: Record<string, string> = { cnv_a: 'Ana Ruiz', cnv_b: 'Beto Díaz', cnv_c: 'Carla Paz', cnv_d: 'Dora Gil', cnv_e: 'Elías Roa' };
export const row = (id: string, over: Partial<ConversationSummary> = {}): ConversationSummary =>
    ({
        id,
        contact: { id: `cnt_${id}`, name: names[id] ?? `Cliente ${id}`, relationship: null },
        channel: 'whatsapp',
        status: 'open',
        assignee: null,
        team: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        ai_hold: null,
        unread_count: 0,
        last_message_at: '2026-12-10T15:00:00Z',
        awaiting_since: null,
        preview: null,
        ...over,
    }) as unknown as ConversationSummary;
export const five = () => ['cnv_a', 'cnv_b', 'cnv_c', 'cnv_d', 'cnv_e'].map((id) => row(id));

/** Cambia lo que trae la lista sin volver a montar nada, como un aviso en vivo. */
export const listNow: { setRows: (rows: ConversationSummary[]) => void; setFilters: (patch: Partial<ListFilters>) => void } = { setRows: () => undefined, setFilters: () => undefined };

/** `more`: las páginas que siguen; `null`, una que esa vez no llega. */
export function showList({ rows = five(), ws = workspace, selected, extras, more = [], at = '/w/ws_1/bandeja' }: { rows?: ConversationSummary[]; ws?: Workspace; selected?: string; extras?: RowExtras; more?: (ConversationSummary[] | null)[]; at?: string } = {}) {
    const onSelect = vi.fn();
    const pages = [...more];
    function Fixture() {
        const [data, setData] = useState(rows);
        const [filters, change] = useState<ListFilters>(DEFAULT_FILTERS);
        const [open, setOpen] = useState(selected);
        useEffect(() => {
            listNow.setRows = setData;
            listNow.setFilters = (patch) => change((f) => ({ ...f, ...patch }));
        }, []);
        const page = (all: ConversationSummary[]) => ({ data: all, next_before: pages.length > 0 ? 'x' : null, counts: { mine: 0, unassigned: 0, unread: 0 }, accounts: [], ai_agents: [] }) as unknown as ConversationList;
        const list: ConversationListQuery = {
            data: page(data),
            isPending: false,
            isError: false,
            error: null,
            refetch: () => undefined,
            hasNextPage: pages.length > 0,
            fetchNextPage: () => {
                const arrived = pages.shift();
                if (arrived === null) return Promise.resolve({ data: page(data), hasNextPage: true, isFetchNextPageError: true });
                const next = [...data, ...(arrived ?? [])];
                setData(next);
                return Promise.resolve({ data: page(next), hasNextPage: pages.length > 0, isFetchNextPageError: false });
            },
        };
        const select = (id: string) => {
            onSelect(id);
            setOpen(id);
        };
        const [stable] = useState(() => select);
        return <ConversationListPane selected={open} onSelect={stable} list={list} filters={filters} onFiltersChange={change} extras={extras} />;
    }
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                    <Fixture />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return onSelect;
}
