import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useToasts } from '@/stores/toast';
import { cans, detail, input, lineData } from './fixtures';
import { type Call, fakeHub, refuse, show } from './harness';
import { QuoteHost } from './QuoteHost';
import type { QuoteDetail, QuoteMoneyNow, SendRoute } from './types';

/* Lo que se hace con una cotización que ya se mandó (0.92.0): desde la franja, cada cosa abre solo su diálogo. */

const due = (more: Partial<QuoteMoneyNow> = {}): QuoteMoneyNow => ({ paid: '0.00', left: '2000000.00', kind: 'deposit', next: '600000.00', processing: false, paid_at: null, link: null, blocked: null, ...more });
const sent = (more: Partial<QuoteDetail> = {}): QuoteDetail =>
    detail({
        title: 'Cocina', name: 'Cocina', number: 1042, state: 'viewed', total: '2000000.00', sent_at: '2027-01-04T12:00:00Z', valid_until: '2027-01-19', url: 'https://ejemplo.test/ct/abc', money: due(),
        can: cans({ remind: true, charge: true, pay: true, accept: true, decline: true, renew: true, cancel: true, delete: false }), ...more,
    });
const link = { id: 'pyl_1', url: 'https://pagos.test/1', amount: '600000.00', currency: 'COP', status: 'pending' };
const said = () => useToasts.getState().toasts.map((t) => [t.title, t.description]);

function open(task: string, quote: QuoteDetail, answers: Record<string, (call: Call) => unknown> = {}) {
    const hub = fakeHub({ 'GET sales-quotes/sqt_1': () => ({ quote }), ...answers });
    show(<QuoteHost />, { at: `/w/ws_1/bandeja/cnv_1?cotizacion=sqt_1${task === '' ? '' : `&hacer=${task}`}` });
    return hub;
}
const only = async (name: string) => {
    const dialog = await screen.findByRole('dialog', { name });
    expect(screen.getAllByRole('dialog')).toHaveLength(1);
    return within(dialog);
};
const closed = () => waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

afterEach(() => {
    cleanup();
    useToasts.setState({ toasts: [] });
    vi.restoreAllMocks();
});

describe('recordársela', () => {
    it('el mensaje ya está escrito, se puede cambiar y sale por el chat', async () => {
        const route: SendRoute = { ways: [{ key: 'chat', via: 'chat', channel: 'whatsapp', to: '300 111 2233', account: 'Ventas', button: true, editable: true, text: 'Hola María, ¿alcanzaste a ver la cotización?', subject: null }], missing: [], template: null, url: null };
        const hub = open('recordar', sent(), { 'GET sales-quotes/sqt_1/route': () => route, 'POST sales-quotes/sqt_1/remind': () => ({ via: 'chat', quote: sent({ reminded_at: '2027-01-04T13:00:00Z' }) }) });
        const user = userEvent.setup();
        const dialog = await only('Recordársela');
        const text = await dialog.findByLabelText('Mensaje');
        expect(text).toHaveValue('Hola María, ¿alcanzaste a ver la cotización?');
        expect(hub.of('GET sales-quotes/sqt_1/route')[0]?.query.get('for')).toBe('remind');
        await user.type(text, ' Vale hasta el martes.');
        await user.click(dialog.getByRole('button', { name: 'Enviar' }));
        await closed();
        expect(hub.of('POST sales-quotes/sqt_1/remind')[0]?.body).toMatchObject({ way: 'chat', text: 'Hola María, ¿alcanzaste a ver la cotización? Vale hasta el martes.' });
        expect(said()).toEqual([['Recordatorio enviado', undefined]]);
    });
});

