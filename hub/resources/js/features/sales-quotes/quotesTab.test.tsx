import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useToasts } from '@/stores/toast';
import { cans, detail, row } from './fixtures';
import { type Call, fakeHub, show } from './harness';
import { QuoteHost } from './QuoteHost';
import { QuotesTab } from './QuotesTab';
import { LIST_STATES, type ListState, type QuoteListPage, type QuoteRow, type QuoteSum } from './types';

/* Embudo → Cotizaciones (0.92.0): cuántas esperan y por cuánto, cuánto se aceptó en el mes, los filtros y lo que se hace desde la fila. */

const sum = (count = 0, amount = '0.00', currency = 'COP'): QuoteSum => ({ count, amounts: count === 0 ? [] : [{ currency, amount }] });
const page = (data: QuoteRow[], more: Partial<QuoteListPage> & { sums?: Partial<Record<ListState, QuoteSum>> } = {}): QuoteListPage => {
    const { sums = {}, ...rest } = more;
    return { data, next_page: null, totals: { ...(Object.fromEntries(LIST_STATES.map((s) => [s, sum()])) as QuoteListPage['totals']), ...sums }, month: sum(), any: true, people: [{ id: 'usr_1', name: 'Laura Díaz' }], currency: 'COP', ...rest };
};
const waiting = (more: Partial<QuoteRow> = {}): QuoteRow =>
    row({ id: 'sqt_1', number: 1042, name: 'Pintura de la casa', title: 'Pintura de la casa', state: 'viewed', total: '3400000.00', viewed_at: '2027-01-04T12:50:00Z', sent_at: '2027-01-04T12:00:00Z', valid_until: '2027-01-05', can: cans({ remind: true }), ...more });
