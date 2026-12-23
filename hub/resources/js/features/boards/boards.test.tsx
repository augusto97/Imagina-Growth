import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { PHONE_QUERY } from '@/hooks/useMedia';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { eventLine } from '@/features/inbox/lib';
import type { ChatEvent } from '@/features/inbox/types';
import { BOARD_POLL_MS } from './api';
import { BoardEditor } from './BoardEditor';
import { BoardsPage } from './BoardsPage';
import { ChatBoards } from './ChatBoards';
import {
    addColumn,
    chatBoardRows,
    draftBody,
    draftFrom,
    draftProblem,
    dropIndex,
    filterCards,
    moveCard,
    moveColumn,
    newDraft,
    removeColumn,
    removedWithPeople,
    setColumn,
    templateDraft,
    templateOrder,
} from './logic';
import type { BoardCard, BoardDetail, BoardSummary, ChatBoard } from './types';

/* Tableros con columnas propias (0.43.0, modulos.md M11): el editor, el tablero y el desplegable del chat. */

const card = (id: string, name: string | null, chat = true): BoardCard => ({
    id,
    contact: { id: `ct_${id}`, name, phone: name === null ? '+57 300 *** **12' : null },
    chat: chat ? { id: `cnv_${id}`, channel: 'whatsapp', status: 'open', last_message_at: null, awaiting: id === 'a', unread: 0, assignee: 'Camilo' } : null,
    moved_at: null,
    moved_by: null,
});

const porContactar = { key: 'porcontactar', label: 'Por contactar', color: 'blue', count: 2 } as const;
const precios = { key: 'precios', label: 'Le envié precios', color: 'yellow', count: 1 } as const;
const pago = { key: 'pago', label: 'Pagó', color: 'green', count: 0 } as const;

const summary: BoardSummary = { id: 'brd_1', name: 'Seguimiento', shared: true, mine: true, can_edit: true, total: 3, columns: [porContactar, precios, pago] };

const firstCards = [card('a', 'Ana Gómez'), card('b', 'Luis')];

const detail: BoardDetail = {
    ...summary,
    columns: [
        { ...porContactar, cards: firstCards },
        { ...precios, cards: [card('c', null, false)] },
        { ...pago, cards: [] },
    ],
};

describe('el editor de columnas', () => {
    it('un tablero nuevo trae columnas sugeridas y se arma a gusto', () => {
        let d = newDraft(['Por contactar', 'En conversación', 'Cerrado']);
        expect(d.columns.map((c) => c.label)).toEqual(['Por contactar', 'En conversación', 'Cerrado']);
        expect(d.columns.every((c) => c.key === null)).toBe(true);
        d = moveColumn(d, 2, -1);
        expect(d.columns.map((c) => c.label)).toEqual(['Por contactar', 'Cerrado', 'En conversación']);
        expect(moveColumn(d, 0, -1)).toBe(d);
        d = setColumn(addColumn(d), 3, { label: 'Pagó' });
        expect(d.columns[3]?.color).not.toBe('gray');
        d = removeColumn(d, 0);
        expect(d.columns.map((c) => c.label)).toEqual(['Cerrado', 'En conversación', 'Pagó']);
    });

    it('avisa lo mismo que el servidor: nombre, columnas vacías, repetidas sin importar tildes y el tope', () => {
        const d = { ...newDraft(['Uno', 'Dos']), name: 'Ventas' };
        expect(draftProblem(d, null)).toBeNull();
        expect(draftProblem({ ...d, name: '  ' }, null)).toBe('name');
        expect(draftProblem(setColumn(d, 1, { label: '   ' }), null)).toBe('empty_label');
        expect(draftProblem(setColumn(setColumn(d, 0, { label: 'Cotización' }), 1, { label: 'cotizacion ' }), null)).toBe('duplicate');
        expect(draftProblem({ ...d, columns: [] }, null)).toBe('no_columns');
        expect(draftProblem(d, null, { boards: 50, columns: 1, label: 40, name: 60, cards: 2000 })).toBe('too_many');
        expect(draftProblem(setColumn(d, 0, { label: 'x'.repeat(41) }), null)).toBe('long_label');
    });

    it('quitar una columna con personas pide a cuál pasan, y solo eso viaja en move_to', () => {
        let d = { ...draftFrom(summary), name: 'Seguimiento' };
        d = removeColumn(d, 0);
        expect(removedWithPeople(summary, d).map((c) => c.key)).toEqual(['porcontactar']);
        expect(draftProblem(d, summary)).toBe('move_to');
        d = { ...d, moveTo: { porcontactar: 'pago' } };
        expect(draftProblem(d, summary)).toBeNull();
        // Una columna vacía se quita sin preguntar.
        const sinPago = removeColumn(draftFrom(summary), 2);
        expect(removedWithPeople(summary, sinPago)).toEqual([]);
        expect(draftBody(d, summary)).toEqual({
            name: 'Seguimiento',
            shared: true,
            columns: [
                { key: 'precios', label: 'Le envié precios', color: 'yellow' },
                { key: 'pago', label: 'Pagó', color: 'green' },
            ],
            move_to: { porcontactar: 'pago' },
        });
        // Si la columna destino también se quita, se olvida a dónde iban.
        expect(removeColumn(d, 1).moveTo).toEqual({});
    });
});

