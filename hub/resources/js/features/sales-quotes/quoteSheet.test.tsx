import { act, cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { forgetTab } from '@/lib/tabMemory';
import { useToasts } from '@/stores/toast';
import { cans, detail, input, lineData, row } from './fixtures';
import { type Call, fakeHub, refuse, show } from './harness';
import { QuoteHost } from './QuoteHost';
import type { QuoteDetail, QuoteFormData, QuoteProposal, QuoteStart, SendRoute, SendWay } from './types';

/* De «Cotizar» a mandada, sin salir de la hoja (0.92.0): lo que pidió entra solo, se corrige, se ve como la verá el cliente y sale. */

const CHAT = '/w/ws_1/bandeja/cnv_1';
const lineAt = (n: number, label: string) => screen.getByLabelText<HTMLInputElement>(`${label}, renglón ${n}`);
const said = () => useToasts.getState().toasts.map((t) => t.title);

const start = (more: Partial<QuoteStart> = {}): QuoteStart => ({
    person: { id: 'ct_1', name: 'María López' }, chat: { id: 'cnv_1' }, lead: null, currency: 'COP',
    defaults: { taxes: 'none', tax_rate: null, deposit_type: 'percent', deposit: '50.00', terms: 'Entrega en 8 días', valid_days: 15, verify: false }, templates: [], draft: null, ...more,
});
const asked = (lines: Array<Partial<QuoteProposal['lines'][number]>>, more: Partial<QuoteProposal> = {}): QuoteProposal => ({
    title: 'Pintura de la sala', from: 'chat',
    lines: lines.map((l) => ({ name: 'Galón de pintura', detail: null, unit: null, quantity: '3.000', price: '85000.00', source: 'catalog', product_id: 'prd_1', service_id: null, hint: null, similar: 0, search: '', ...l })), ...more,
});
const chatWay: SendWay = { key: 'chat', via: 'chat', channel: 'whatsapp', to: '300 111 2233', account: 'Ventas', button: true, editable: true, text: 'Hola María, aquí tienes tu cotización.', subject: null };
const mailWay: SendWay = { key: 'email', via: 'email', channel: 'email', to: 'maria@example.com', account: 'hola@example.com', button: true, editable: true, text: 'Hola María, aquí tienes tu cotización.', subject: 'Tu cotización' };
const route = (more: Partial<SendRoute> = {}): SendRoute => ({ ways: [chatWay], missing: [], template: null, url: null, ...more });

/** Guarda lo que le mandan y sube la revisión, como el hub. */
function desk(answers: Record<string, (call: Call) => unknown> = {}, first: QuoteDetail | null = null) {
    let now = first;
    const put = (call: Call): QuoteDetail => {
        const data = call.body as unknown as QuoteFormData;
        const lines = data.lines.map((l, i) => ({ ...l, id: l.id ?? `sqi_${i + 1}` }));
        now = detail({ ...(now ?? {}), title: data.title, name: data.title ?? now?.name ?? 'Cotización', revision: (now?.revision ?? 0) + 1, input: input({ ...data, lines }), lines: lines.map(() => ({ now: null, moved: false, gone: false })) });
        return now;
    };
    const hub = fakeHub({
        'GET sales-quotes/start': () => start(),
        'POST sales-quotes/propose': () => asked([]),
        'GET sales-quotes/items': () => ({ data: [] }),
        'GET sales-quotes/templates': () => ({ data: [] }),
        'POST sales-quotes': (c) => ({ quote: put(c) }),
        'GET sales-quotes/sqt_1': () => ({ quote: now }),
        'PUT sales-quotes/sqt_1': (c) => ({ quote: put(c) }),
        'POST sales-quotes/sqt_1/preview': () => ({ html: '<p>Tu cotización</p>' }),
        'GET sales-quotes/sqt_1/route': () => route(),
        'POST sales-quotes/sqt_1/send': () => ({ via: 'chat', quote: detail({ ...now, state: 'sent', number: 1001, sent_at: '2027-01-04T13:05:00Z' }) }),
        ...answers,
    });
    return { ...hub, now: () => now };
}

afterEach(async () => {
    cleanup();
    // Lo que se guarda al cerrar termina antes de la prueba que sigue.
    await act(() => new Promise((ok) => setTimeout(ok, 0)));
    forgetTab();
    useToasts.setState({ toasts: [] });
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('hacerla', () => {
    it('lo que pidió entra solo; se corrige una cantidad, se ve y sale por el chat', async () => {
        const hub = desk({ 'POST sales-quotes/propose': () => asked([{}, { name: 'Mano de obra', price: '120000.00', quantity: '1.000', source: 'service', product_id: null, service_id: 'svc_1' }]) });
        const user = userEvent.setup();
        const { router } = show(<QuoteHost />, { at: `${CHAT}?cotizar=cnv_1` });
        expect(await screen.findByRole('dialog', { name: 'Cotización para María López' })).toBeInTheDocument();
        expect(await screen.findByText('Puse 2 renglones con lo que pidió en el chat')).toBeInTheDocument();
        expect(lineAt(1, 'Qué es')).toHaveValue('Galón de pintura');
        expect(lineAt(1, 'Precio')).toHaveValue('85.000');
        // Mientras no se toca nada no queda un borrador que nadie escribió.
        expect(hub.of('POST sales-quotes')).toHaveLength(0);
        await user.clear(lineAt(1, 'Cantidad'));
        await user.type(lineAt(1, 'Cantidad'), '4');
        await user.click(screen.getByRole('button', { name: 'Revisar y enviar' }));
        expect(await screen.findByRole('dialog', { name: 'Así la va a ver' })).toBeInTheDocument();
        expect(hub.of('POST sales-quotes')).toHaveLength(1);
        expect(hub.of('POST sales-quotes')[0]?.body).toMatchObject({ chat: 'cnv_1', title: 'Pintura de la sala', deposit_type: 'percent', deposit: '50', terms: 'Entrega en 8 días', valid_days: 15, lines: [{ quantity: '4', product_id: 'prd_1' }, { name: 'Mano de obra', service_id: 'svc_1' }] });
        const sheet = within(screen.getByRole('dialog'));
        expect(await sheet.findByRole('radio', { name: /Por el chat de WhatsApp/ })).toBeChecked();
        expect(sheet.getByLabelText('Mensaje')).toHaveValue('Hola María, aquí tienes tu cotización.');
        await user.click(sheet.getByRole('button', { name: 'Enviar' }));
        await waitFor(() => expect(said()).toEqual(['Cotización enviada']));
        expect(hub.of('POST sales-quotes/sqt_1/send')[0]?.body).toMatchObject({ way: 'chat', text: 'Hola María, aquí tienes tu cotización.' });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(router.state.location.pathname).toBe(CHAT);
        expect(router.state.location.search).toBe('');
    });

    it('si ya se estaba escribiendo, lo que pidió se ofrece y no pisa nada', async () => {
        let answer: (p: QuoteProposal) => void = () => undefined;
        desk({ 'POST sales-quotes/propose': () => new Promise<QuoteProposal>((ok) => (answer = ok)) });
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizar=cnv_1` });
        // El editor abre de una vez, aunque la IA todavía esté leyendo.
        await user.type(await screen.findByLabelText('Qué es, renglón 1'), 'Visita');
        expect(screen.getByText('Buscando lo que pidió. Puedes ir escribiendo.')).toBeInTheDocument();
        act(() => answer(asked([{}])));
        expect(await screen.findByText('Encontré 1 cosa que pidió en el chat')).toBeInTheDocument();
        expect(lineAt(1, 'Qué es')).toHaveValue('Visita');
        expect(screen.queryByLabelText('Qué es, renglón 2')).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Agregar' }));
        expect(lineAt(2, 'Qué es')).toHaveValue('Galón de pintura');
    });

    it('sin IA abre vacía y no dice que algo falló', async () => {
        desk({ 'POST sales-quotes/propose': () => new Error('sin IA') });
        show(<QuoteHost />, { at: `${CHAT}?cotizar=cnv_1` });
        expect(await screen.findByLabelText('Qué es, renglón 1')).toHaveValue('');
        await waitFor(() => expect(screen.queryByText(/Buscando lo que pidió/)).toBeNull());
        expect(screen.queryByRole('alert')).toBeNull();
        expect(said()).toEqual([]);
    });

    it('con un precio por poner no se manda: lo señala y le da el foco', async () => {
        const hub = desk({ 'POST sales-quotes/propose': () => asked([{}, { name: 'Reja a la medida', price: null, source: 'ai', product_id: null, hint: 'missing' }]) });
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizar=cnv_1` });
        expect(await screen.findByText('A 1 le falta el precio: escríbelo o elige cuál es.')).toBeInTheDocument();
        expect(screen.getByText('Total · falta 1 precio')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Revisar y enviar' }));
        await waitFor(() => expect(lineAt(2, 'Precio')).toHaveFocus());
        expect(hub.of('POST sales-quotes')).toHaveLength(0);
        await user.type(lineAt(2, 'Precio'), '$ 350.000');
        await user.click(screen.getByRole('button', { name: 'Revisar y enviar' }));
        expect(await screen.findByRole('dialog', { name: 'Así la va a ver' })).toBeInTheDocument();
        // El botón que se tocó ya no está: el foco sigue en el título de lo que se ve, y al volver, en el del editor.
        await waitFor(() => expect(screen.getByRole('heading', { name: 'Así la va a ver' })).toHaveFocus());
    });

    it('había una a medias: se sigue con ella o se empieza otra', async () => {
        const half = detail({ id: 'sqt_9', title: 'Cocina', name: 'Cocina', count: 2, input: input({ title: 'Cocina' }) });
        desk({ 'GET sales-quotes/start': () => start({ draft: row({ id: 'sqt_9', title: 'Cocina', name: 'Cocina', count: 2 }) }), 'GET sales-quotes/sqt_9': () => ({ quote: half }) });
        const user = userEvent.setup();
        const { router } = show(<QuoteHost />, { at: `${CHAT}?cotizar=cnv_1` });
        expect(await screen.findByText('Dejaste una a medias para esta persona')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Seguir con esa' }));
        expect(await screen.findByLabelText('Nombre de la cotización', { exact: false })).toHaveValue('Cocina');
        expect(router.state.location.search).toBe('?cotizacion=sqt_9');
    });

    it('cerrarla con algo escrito la deja guardada como borrador', async () => {
        const hub = desk();
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizar=cnv_1` });
        await user.type(await screen.findByLabelText('Qué es, renglón 1'), 'Visita');
        await user.click(screen.getByRole('button', { name: 'Cerrar' }));
        await waitFor(() => expect(said()).toEqual(['La cotización quedó guardada como borrador']));
        expect(hub.of('POST sales-quotes')).toHaveLength(1);
    });

    it('desde una plantilla trae sus renglones y avisa lo que cambió de precio', async () => {
        const saved = detail({
            id: 'sqt_5', is_template: true, name: 'Casa por fuera', title: 'Casa por fuera', input: input({ title: 'Casa por fuera', lines: [lineData({ name: 'Pintura', price: '80000.00', product_id: 'prd_1', source: 'catalog' }), lineData({ id: 'sqi_2', name: 'Rodillo', price: '9000.00', product_id: 'prd_2', source: 'catalog' })], deposit_type: 'percent', deposit: '30.00' }),
            lines: [{ now: '85000.00', moved: true, gone: false }, { now: null, moved: false, gone: true }],
        });
        desk({ 'GET sales-quotes/start': () => start({ templates: [row({ id: 'sqt_5', is_template: true, name: 'Casa por fuera', total: '89000.00' })] }), 'GET sales-quotes/sqt_5': () => ({ quote: saved }) });
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizar=cnv_1` });
        await user.click(await screen.findByRole('button', { name: 'Desde una plantilla' }));
        await user.click(await screen.findByRole('menuitem', { name: /Casa por fuera/ }));
        expect(await screen.findByText('Hoy cuesta $85.000.')).toBeInTheDocument();
        expect(screen.getByText('Ya no está en tu catálogo. Revisa si todavía lo vendes.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Usar ese precio' }));
        expect(lineAt(1, 'Precio')).toHaveValue('85.000');
    });

    it('desde la lista pregunta para quién', async () => {
        const hub = desk({ contacts: () => null, 'GET contacts': () => ({ data: [{ id: 'ct_1', name: 'María López', email: null, phone: '300' }], meta: {} }), 'GET contacts/search': () => ({ data: [{ id: 'ct_1', name: 'María López', email: null, phone: '300' }] }) });
        show(<QuoteHost />, { at: '/w/ws_1/leads?tab=cotizaciones&cotizar=nueva' });
        expect(await screen.findByRole('dialog', { name: 'Nueva cotización' })).toBeInTheDocument();
        expect(screen.getByLabelText('¿Para quién?')).toBeInTheDocument();
        expect(hub.of('GET sales-quotes/start')).toHaveLength(0);
    });
});