describe('cobrar', () => {
    it('manda el enlace del anticipo por ese chat y avisa que pagarlo la acepta', async () => {
        const hub = open('cobrar', sent(), { 'POST sales-quotes/sqt_1/charge': () => ({ link, quote: sent({ money: due({ link: link as never }) }) }) });
        const user = userEvent.setup();
        const dialog = await only('Cobrar el anticipo');
        expect(dialog.getByText('$600.000')).toBeInTheDocument();
        expect(dialog.getByText('El total es $2.000.000.')).toBeInTheDocument();
        expect(dialog.getByText(/Al pagar, la cotización queda aceptada/)).toBeInTheDocument();
        await user.dblClick(dialog.getByRole('button', { name: 'Enviar por el chat' }));
        await closed();
        expect(hub.of('POST sales-quotes/sqt_1/charge')).toHaveLength(1);
        expect(hub.of('POST sales-quotes/sqt_1/charge')[0]?.body).toMatchObject({ send: true, chat: 'cnv_1' });
        expect(said()).toEqual([['Le mandamos el enlace para pagar $600.000', undefined]]);
    });

    it('si el enlace quedó pero no salió, dice por qué y se copia', async () => {
        open('cobrar', sent(), { 'POST sales-quotes/sqt_1/charge': () => ({ link, message: 'El chat está cerrado: copia el enlace.', quote: sent() }) });
        const user = userEvent.setup();
        const dialog = await only('Cobrar el anticipo');
        await user.click(dialog.getByRole('button', { name: 'Enviar por el chat' }));
        expect(await dialog.findByText('El chat está cerrado: copia el enlace.')).toBeInTheDocument();
        expect(dialog.queryByRole('button', { name: 'Enviar por el chat' })).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Copiar el enlace de pago' }));
        expect(await navigator.clipboard.readText()).toBe('https://pagos.test/1');
    });

    it('en otra moneda no hay enlace: se anota lo que pagó', async () => {
        const quote = sent({ currency: 'USD', total: '500.00', money: due({ left: '500.00', next: '500.00', kind: 'payment', blocked: 'currency' }) });
        const hub = open('cobrar', quote, { 'POST sales-quotes/sqt_1/payments': () => ({ link, quote: { ...quote, state: 'accepted', money: due({ paid: '500.00', left: '0.00', kind: null, next: '0.00' }) } }) });
        const user = userEvent.setup();
        const dialog = await only('Cobrar la cotización');
        expect(dialog.getByText('Esta cotización está en USD. Cóbrala por fuera y anota el pago aquí.')).toBeInTheDocument();
        expect(dialog.queryByRole('button', { name: 'Enviar por el chat' })).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Ya me pagó' }));
        const pay = await only('Anotar un pago');
        expect(pay.getByText('Al anotar el pago, la cotización queda aceptada.')).toBeInTheDocument();
        await user.click(pay.getByRole('button', { name: /Anotar|Guardar/ }));
        await closed();
        expect(hub.of('POST sales-quotes/sqt_1/payments')[0]?.body).toMatchObject({ amount: '500' });
        expect(said()[0]?.[1]).toBe('Ya no debe nada.');
    });
});

describe('lo que ya pagó', () => {
    const paid = { ...link, id: 'pyl_9', status: 'paid', url: null, provider: 'manual', paid_amount: '600000.00', payment_method: 'transferencia', paid_at: '2027-01-04T15:00:00Z', note: 'Comprobante 123', can_undo: true } as never;
    const back = { ...link, id: 'pyl_8', status: 'refunded', url: null, provider: 'wompi', paid_amount: '600000.00', payment_method: 'PSE', paid_at: '2027-01-04T14:00:00Z', can_undo: false } as never;

    it('cada pago dice con qué y cuándo; el que se anotó por error se deshace ahí mismo', async () => {
        const hub = open('', sent({ state: 'accepted', money: due({ paid: '600000.00', left: '1400000.00', kind: 'payment', next: '1400000.00' }), payments: [paid, back] }), { 'POST payments/links/pyl_9/undo': () => ({ link: paid, links: [] }) });
        const user = userEvent.setup();
        await screen.findByRole('dialog', { name: 'Cocina · María López' });
        const [first, second] = within(screen.getByRole('list', { name: 'Pagos' })).getAllByRole('listitem');
        expect(first?.textContent).toMatch(/Pagó \$600\.000 con transferencia el .*Nota: Comprobante 123/);
        expect(second?.textContent).toMatch(/Pagó \$600\.000 con PSE el .*Devuelto/);
        // Lo que entró por la pasarela no se deshace: se devuelve allá.
        expect(within(second as HTMLElement).queryByRole('button')).toBeNull();
        await user.click(within(first as HTMLElement).getByRole('button', { name: 'Deshacer' }));
        await user.click(await screen.findByRole('button', { name: 'Deshacer el pago' }));
        await waitFor(() => expect(hub.of('POST payments/links/pyl_9/undo')).toHaveLength(1));
        // La cotización se vuelve a pedir: ya no cuenta como pagada.
        await waitFor(() => expect(hub.of('GET sales-quotes/sqt_1').length).toBeGreaterThan(1));
    });
});

describe('renovarla', () => {
    it('otra fecha y el mismo enlace vuelve a servir', async () => {
        const hub = open('renovar', sent({ state: 'expired' }), { 'POST sales-quotes/sqt_1/renew': () => ({ quote: sent() }) });
        const user = userEvent.setup();
        const dialog = await only('¿Hasta cuándo vale?');
        await user.click(dialog.getByRole('button', { name: 'Guardar la fecha' }));
        await closed();
        expect(hub.of('POST sales-quotes/sqt_1/renew')[0]?.body.until).toMatch(/^\d{4}-\d{2}-\d{2}$/);
        expect(said()[0]?.[0]).toMatch(/^Vale hasta el /);
    });
});