describe('las plantillas del primer tablero (0.61.0)', () => {
    it('ordena según el negocio y arma el tablero con sus colores', () => {
        expect(templateOrder(true, false)[0]).toBe('sales');
        expect(templateOrder(false, true)[0]).toBe('appointments');
        expect(templateOrder(true, true)).toHaveLength(4);
        const d = templateDraft('sales', 'Ventas', ['Por contactar', 'Le envié precios', 'Esperando pago', 'Pagó']);
        expect(d.name).toBe('Ventas');
        expect(d.columns.map((c) => c.color)).toEqual(['blue', 'yellow', 'orange', 'green']);
        expect(d.columns.every((c) => c.key === null)).toBe(true);
        expect(draftProblem(d, null)).toBeNull();
    });
});

describe('el orden de las tarjetas', () => {
    const cards = firstCards;

    it('la posición se cuenta sin la tarjeta que se mueve, como en el servidor', () => {
        expect(dropIndex(cards, 'b', 'a', true)).toBe(0);
        expect(dropIndex(cards, 'a', null, true)).toBe(1);
        expect(dropIndex(cards, 'a', 'b', true)).toBeNull();
        expect(dropIndex(cards, 'a', 'a', true)).toBeNull();
        expect(dropIndex(cards, 'c', 'b', false)).toBe(1);
        expect(dropIndex([], 'c', null, false)).toBe(0);
    });

    it('mover cambia los conteos y la búsqueda no distingue tildes', () => {
        const moved = moveCard(detail.columns, 'a', 'pago', 0);
        expect(moved.map((c) => [c.key, c.count, c.cards.map((x) => x.id)])).toEqual([
            ['porcontactar', 1, ['b']],
            ['precios', 1, ['c']],
            ['pago', 1, ['a']],
        ]);
        expect(filterCards(detail.columns, 'gomez')[0]?.cards.map((x) => x.id)).toEqual(['a']);
    });
});