describe('mandarla', () => {
    const ready = () => detail({ title: 'Cocina', name: 'Cocina' });
    const open = (answers: Record<string, (call: Call) => unknown> = {}, quote = ready()) => {
        const hub = desk(answers, quote);
        show(<QuoteHost />, { at: `${CHAT}?cotizacion=sqt_1` });
        return hub;
    };

    it('tocar dos veces con una red lenta la manda una', async () => {
        const waiting: Array<() => void> = [];
        const hub = open({ 'POST sales-quotes/sqt_1/send': () => new Promise((ok) => waiting.push(() => ok({ via: 'chat', quote: detail({ state: 'sent', number: 1001 }) }))) });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Revisar y enviar' }));
        await user.dblClick(await screen.findByRole('button', { name: 'Enviar' }));
        expect(hub.of('POST sales-quotes/sqt_1/send')).toHaveLength(1);
        act(() => waiting.forEach((ok) => ok()));
        await waitFor(() => expect(said()).toEqual(['Cotización enviada']));
    });

    it('si el chat se cerró mientras tanto no sale por otro lado sin decirlo', async () => {
        const hub = open({ 'POST sales-quotes/sqt_1/send': () => refuse(409, 'Ya no se puede por ahí', { reason: 'way', route: route({ ways: [mailWay] }) }) });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Revisar y enviar' }));
        await user.click(await screen.findByRole('button', { name: 'Enviar' }));
        expect(await screen.findByText('Ya no se puede por donde la ibas a mandar')).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: /Por correo/ })).toBeChecked();
        hub.set('POST sales-quotes/sqt_1/send', () => ({ via: 'email', quote: detail({ state: 'sent', number: 1001 }) }));
        await user.click(screen.getByRole('button', { name: 'Enviar por correo' }));
        await waitFor(() => expect(said()).toEqual(['Cotización enviada por correo']));
        expect(hub.of('POST sales-quotes/sqt_1/send').map((c) => c.body.way)).toEqual(['chat', 'email']);
    });

    it('sin chat, sin teléfono y sin correo: dice qué falta y deja copiar el enlace', async () => {
        const hub = open({
            'GET sales-quotes/sqt_1/route': () => route({ ways: [], missing: [{ what: 'address' }] }),
            'POST sales-quotes/sqt_1/link': () => ({ url: 'https://ejemplo.test/ct/abc', quote: detail({ state: 'sent', number: 1001, sent_at: '2027-01-04T13:05:00Z', url: 'https://ejemplo.test/ct/abc', input: input({ title: 'Cocina' }), name: 'Cocina', title: 'Cocina' }) }),
        });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Revisar y enviar' }));
        expect(await screen.findByText('No hay por dónde mandársela desde aquí')).toBeInTheDocument();
        expect(screen.getByText('No tenemos su teléfono ni su correo.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Agregarlos en su perfil' })).toHaveAttribute('href', '/w/ws_1/contactos/ct_1');
        expect(screen.queryByRole('button', { name: 'Enviar' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Copiar enlace' }));
        await waitFor(() => expect(said()).toEqual(['Enlace copiado']));
        expect(await navigator.clipboard.readText()).toBe('https://ejemplo.test/ct/abc');
        expect(hub.of('POST sales-quotes/sqt_1/link')).toHaveLength(1);
        // Ya está mandada: la hoja pasa a decir en qué va.
        expect(await screen.findByRole('button', { name: 'Ver como tu cliente' })).toBeInTheDocument();
    });

    it('con la plantilla de WhatsApp el mensaje se ve y no se cambia', async () => {
        open({ 'GET sales-quotes/sqt_1/route': () => route({ ways: [{ ...chatWay, key: 'template', via: 'template', editable: false, text: 'Hola María, tu cotización está lista.' }] }) });
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Revisar y enviar' }));
        expect(await screen.findByText('Hola María, tu cotización está lista.')).toBeInTheDocument();
        expect(screen.queryByLabelText('Mensaje')).toBeNull();
        expect(screen.getByText(/Meta cobra este mensaje/)).toBeInTheDocument();
    });
});