describe('lo que dijo por fuera de la página', () => {
    const optional = () => sent({ input: input({ lines: [lineData({ price: '2000000.00' }), lineData({ id: 'sqi_2', name: 'Instalar el mesón', price: '300000.00', optional: true })] }) });

    it('dijo que sí, con los opcionales que lleva', async () => {
        const hub = open('', optional(), { 'POST sales-quotes/sqt_1/accept': () => ({ quote: { ...optional(), state: 'accepted' } }) });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Más opciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anotar que dijo que sí' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar que dijo que sí' }));
        expect(dialog.getByText('$2.000.000')).toBeInTheDocument();
        await user.click(dialog.getByRole('checkbox', { name: /Instalar el mesón/ }));
        expect(dialog.getByText('$2.300.000')).toBeInTheDocument();
        await user.click(dialog.getByRole('button', { name: 'Quedó aceptada' }));
        await waitFor(() => expect(said()[0]?.[0]).toBe('Cotización aceptada'));
        expect(hub.of('POST sales-quotes/sqt_1/accept')[0]?.body).toEqual({ chosen: ['sqi_2'] });
    });

    it('dijo que no, con el motivo', async () => {
        const hub = open('', sent(), {
            'GET leads/lost-reasons': () => ({ on: false, reasons: [{ key: 'price', label: 'Es caro', off: false }, { key: 'x7', label: 'No tenemos cupo', off: false }, { key: 'too_far', label: 'Estamos lejos', off: true }] }),
            'POST sales-quotes/sqt_1/decline': () => ({ quote: sent({ state: 'declined', decline: { reason: 'x7', label: 'No tenemos cupo', note: null, at: null } }) }),
        });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Más opciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anotar que dijo que no' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar que dijo que no' }));
        // La lista del negocio, sin los que quitó.
        await user.click(await dialog.findByRole('button', { name: 'No tenemos cupo' }));
        expect(dialog.queryByRole('button', { name: 'Estamos lejos' })).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(said()[0]?.[0]).toBe('Anotamos que no la aceptó'));
        expect(hub.of('POST sales-quotes/sqt_1/decline')[0]?.body).toEqual({ reason: 'x7', note: null });
        // Y queda dicho por qué, con lo que sigue.
        expect(await screen.findByText('Por qué no: No tenemos cupo')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Cambiarla y mandarla otra vez' })).toBeInTheDocument();
    });

    it('si el hub dice que no, el diálogo sigue abierto con la razón', async () => {
        open('', sent(), { 'POST sales-quotes/sqt_1/cancel': () => refuse(422, 'Ya la pagó: no se puede retirar.', { reason: 'paid' }) });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Más opciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Retirarla' }));
        const ask = within(await screen.findByRole('alertdialog', { name: '¿Retirar «Cocina»?' }));
        await user.click(ask.getByRole('button', { name: 'Retirarla' }));
        expect(await ask.findByRole('alert')).toHaveTextContent('Ya la pagó: no se puede retirar.');
    });
});

describe('guardarla para después', () => {
    it('como plantilla pide un nombre; duplicarla sigue en el mismo chat', async () => {
        const hub = open('', sent({ title: null, name: 'Cotización 1042' }), {
            'POST sales-quotes': (c) => ({ quote: detail({ id: 'sqt_2', is_template: c.body.template === true }) }),
            'GET sales-quotes/sqt_2': () => ({ quote: detail({ id: 'sqt_2' }) }),
            'GET sales-quotes/templates': () => ({ data: [] }),
        });
        const user = userEvent.setup();
        const menu = async (item: string) => {
            await user.click(await screen.findByRole('button', { name: 'Más opciones' }));
            await user.click(await screen.findByRole('menuitem', { name: item }));
        };
        await menu('Guardar como plantilla');
        const dialog = within(await screen.findByRole('dialog', { name: 'Guardar como plantilla' }));
        await user.click(dialog.getByRole('button', { name: 'Guardar' }));
        expect(dialog.getByText('Ponle un nombre para encontrarla después.')).toBeInTheDocument();
        await user.type(dialog.getByLabelText('Nombre de la plantilla'), 'Cocina completa');
        await user.click(dialog.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(said()[0]?.[0]).toBe('Plantilla guardada'));
        expect(hub.of('POST sales-quotes')[0]?.body).toMatchObject({ from: 'sqt_1', template: true, title: 'Cocina completa' });

        await menu('Duplicar');
        const copy = within(await screen.findByRole('dialog', { name: 'Hacer otra igual' }));
        await user.click(copy.getByRole('button', { name: 'Crear' }));
        await waitFor(() => expect(hub.of('POST sales-quotes')).toHaveLength(2));
        expect(hub.of('POST sales-quotes')[1]?.body).toMatchObject({ from: 'sqt_1', chat: 'cnv_1' });
        // La otra se abre para revisarla.
        expect(await screen.findByRole('button', { name: 'Revisar y enviar' })).toBeInTheDocument();
    });
});