describe('la historia del chat', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });

    const line = (data: ChatEvent['data']) => {
        const l = eventLine({ id: 1, kind: 'board', at: '2027-03-08T10:00:00Z', actor: { kind: 'user', name: 'Camilo' }, data });
        return l ? i18n.t(l.key, l.values) : null;
    };

    it('dice quién la movió y a qué columna, o que la quitó', () => {
        expect(line({ board: 'Seguimiento', column: 'Pagó' })).toBe('Camilo movió a la persona a «Pagó» en el tablero Seguimiento');
        expect(line({ board: 'Seguimiento', removed: 1 })).toBe('Camilo quitó a la persona del tablero Seguimiento');
        expect(line({})).toBeNull();
    });
});

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'agent', abilities: ['useInbox'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Camilo', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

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

const limits = { boards: 50, columns: 20, label: 40, name: 60, cards: 2000 };

describe('la pantalla de Tableros', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('sin tableros enseña cómo empezar y crea el primero con sus columnas', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [], limits, colors: [], can_manage_all: false });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...detail, id: 'brd_2', name: 'Cotizaciones' });
        render(wrap(<BoardsPage />));

        await user.click(await screen.findByRole('button', { name: 'Crear mi primer tablero' }));
        await user.type(screen.getByLabelText('Nombre del tablero'), 'Cotizaciones');
        await user.clear(screen.getByLabelText('Nombre de la columna 3'));
        await user.type(screen.getByLabelText('Nombre de la columna 3'), 'Pagó');
        await user.click(screen.getByRole('button', { name: 'Subir la columna 3' }));
        await user.click(screen.getByRole('button', { name: 'Crear tablero' }));

        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/boards');
        expect(post.mock.calls[0]?.[1]).toEqual({
            name: 'Cotizaciones',
            shared: true,
            columns: [
                { label: 'Por contactar', color: 'blue' },
                { label: 'Pagó', color: 'green' },
                { label: 'En conversación', color: 'yellow' },
            ],
        });
    });

    it('una plantilla abre el editor ya armado y crea el tablero con sus columnas', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [], limits, colors: [], can_manage_all: false });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...detail, id: 'brd_3', name: 'Ventas' });
        render(wrap(<BoardsPage />));

        expect(await screen.findByRole('list', { name: 'Columnas: Por contactar, Le envié precios, Esperando pago, Pagó' })).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Usar esta plantilla: Ventas' }));
        expect(screen.getByLabelText<HTMLInputElement>('Nombre del tablero').value).toBe('Ventas');
        await user.click(screen.getByRole('button', { name: 'Crear tablero' }));

        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[1]).toEqual({
            name: 'Ventas',
            shared: true,
            columns: [
                { label: 'Por contactar', color: 'blue' },
                { label: 'Le envié precios', color: 'yellow' },
                { label: 'Esperando pago', color: 'orange' },
                { label: 'Pagó', color: 'green' },
            ],
        });
    });

    it('muestra las columnas en su orden, abre el chat y mueve con «Mover a»', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.endsWith('/boards') ? { data: [summary], limits, colors: [], can_manage_all: false } : detail),
        );
        const put = vi.spyOn(api, 'put').mockResolvedValue({});
        render(wrap(<BoardsPage />));

        const region = await screen.findByRole('region', { name: 'Columnas de Seguimiento' });
        const columns = within(region).getAllByRole('region');
        expect(columns.map((c) => c.getAttribute('aria-label'))).toEqual(['Por contactar', 'Le envié precios', 'Pagó']);
        expect(screen.getByRole('link', { name: 'Ana Gómez' }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_a');
        // Sin chat que pueda abrir, va al perfil; sin nombre, el teléfono enmascarado.
        expect(screen.getByRole('link', { name: '+57 300 *** **12' }).getAttribute('href')).toBe('/w/ws_1/contactos/ct_c');
        expect(screen.getByText('Espera respuesta')).toBeTruthy();

        await user.click(screen.getByRole('button', { name: 'Opciones de Luis' }));
        await user.click(screen.getByRole('menuitem', { name: 'Pagó' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/boards/brd_1/cards/b', { column: 'pago' }));
    });

    describe('un tablero con muchas personas (0.84.0, C29)', () => {
        // 120 por contactar y 1 en «Le envié precios»; el hub manda solo las que se le piden.
        const people = Array.from({ length: 120 }, (_, i) => card(`p${i + 1}`, `Persona ${i + 1}`));
        const big = (url: string): BoardDetail => {
            const q = new URL(url, 'https://x.test').searchParams;
            const n = Number(q.get('more[porcontactar]') ?? q.get('top'));
            return { ...summary, total: 121, columns: [{ ...porContactar, count: 120, cards: people.slice(0, n) }, { ...precios, cards: [card('c', 'Zoila')] }, { ...pago, cards: [] }] };
        };
        let asked: string[] = [];
        beforeEach(() => {
            asked = [];
            vi.spyOn(api, 'get').mockImplementation((url: string) => {
                if (url.endsWith('/boards')) return Promise.resolve({ data: [{ ...summary, total: 121 }], limits, colors: [], can_manage_all: false });
                asked.push(new URL(url, 'https://x.test').search);
                return Promise.resolve(big(url));
            });
        });

        it('trae y pinta las primeras 50 de cada columna, con cuántas hay, y «Ver más» trae las que siguen de esa', async () => {
            const user = userEvent.setup();
            render(wrap(<BoardsPage />));
            const column = await screen.findByRole('region', { name: 'Por contactar' });
            expect(asked).toEqual(['?top=50']);
            expect(within(column).getAllByRole('link')).toHaveLength(50);
            expect(within(column).getByText('120')).toBeTruthy();
            expect(within(screen.getByRole('region', { name: 'Le envié precios' })).queryByRole('button', { name: /Ver/ })).toBeNull();

            await user.click(within(column).getByRole('button', { name: 'Ver 50 más' }));
            await waitFor(() => expect(within(column).getAllByRole('link')).toHaveLength(100));
            expect(asked.at(-1)).toBe('?top=50&more%5Bporcontactar%5D=100');
            await user.click(within(column).getByRole('button', { name: 'Ver 20 más' }));
            await waitFor(() => expect(within(column).getAllByRole('link')).toHaveLength(120));
            expect(within(column).queryByRole('button', { name: /Ver/ })).toBeNull();
        });

        it('buscar mira a todas las personas, no solo a las que se ven', async () => {
            const user = userEvent.setup();
            render(wrap(<BoardsPage />));
            await screen.findByRole('region', { name: 'Por contactar' });
            await user.type(screen.getByRole('searchbox', { name: 'Buscar en el tablero' }), 'persona 118');
            expect(await screen.findByRole('link', { name: 'Persona 118' })).toBeTruthy();
            expect(asked.at(-1)).toBe('?top=2000');
            expect(within(screen.getByRole('region', { name: 'Le envié precios' })).getByText('Nadie con ese nombre en esta columna.')).toBeTruthy();
        });

        it('soltar al final de lo que se ve la deja ahí, y se sigue viendo', async () => {
            const put = vi.spyOn(api, 'put').mockResolvedValue({});
            render(wrap(<BoardsPage />));
            const column = await screen.findByRole('region', { name: 'Por contactar' });
            const item = screen.getByRole('link', { name: 'Zoila' }).closest('li') as HTMLElement;
            const dataTransfer = { setData: vi.fn(), effectAllowed: '' };
            fireEvent.dragStart(item, { dataTransfer });
            fireEvent.dragOver(column, { dataTransfer });
            fireEvent.drop(column, { dataTransfer });
            await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/boards/brd_1/cards/c', { column: 'porcontactar', index: 50 }));
            await waitFor(() => expect(asked.at(-1)).toBe('?top=50&more%5Bporcontactar%5D=51'));
        });
    });

    it('en el celular cada columna se nombra una vez y se elige arriba', async () => {
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q === PHONE_QUERY, media: q, addEventListener: () => undefined, removeEventListener: () => undefined }));
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.endsWith('/boards') ? { data: [summary], limits, colors: [], can_manage_all: false } : detail));
        render(wrap(<BoardsPage />));
        expect(await screen.findByRole('link', { name: 'Ana Gómez' })).toBeTruthy();
        expect(screen.getAllByText('Por contactar')).toHaveLength(1);
        await user.click(screen.getByRole('button', { name: /^Pagó/ }));
        expect(screen.getByText(/Nadie en esta columna\. Agrega a alguien/)).toBeTruthy();
        vi.unstubAllGlobals();
    });

    it('lo que mueve otra persona se ve solo mientras el tablero está abierto (0.78.0)', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        try {
            let current: BoardDetail = detail;
            vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.endsWith('/boards') ? { data: [summary], limits, colors: [], can_manage_all: false } : current));
            render(wrap(<BoardsPage />));
            const paid = await screen.findByRole('region', { name: 'Pagó' });
            expect(within(paid).queryByText('Ana Gómez')).toBeNull();

            current = { ...detail, columns: moveCard(detail.columns, 'a', 'pago', 0) };
            await vi.advanceTimersByTimeAsync(BOARD_POLL_MS + 100);
            await waitFor(() => expect(within(screen.getByRole('region', { name: 'Pagó' })).getByText('Ana Gómez')).toBeTruthy());
        } finally {
            vi.useRealTimers();
        }
    });

    it('editar: quitar una columna con personas pide a cuál pasan', async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(api, 'put').mockResolvedValue({ ...detail });
        render(wrap(<BoardEditor board={summary} limits={limits} onClose={() => undefined} onSaved={() => undefined} onDeleted={() => undefined} />));

        await user.click(screen.getByRole('button', { name: 'Quitar la columna 1' }));
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(screen.getByRole('alert').textContent).toBe('Elige a qué columna pasan las personas de las columnas que quitaste.');
        expect(put).not.toHaveBeenCalled();

        await user.selectOptions(screen.getByLabelText('Las 2 personas de «Por contactar» pasan a'), 'pago');
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenCalled());
        expect(put.mock.calls[0]?.[1]).toMatchObject({ move_to: { porcontactar: 'pago' } });
    });
});