const list = (answer: (call: Call) => QuoteListPage, more: Record<string, (call: Call) => unknown> = {}) => fakeHub({ 'GET sales-quotes': answer, ...more });
const at = '/w/ws_1/leads?tab=cotizaciones';

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2027-01-04T13:00:00Z'), toFake: ['Date'] });
});
afterEach(() => {
    cleanup();
    useToasts.setState({ toasts: [] });
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('la lista', () => {
    it('empieza por las que esperan, con las cifras arriba y lo que sigue en cada fila', async () => {
        list(() => page([waiting()], { sums: { waiting: sum(3, '12500000.00'), expiring: sum(1, '3400000.00'), viewed: sum(2, '9000000.00'), all: sum(8, '40000000.00') }, month: { count: 2, amounts: [{ currency: 'COP', amount: '5000000.00' }, { currency: 'USD', amount: '300.00' }] } }));
        const user = userEvent.setup();
        const { router } = show(<QuotesTab />, { at });
        const figures = within(await screen.findByLabelText('Resumen de las cotizaciones'));
        expect(figures.getByText('$12.500.000')).toBeInTheDocument();
        expect(figures.getByText('3 cotizaciones')).toBeInTheDocument();
        // Dos monedas nunca se suman entre sí.
        expect(figures.getByText(/\$5\.000\.000 \+ US\$\s?300/)).toBeInTheDocument();
        expect(figures.getByText('Aceptadas en enero')).toBeInTheDocument();
        const item = within(screen.getByTestId('quotes-list')).getByRole('listitem');
        expect(item).toHaveTextContent('María López');
        expect(item).toHaveTextContent('Pintura de la casa · n.º 1042');
        expect(item).toHaveTextContent('Se vence mañana');
        await user.click(within(item).getByRole('button', { name: 'Recordársela' }));
        expect(router.state.location.search).toBe('?tab=cotizaciones&cotizacion=sqt_1&hacer=recordar');
    });

    it('cada cifra lleva a sus filas y los filtros quedan en la dirección', async () => {
        const hub = list(() => page([waiting()], { sums: { waiting: sum(3, '12500000.00'), expiring: sum(1, '3400000.00'), accepted: sum(2, '5000000.00'), all: sum(8, '40000000.00') }, people: [{ id: 'usr_1', name: 'Laura Díaz' }, { id: 'usr_2', name: 'Pedro Gil' }] }));
        const user = userEvent.setup();
        const { router } = show(<QuotesTab />, { at });
        await user.click(await screen.findByRole('link', { name: /Se vencen hoy o mañana/ }));
        await waitFor(() => expect(hub.calls.at(-1)?.query.get('state')).toBe('expiring'));
        expect(router.state.location.search).toBe('?tab=cotizaciones&estado=expiring');
        await user.click(screen.getByRole('button', { name: /^Aceptadas/ }));
        await user.selectOptions(await screen.findByLabelText('Periodo'), '90');
        await user.selectOptions(screen.getByLabelText('Quién la lleva'), 'usr_2');
        await user.type(screen.getByRole('searchbox'), 'maria');
        await waitFor(() => expect(Object.fromEntries(hub.calls.at(-1)?.query ?? [])).toEqual({ state: 'accepted', period: '90', owner: 'usr_2', q: 'maria', page: '1' }));
        await waitFor(() => expect(router.state.location.search).toBe('?tab=cotizaciones&estado=accepted&periodo=90&asesor=usr_2&buscar=maria'));
    });

    it('lo que está por hacer no se esconde por el periodo: solo se elige al mirar hacia atrás', async () => {
        list(() => page([waiting()], { sums: { waiting: sum(1, '3400000.00') } }));
        show(<QuotesTab />, { at });
        await screen.findByTestId('quotes-list');
        expect(screen.queryByLabelText('Periodo')).toBeNull();
        // Los estados sin ninguna no estorban.
        expect(screen.queryByRole('button', { name: /Retiradas/ })).toBeNull();
        // Y con una sola persona no se pregunta quién.
        expect(screen.queryByLabelText('Quién la lleva')).toBeNull();
    });

    it('trae las siguientes sin perder las de arriba', async () => {
        const hub = list((c) => (c.query.get('page') === '2' ? page([waiting({ id: 'sqt_2', contact: { id: 'ct_2', name: 'Andrés Ruiz', phone: null, can_open: true } })]) : page([waiting()], { next_page: 2 })));
        const user = userEvent.setup();
        show(<QuotesTab />, { at });
        await user.click(await screen.findByRole('button', { name: 'Ver más' }));
        expect(await screen.findByText('Andrés Ruiz')).toBeInTheDocument();
        expect(screen.getByText('María López')).toBeInTheDocument();
        expect(hub.of('GET sales-quotes')).toHaveLength(2);
        expect(screen.queryByRole('button', { name: 'Ver más' })).toBeNull();
    });

    it('si nunca ha cotizado, ofrece hacer la primera y no muestra filtros vacíos', async () => {
        list(() => page([], { any: false, people: [] }));
        const user = userEvent.setup();
        const { router } = show(<QuotesTab />, { at });
        expect(await screen.findByText('Todavía no has mandado una cotización')).toBeInTheDocument();
        expect(screen.queryByRole('searchbox')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Nueva cotización' }));
        expect(router.state.location.search).toBe('?tab=cotizaciones&cotizar=nueva');
    });
});

describe('las plantillas', () => {
    it('se usa una para alguien y se corrige; quien no la puede cambiar solo la usa', async () => {
        const mine = row({ id: 'sqt_5', is_template: true, name: 'Casa por fuera', title: 'Casa por fuera', count: 4, total: '900000.00', contact: null, conversation_id: null });
        const theirs = row({ id: 'sqt_6', is_template: true, name: 'Reja', title: 'Reja', contact: null, conversation_id: null, can: cans({ edit: false, delete: false }) });
        const hub = list(() => page([waiting()]), {
            'GET sales-quotes/templates': () => ({ data: [mine, theirs] }),
            'GET sales-quotes/sqt_5': () => ({ quote: detail({ ...mine }) }),
            'DELETE sales-quotes/sqt_5': () => ({ ok: true }),
        });
        const user = userEvent.setup();
        show(
            <>
                <QuotesTab />
                <QuoteHost />
            </>,
            { at },
        );
        await user.click(await screen.findByRole('button', { name: 'Plantillas' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Plantillas' }));
        expect(await dialog.findByText(/4 renglones · \$900\.000/)).toBeInTheDocument();
        expect(dialog.queryByRole('button', { name: 'Más opciones de «Reja»' })).toBeNull();
        await user.click(dialog.getAllByRole('button', { name: 'Usar' })[1] as HTMLElement);
        // Lo único que falta es para quién.
        const use = within(await screen.findByRole('dialog', { name: 'Cotizar con «Reja»' }));
        await user.click(use.getByRole('button', { name: 'Crear' }));
        expect(use.getByText('Elige para quién es.')).toBeInTheDocument();
        await user.click(use.getByRole('button', { name: 'Cancelar' }));
        await user.click(await screen.findByRole('button', { name: 'Más opciones de «Casa por fuera»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Cambiarla' }));
        const sheet = within(await screen.findByRole('dialog', { name: 'Plantilla de cotización' }));
        // Una plantilla no se manda: se deja lista.
        expect(sheet.getByRole('button', { name: 'Listo' })).toBeInTheDocument();
        expect(sheet.queryByRole('button', { name: 'Revisar y enviar' })).toBeNull();
        expect(hub.of('DELETE sales-quotes/sqt_5')).toHaveLength(0);
    });
});
