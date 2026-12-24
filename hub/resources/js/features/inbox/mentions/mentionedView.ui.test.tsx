import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { type ListFilters, listQuery } from '../api';
import { chosen, withSearch } from '../calm';
import { ConversationListPane, DEFAULT_FILTERS } from '../ConversationListPane';
import type { ConversationList, ConversationSummary, FilterAvailability } from '../types';
import { chat, GUEST, NAMED } from './mentions.fixtures';

/* La vista «Te nombraron» de la lista (0.88.0, docs/diseno/equipo-en-orden.md §3). */

const workspace = {
    id: 'ws_1', name: 'Clínica Sonrisa', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'agent',
    abilities: ['viewWorkspace', 'useInbox'], capabilities: { store: false, services: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_ana', name: 'Ana Ruiz', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const row = (id: string, name: string, patch: Partial<ConversationSummary> = {}): ConversationSummary => ({ ...chat(), id, contact: { id: `cnt_${id}`, name, relationship: null }, ...patch });
const LUCIA = row('cnv_1', 'Lucía Mora', { mention: NAMED });
const MARTA = row('cnv_2', 'Marta Díaz', { mention: { ...GUEST, by: 'Laura Gómez' }, assignee: { id: 'usr_laura', name: 'Laura Gómez' } });
const available: FilterAvailability = { channels: ['whatsapp'], intents: [], quality: false, ai: false, personal: false, mentioned: true };

function list(mentioned: number, over: Partial<ConversationList> = {}): ConversationList {
    return { data: [LUCIA, MARTA], next_before: null, next_waiting: null, counts: { mine: 0, unassigned: 0, unread: 0, needs_person: 0, mentioned }, accounts: [], ai_agents: [], available, ...over };
}

const swiped = vi.fn();

function Pane({ data, from = DEFAULT_FILTERS }: { data: ConversationList; from?: ListFilters }) {
    const [filters, setFilters] = useState(from);
    return (
        <>
            <output data-testid="consulta">{listQuery(filters)}</output>
            <ConversationListPane
                selected={undefined}
                onSelect={() => undefined}
                list={{ data, isPending: false, isError: false, error: null, refetch: () => undefined }}
                filters={filters}
                onFiltersChange={setFilters}
                extras={{ onSwipe: swiped }}
            />
        </>
    );
}
/** Lo que se le pide al hub con los filtros puestos. */
const asked = () => screen.getByTestId('consulta').textContent;

function mount(data: ConversationList, from?: ListFilters) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Pane data={data} from={from} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

/** `useMedia(PHONE_QUERY)` lee `matchMedia`, que jsdom no trae. */
const phone = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
const chip = () => screen.queryByRole('button', { name: /^Te nombraron/ });
const rowOf = (name: string) => screen.getByRole('button', { name: new RegExp(name) });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    swiped.mockClear();
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : { data: [] }));
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('la vista «Te nombraron»', () => {
    it('lo dice encima de la lista mientras falte alguno por ver, y trae también los cerrados', async () => {
        mount(list(2));
        expect(chip()).toHaveTextContent('Te nombraron2');
        expect(chip()).toHaveAttribute('aria-pressed', 'false');
        await userEvent.click(rowOf('^Te nombraron'));
        expect(asked()).toBe('?view=mentioned&status=all');
        // El mismo botón, prendido y con el foco: otro toque vuelve a lo de antes.
        expect(chip()).toHaveAttribute('aria-pressed', 'true');
        expect(chip()).toHaveFocus();
        await userEvent.click(rowOf('^Te nombraron'));
        expect(asked()).toBe(listQuery(DEFAULT_FILTERS));
    });

    it('sin nada por ver no ocupa espacio, y la vista sigue en «Más»', async () => {
        mount(list(0));
        expect(chip()).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Más vistas' }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Te nombraron' }));
        expect(asked()).toBe('?view=mentioned&status=all');
        expect(chip()).toHaveAttribute('aria-pressed', 'true');
    });

    it('a quien no han nombrado nunca se le ofrece', async () => {
        for (const none of [{ ...available, mentioned: false }, undefined]) {
            mount(list(0, { available: none }));
            await userEvent.click(screen.getByRole('button', { name: 'Más vistas' }));
            expect((await screen.findAllByRole('menuitem')).map((x) => x.textContent)).not.toContain('Te nombraron');
            cleanup();
        }
    });

    it('un estado que eligió la persona se respeta, y buscar dentro de la vista no la devuelve a las abiertas', () => {
        const named = chosen(DEFAULT_FILTERS, { view: 'mentioned' });
        expect(named).toMatchObject({ status: 'all', widened: true });
        expect(withSearch(withSearch(named, 'ana'), '')).toMatchObject({ view: 'mentioned', status: 'all' });
        expect(chosen(withSearch(named, 'ana'), { view: 'all' })).toMatchObject({ q: 'ana', status: 'all' });
        expect(chosen({ ...DEFAULT_FILTERS, status: 'closed' }, { view: 'mentioned' }).status).toBe('closed');
        const open = chosen(named, { status: 'open', widened: undefined });
        expect(open).toMatchObject({ view: 'mentioned', status: 'open' });
        expect(chosen(open, { view: 'mine' }).status).toBe('open');
    });

    it('en el celular lo avisa el botón de las vistas, y la vista va en la hoja con su número', async () => {
        phone();
        mount(list(1));
        expect(chip()).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Vista y filtros: Todas. Te nombraron en 1 chat' }));
        const sheet = await screen.findByRole('dialog', { name: 'Vista y filtros' });
        // Una sola vez en la hoja: entre las vistas.
        const views = within(sheet).getByRole('group', { name: 'Vistas' });
        expect(within(sheet).getAllByRole('button', { name: /Te nombraron/ })).toHaveLength(1);
        await userEvent.click(within(views).getByRole('button', { name: /^Te nombraron ?1$/ }));
        expect(asked()).toBe('?view=mentioned&status=all');
        await userEvent.click(within(sheet).getByRole('button', { name: 'Ver las conversaciones' }));
        expect(await screen.findByRole('button', { name: 'Vista y filtros: Te nombraron' })).toBeInTheDocument();
    });
});