describe('el desplegable del chat', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    const boards: ChatBoard[] = [
        { id: 'brd_1', name: 'Seguimiento', columns: summary.columns.map(({ key, label, color }) => ({ key, label, color })), card: { id: 'bcd_1', column: 'precios' } },
        { id: 'brd_2', name: 'Postventa', columns: [{ key: 'llamar', label: 'Llamar', color: 'red' }], card: null },
    ];

    it('un menú por tablero: mueve de columna, agrega, quita y se puede deshacer', async () => {
        const user = userEvent.setup();
        const url = '/api/w/ws_1/inbox/conversations/cnv_9/boards/';
        vi.spyOn(api, 'get').mockResolvedValue({ data: boards });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: boards });
        render(wrap(<ChatBoards conversationId="cnv_9" />));

        const seguimiento = await screen.findByLabelText('Seguimiento');
        expect(seguimiento).toHaveTextContent('Le envié precios');
        const postventa = screen.getByLabelText('Postventa');
        expect(postventa).toHaveTextContent('Fuera del tablero');

        await user.click(seguimiento);
        // La suya marcada; quitarlo va aparte, al final.
        expect((await screen.findAllByRole('menuitemradio')).map((o) => [o.textContent, o.getAttribute('aria-checked')])).toEqual([
            ['Por contactar', 'false'],
            ['Le envié precios', 'true'],
            ['Pagó', 'false'],
            ['Quitar del tablero', 'false'],
        ]);
        await user.click(screen.getByRole('menuitemradio', { name: 'Pagó' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(`${url}brd_1`, { column: 'pago' }));
        const moved = useToasts.getState().toasts.at(-1);
        expect(moved?.title).toBe('Pasó a Pagó en Seguimiento');
        moved?.action?.onClick();
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(`${url}brd_1`, { column: 'precios' }));

        await user.click(postventa);
        await user.click(await screen.findByRole('menuitemradio', { name: 'Llamar' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(`${url}brd_2`, { column: 'llamar' }));
        await user.click(seguimiento);
        await user.click(await screen.findByRole('menuitemradio', { name: 'Quitar del tablero' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(`${url}brd_1`, { column: null }));
    });

    it('con más de tres, primero los suyos y el resto detrás de «Ver más» (0.80.0)', async () => {
        const user = userEvent.setup();
        const more = [1, 2, 3, 4].map((n): ChatBoard => ({ id: `brd_x${n}`, name: `Extra ${n}`, columns: [{ key: 'a', label: 'A', color: 'blue' }], card: n === 4 ? { id: 'bcd_4', column: 'a' } : null }));
        expect(chatBoardRows(more, false)).toMatchObject({ hidden: 1, rows: [{ name: 'Extra 4' }, { name: 'Extra 1' }, { name: 'Extra 2' }] });
        expect(chatBoardRows(boards, false)).toMatchObject({ hidden: 0, rows: [{ name: 'Seguimiento' }, { name: 'Postventa' }] });
        vi.spyOn(api, 'get').mockResolvedValue({ data: more });
        render(wrap(<ChatBoards conversationId="cnv_9" />));
        expect(await screen.findByLabelText('Extra 4')).toBeTruthy();
        expect(screen.queryByLabelText('Extra 3')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Ver 1 tablero más' }));
        expect(screen.getAllByRole('button', { name: /^Extra/ }).map((s) => s.id)).toEqual(['chat-board-brd_x1', 'chat-board-brd_x2', 'chat-board-brd_x3', 'chat-board-brd_x4']);
        await user.click(screen.getByRole('button', { name: 'Ver menos' }));
        expect(screen.queryByLabelText('Extra 3')).toBeNull();
    });

    it('sin tableros no ocupa lugar en el perfil', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        const { container } = render(wrap(<ChatBoards conversationId="cnv_9" />));
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(container.textContent).toBe('');
    });
});