describe('la que el cliente ya tiene', () => {
    const sent = (more: Partial<QuoteDetail> = {}) => detail({ title: 'Cocina', name: 'Cocina', number: 1042, state: 'viewed', sent_at: '2027-01-04T12:00:00Z', viewed_at: '2027-01-04T12:50:00Z', valid_until: '2027-01-19', url: 'https://ejemplo.test/ct/abc', can: cans({ remind: true, charge: true, pay: true, accept: true, decline: true, renew: true, cancel: true, delete: false }), ...more });

    it('se ve en qué va; cambiarla muestra antes qué va a ver distinto y ofrece avisarle', async () => {
        const hub = desk({ 'POST sales-quotes/sqt_1/compare': () => ({ changes: ['«Instalación»: $120.000 en vez de $100.000'] }) }, sent());
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizacion=sqt_1` });
        expect(await screen.findByRole('dialog', { name: 'Cocina · María López' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Cambiarla' }));
        const keep = await screen.findByRole('button', { name: 'Guardar cambios' });
        expect(keep).toBeDisabled();
        await user.clear(lineAt(1, 'Precio'));
        await user.type(lineAt(1, 'Precio'), '120000');
        expect(screen.getByText('Tienes cambios sin guardar')).toBeInTheDocument();
        // Nada se guarda solo: el cliente lo estaría viendo a medias.
        expect(hub.of('PUT sales-quotes/sqt_1')).toHaveLength(0);
        await user.click(keep);
        const dialog = within(await screen.findByRole('dialog', { name: 'Esto va a ver distinto tu cliente' }));
        expect(dialog.getByText('«Instalación»: $120.000 en vez de $100.000')).toBeInTheDocument();
        expect(hub.of('PUT sales-quotes/sqt_1')).toHaveLength(0);
        await user.click(dialog.getByRole('button', { name: 'Guardar y avisarle' }));
        expect(await screen.findByRole('dialog', { name: 'Así la va a ver' })).toBeInTheDocument();
        expect(hub.of('PUT sales-quotes/sqt_1')[0]?.body).toMatchObject({ revision: 1, lines: [{ id: 'sqi_1', price: '120000' }] });
    });

    it('cerrar con cambios sin guardar pregunta antes', async () => {
        const hub = desk({}, sent());
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizacion=sqt_1` });
        await user.click(await screen.findByRole('button', { name: 'Cambiarla' }));
        await user.type(lineAt(1, 'Qué es'), ' nueva');
        await user.click(screen.getByRole('button', { name: 'Cerrar' }));
        const ask = await screen.findByRole('alertdialog');
        expect(hub.of('PUT sales-quotes/sqt_1')).toHaveLength(0);
        await user.click(within(ask).getByRole('button', { name: 'Seguir editando' }));
        expect(screen.getByLabelText('Qué es, renglón 1')).toHaveValue('Instalación nueva');
    });

    it('otra persona la cambió: se ve qué cambiaría y se elige', async () => {
        const theirs = detail({ title: 'Cocina grande', name: 'Cocina grande', revision: 5, input: input({ title: 'Cocina grande', lines: [lineData({ price: '300000.00' })] }) });
        const hub = desk({ 'PUT sales-quotes/sqt_1': () => refuse(409, 'Otra persona la cambió', { reason: 'conflict', quote: theirs, changes: ['«Instalación»: $110.000 en vez de $300.000'] }) }, detail({ title: 'Cocina', name: 'Cocina', input: input({ title: 'Cocina' }) }));
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizacion=sqt_1` });
        await screen.findByLabelText('Precio, renglón 1');
        await user.clear(lineAt(1, 'Precio'));
        await user.type(lineAt(1, 'Precio'), '110000');
        const ask = within(await screen.findByRole('alertdialog', { name: 'Otra persona la cambió mientras escribías' }));
        expect(screen.queryByText(/Corrige lo que está en rojo/)).toBeNull(); // no hay nada mal escrito
        expect(ask.getByText('«Instalación»: $110.000 en vez de $300.000')).toBeInTheDocument();
        await user.click(ask.getByRole('button', { name: 'Ver la otra' }));
        await waitFor(() => expect(lineAt(1, 'Precio')).toHaveValue('300.000'));
        // Lo que se había escrito se puede traer de vuelta.
        const undo = useToasts.getState().toasts.at(-1);
        expect(undo?.title).toBe('Estás viendo la que ya estaba guardada');
        hub.set('PUT sales-quotes/sqt_1', (c) => ({ quote: detail({ revision: 6, input: input(c.body) }) }));
        act(() => undo?.action?.onClick());
        await waitFor(() => expect(lineAt(1, 'Precio')).toHaveValue('110.000'));
    });

    it('una aceptada no se cambia: se cobra o se hace otra', async () => {
        desk({}, sent({ state: 'accepted', accepted_at: '2027-01-04T12:55:00Z', can: cans({ edit: false, send: false, charge: true, pay: true, delete: false }), money: { paid: '0.00', left: '100000.00', kind: 'deposit', next: '50000.00', processing: false, paid_at: null, link: null, blocked: null },
            accepted: { by: 'contact', name: 'Pedro Gómez', signed: true, verified: 'whatsapp' } }));
        const user = userEvent.setup();
        show(<QuoteHost />, { at: `${CHAT}?cotizacion=sqt_1` });
        expect(await screen.findByRole('button', { name: 'Cobrar el anticipo' })).toBeInTheDocument();
        // Quien la aceptó puede no ser con quien se habla.
        expect(screen.getByText('La aceptó Pedro Gómez. Confirmó el código que le llegó a su WhatsApp')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Cambiarla' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Más opciones' }));
        expect(await screen.findByRole('menuitem', { name: 'Duplicar' })).toBeInTheDocument();
        expect(screen.queryByRole('menuitem', { name: 'Retirarla' })).toBeNull();
    });

    it.each([['que ya tiene el cliente', 'sent'], ['que se está escribiendo', 'draft']] as const)('el PDF de una %s se abre con la sesión del panel', async (_, state) => {
        desk({}, detail({ state, can: cans({ delete: state === 'draft' }) }));
        const user = userEvent.setup();
        show(<QuoteHost />, { at: '/w/ws_1/leads?cotizacion=sqt_1' });
        await user.click((await screen.findAllByRole('button', { name: 'Más opciones' })).at(-1) as HTMLElement);
        const pdf = await screen.findByRole('menuitem', { name: 'Ver el PDF' });
        expect(pdf).toHaveAttribute('href', '/api/w/ws_1/sales-quotes/sqt_1/pdf');
        // El hub reconoce la sesión por la página desde donde se abre: con `noreferrer` respondería 401.
        expect(pdf).toHaveAttribute('rel', 'noopener');
    });

    it('una en dólares se ve en dólares aunque el negocio venda en pesos', async () => {
        desk({}, sent({ currency: 'USD', total: '1250.50', input: input({ lines: [lineData({ price: '1250.50' })] }) }));
        show(<QuoteHost />, { at: `${CHAT}?cotizacion=sqt_1` });
        const dialog = await screen.findByRole('dialog', { name: 'Cocina · María López' });
        expect(dialog.textContent).toMatch(/US\$\s?1\.250,50/);
    });
});