describe('la fila de un chat donde lo nombraron', () => {
    it('dice quién hasta que lo abre; siempre, si lo lleva otra persona o está en su vista', () => {
        const mine = row('cnv_3', 'Sara Gil', { mention: { ...NAMED, seen: true } });
        const data = { data: [LUCIA, MARTA, mine] };
        mount(list(1, data));
        expect(rowOf('Lucía Mora')).toHaveTextContent('Carlos Vélez te nombró');
        expect(rowOf('Marta Díaz')).toHaveTextContent('Laura Gómez te nombró');
        expect(rowOf('Sara Gil')).not.toHaveTextContent('te nombró');
        cleanup();
        mount(list(1, data), chosen(DEFAULT_FILTERS, { view: 'mentioned' }));
        expect(rowOf('Sara Gil')).toHaveTextContent('Carlos Vélez te nombró');
        cleanup();
        // Quien lo nombró ya no está en el equipo.
        mount(list(1, { data: [{ ...LUCIA, mention: { ...NAMED, by: null } }] }));
        expect(rowOf('Lucía Mora')).toHaveTextContent('Te nombraron');
    });

    it('los mensajes sin leer son de quien lo lleva: a él no le cuentan', () => {
        mount(list(1, { data: [{ ...LUCIA, unread_count: 2 }, { ...MARTA, unread_count: 3 }] }));
        expect(within(rowOf('Lucía Mora')).getByLabelText('2 sin leer')).toBeInTheDocument();
        expect(within(rowOf('Marta Díaz')).queryByLabelText('3 sin leer')).toBeNull();
    });

    it('no se cierra ni se asigna con el dedo si lo lleva otra persona', () => {
        const swipe = (name: string, dx: number) => {
            const el = rowOf(name);
            const at = (x: number) => ({ pointerId: 1, pointerType: 'touch', clientX: x, clientY: 0 });
            fireEvent.pointerDown(el, at(200));
            fireEvent.pointerMove(el, at(200 + dx / 2));
            fireEvent.pointerMove(el, at(200 + dx));
            fireEvent.pointerUp(el, at(200 + dx));
        };
        mount(list(1));
        swipe('Marta Díaz', 150);
        swipe('Marta Díaz', -150);
        expect(swiped).not.toHaveBeenCalled();
        swipe('Lucía Mora', 150);
        expect(swiped).toHaveBeenCalledWith(expect.objectContaining({ id: 'cnv_1' }), 'close');
    });
});
