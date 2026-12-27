import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { useToasts } from '@/stores/toast';
import { BankNoticesPage } from './BankNoticesPage';
import { ChatBankCard } from './ChatBankCard';
import type { BankCandidate, BankPayment, BankSettings, NoticeWord, TeachCheck, WaitingNotice } from './types';

/*
 * «Avisos del banco» (0.96.0): confirmar con un toque, no marcar ninguno cuando hay dos, enseñar un aviso tocando palabras, lo que no se pudo
 * comprobar y «Confirmar solo».
 */

const workspace = (abilities: string[]) =>
    ({ id: 'ws_1', name: 'Tienda', slug: 'tienda', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities, connections: { site: 'ok', channels: ['whatsapp'], payments: true, charges: true } }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña' }, workspaces: [] } as never;

const candidate = (over: Partial<BankCandidate> = {}): BankCandidate => ({
    kind: 'order',
    id: 'ord_1',
    label: 'Pedido #1043',
    contact: { id: 'ct_1', name: 'Luisa Rojas', can_open: true, phone_end: '4567', conversation_id: 'cnv_1' },
    expects: '120000.00',
    since: '2026-12-18T14:00:00Z',
    difference: null,
    name: 'same',
    receipt: null,
    paid: false,
    agreed: true,
    blocked: null,
    message: '¡Recibimos tu pago del pedido #1043!',
    ...over,
});
const payment = (over: Partial<BankPayment> = {}): BankPayment => ({
    id: 'bpa_1',
    state: 'open',
    reason: null,
    amount: '120000.00',
    currency: 'COP',
    paid_at: '2026-12-18T15:42:00Z',
    bank: 'Banco de Ejemplo',
    payer: 'LUISA M ROJAS',
    reference: 'M7845120',
    maybe_same: null,
    match: 'one',
    candidates: [candidate()],
    target: null,
    outcome: null,
    auto: false,
    by: null,
    resolved_at: null,
    can_undo: false,
    stays: null,
    ...over,
});
const notice = (over: Partial<WaitingNotice> = {}): WaitingNotice => ({
    id: 'bpa_9',
    state: 'unread',
    reason: 'new',
    domain: 'banco.example',
    bank: null,
    from: 'avisos@banco.example',
    from_name: 'Banco de Ejemplo',
    to: 'pagos@tienda.example',
    subject: 'Recibiste una transferencia',
    sent_at: '2026-12-18T15:42:00Z',
    text: true,
    like: null,
    ...over,
});
const settings = (over: Partial<BankSettings> = {}): BankSettings => ({
    can: { manage: true, see_all: true },
    currency: 'COP',
    ready: true,
    boxes: [{ id: 'mbx_1', email: 'pagos@tienda.example', address: 'tienda-ab12@correo.example', last_received_at: null }],
    senders: [{ id: 'bns_1', name: 'Banco de Ejemplo', domain: 'banco.example', last_read_at: '2026-12-18T15:42:00Z', read: 4, auto: { on: false, offer: 'counting', streak: 4, needed: 10, cap: '500000.00', off_reason: null, off_at: null } }],
    waiting: [],
    ...over,
});
const words = (...lines: string[]): NoticeWord[][] => {
    let i = 0;
    return lines.map((line) => line.split(' ').map((text, k) => ({ i: i++, text, spaced: k > 0, amount: /^[\d.,]{4,}$/.test(text) })));
};

let calls: { url: string; method: string; body: unknown }[] = [];
let reply: (method: string, url: string) => [number, unknown];
const answer = (s: BankSettings, open: BankPayment[], more: (url: string) => [number, unknown] | null = () => null) => {
    reply = (_, url) => {
        const other = more(url);
        if (other !== null) return other;
        if (/bank-payments\?state=/.test(url)) return [200, { data: url.includes('state=open') ? open : [], next: null }];
        if (/bank-payments$/.test(url)) return [200, { data: open }];
        return [200, s];
    };
};

beforeEach(() => {
    calls = [];
    answer(settings(), []);
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            calls.push({ url, method, body: typeof init?.body === 'string' ? (JSON.parse(init.body) as unknown) : null });
            const [status, json] = reply(method, url);
            return Promise.resolve(new Response(JSON.stringify(json), { status, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});
afterEach(() => {
    cleanup();
    useToasts.setState({ toasts: [] });
    vi.unstubAllGlobals();
});

function show(ui: ReactNode = <BankNoticesPage />, abilities = ['useInbox', 'viewAllContacts', 'manageWorkspace']) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/w/ws_1/cobros/banco']}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>{ui}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}
const posted = (end: string) => calls.find((c) => c.method === 'POST' && c.url.endsWith(end))?.body;

describe('pantalla «Avisos del banco»', () => {
    it('uno claro dice de quién parece ser y por qué, y se confirma con un toque sin escribirle al cliente', async () => {
        const user = userEvent.setup();
        answer(settings(), [payment()], (u) => (u.endsWith('/bpa_1/confirm') ? [200, { data: payment({ state: 'confirmed', outcome: 'paid' }), notice: null }] : null));
        show();
        const row = await screen.findByTestId('bank-bpa_1');
        expect(row.textContent).toMatch(/120\.000.*LUISA M ROJAS/);
        expect(row.textContent).toMatch(/Parece ser Pedido #1043 de Luisa Rojas/);
        expect(row.textContent).toContain('Mismo valor · Mismo nombre');
        await user.click(within(row).getByRole('button', { name: 'Confirmar' }));
        await waitFor(() => expect(posted('/bank-payments/bpa_1/confirm')).toEqual({ kind: 'order', id: 'ord_1' }));
    });

    it('«Confirmar y avisar» enseña el mensaje antes de mandarlo', async () => {
        const user = userEvent.setup();
        answer(settings(), [payment()], (u) => (u.endsWith('/bpa_1/confirm') ? [200, { data: payment({ state: 'confirmed', outcome: 'paid' }), notice: { sent: true, message: null } }] : null));
        show();
        await user.click(await screen.findByRole('button', { name: 'Confirmar y avisar' }));
        const dialog = await screen.findByRole('dialog');
        const text = within(dialog).getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje para el cliente' });
        expect(text.value).toBe('¡Recibimos tu pago del pedido #1043!');
        await user.click(within(dialog).getByRole('button', { name: 'Confirmar pago' }));
        await waitFor(() => expect(posted('/confirm')).toEqual({ kind: 'order', id: 'ord_1', notify: true, message: '¡Recibimos tu pago del pedido #1043!' }));
    });

    it('con dos posibles no viene ninguno marcado y no deja confirmar hasta escoger', async () => {
        const user = userEvent.setup();
        const two = [candidate({ name: 'other' }), candidate({ id: 'ord_2', label: 'Pedido #1051', name: 'other', contact: { id: 'ct_2', name: 'Pedro Gil', can_open: true, phone_end: null, conversation_id: null }, message: null })];
        answer(settings(), [payment({ match: 'several', candidates: two })]);
        show();
        const row = await screen.findByTestId('bank-bpa_1');
        expect(within(row).queryByRole('button', { name: 'Confirmar' })).toBeNull();
        await user.click(within(row).getByRole('button', { name: 'Elegir de quién es' }));
        const dialog = await screen.findByRole('dialog');
        for (const radio of within(dialog).getAllByRole<HTMLInputElement>('radio')) expect(radio.checked).toBe(false);
        expect(within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Confirmar pago' }).disabled).toBe(true);
        await user.click(within(dialog).getByRole('radio', { name: /Pedido #1051/ }));
        await user.click(within(dialog).getByRole('button', { name: 'Confirmar pago' }));
        await waitFor(() => expect(posted('/confirm')).toEqual({ kind: 'order', id: 'ord_2' }));
    });

    it('si llegó menos, pregunta si es una parte antes de dar por pagado el pedido', async () => {
        const user = userEvent.setup();
        answer(settings(), [payment({ amount: '60000.00', candidates: [candidate({ difference: '-60000.00' })] })]);
        show();
        await user.click(await screen.findByRole('button', { name: 'Revisar y confirmar' }));
        const dialog = await screen.findByRole('dialog');
        const save = within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Confirmar pago' });
        expect(save.disabled).toBe(true);
        await user.click(within(dialog).getByRole('radio', { name: /parte/i }));
        await user.click(save);
        await waitFor(() => expect(posted('/confirm')).toEqual({ kind: 'order', id: 'ord_1', as: 'part' }));
    });

    it('uno que no se pudo comprobar avisa del dominio parecido y no deja enseñarlo ni confirmarlo', async () => {
        answer(settings({ waiting: [notice({ state: 'unproven', reason: null, domain: 'banc0.example', from: 'avisos@banc0.example', text: false, like: 'banco.example' })] }), []);
        show();
        await screen.findByText(/banc0\.example se parece a banco\.example/);
        expect(screen.queryByRole('button', { name: 'Enseñar' })).toBeNull();
        expect(screen.queryByRole('button', { name: /Confirmar/ })).toBeNull();
    });

    it('enseñar un aviso: se toca el valor y el nombre, dice lo que entendió y guarda solo si la persona dice que está bien', async () => {
        const user = userEvent.setup();
        const read: TeachCheck = { amount: '120000.00', currency: 'COP', options: [], payer: 'LUISA ROJAS', time: null, reference: null, doubts: false };
        answer(settings({ senders: [], waiting: [notice()] }), [], (u) => {
            if (u.endsWith('/words')) return [200, { data: { subject: 'Recibiste una transferencia', lines: words('Recibiste una transferencia', 'Valor $ 120.000,00', 'De LUISA ROJAS') } }];
            if (u.endsWith('/check')) return [200, { data: read }];
            if (u.endsWith('/teach')) return [200, { read: 2 }];
            return null;
        });
        show();
        await user.click(await screen.findByRole('button', { name: 'Enseñar' }));
        const sheet = await screen.findByRole('dialog');
        const save = within(sheet).getByRole<HTMLButtonElement>('button', { name: 'Sí, está bien' });
        expect(save.disabled).toBe(true);
        await user.click(await within(sheet).findByRole('button', { name: '120.000,00' }));
        // Después del valor sigue quién pagó, sin tocar nada más.
        await user.click(within(sheet).getByRole('button', { name: 'LUISA' }));
        await user.click(within(sheet).getByRole('button', { name: 'ROJAS' }));
        expect(within(sheet).getByRole('button', { name: /^LUISA \(Quién pagó\)/ }).getAttribute('aria-pressed')).toBe('true');
        await waitFor(() => expect(save.disabled).toBe(false));
        await user.click(save);
        await waitFor(() => expect(posted('/teach')).toEqual({ fields: { amount: [5, 5], payer: [7, 8] }, name: 'Banco de Ejemplo' }));
    });

    it('con el teclado se entra una vez al correo y las flechas pasan de palabra en palabra', async () => {
        const user = userEvent.setup();
        answer(settings({ waiting: [notice({ bank: 'Banco de Ejemplo', reason: 'changed' })] }), [], (u) => (u.endsWith('/words') ? [200, { data: { subject: null, lines: words('Valor $ 120.000,00', 'De LUISA ROJAS') } }] : null));
        show();
        await user.click(await screen.findByRole('button', { name: 'Enseñar' }));
        const amount = await screen.findByRole('button', { name: '120.000,00' });
        expect(amount.tabIndex).toBe(0);
        expect(screen.getByRole('button', { name: 'LUISA' }).tabIndex).toBe(-1);
        amount.focus();
        await user.keyboard('{ArrowRight}{ArrowRight}');
        expect(document.activeElement?.textContent).toBe('LUISA');
    });

    it('«Confirmar solo» no se puede encender antes de tiempo, y al encenderlo dice qué puede salir mal', async () => {
        const user = userEvent.setup();
        show();
        const early = await screen.findByRole<HTMLButtonElement>('switch', { name: /Confirmar solo/ });
        expect(early.disabled).toBe(true);
        expect(screen.getByText(/Van 4\./)).toBeTruthy();
        cleanup();
        const base = settings();
        answer({ ...base, senders: base.senders.map((s) => ({ ...s, auto: { ...s.auto, offer: 'ready' as const, streak: 10 } })) }, []);
        show();
        await user.click(await screen.findByRole('switch', { name: /Confirmar solo/ }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText('Lo que puede salir mal')).toBeTruthy();
        expect(calls.some((c) => c.method === 'PATCH')).toBe(false);
        await user.click(within(dialog).getByRole('button', { name: 'Encender' }));
        await waitFor(() => expect(calls.find((c) => c.method === 'PATCH')).toMatchObject({ body: { auto_confirm: true, auto_cap: '500000.00' } }));
    });

    it('sin conectar explica qué hace, y a quien no administra le dice a quién pedírselo', async () => {
        answer(settings({ boxes: [], senders: [] }), []);
        show();
        await screen.findByText('Entérate aquí cuando te transfieran');
        expect(screen.getByRole('button', { name: 'Conectar los avisos' })).toBeTruthy();
        cleanup();
        answer(settings({ boxes: [], senders: [], can: { manage: false, see_all: false } }), []);
        show();
        await screen.findByText('Entérate aquí cuando te transfieran');
        expect(screen.queryByRole('button', { name: 'Conectar los avisos' })).toBeNull();
    });
});

describe('«Avisó el banco» en el chat', () => {
    it('sale solo si hay un pago que parece de quien escribe, y se confirma ahí', async () => {
        const user = userEvent.setup();
        answer(settings(), [payment()], (u) => (u.endsWith('/bpa_1/confirm') ? [200, { data: payment({ state: 'confirmed', outcome: 'paid' }), notice: null }] : null));
        show(<ChatBankCard conversationId="cnv_1" />);
        const card = await screen.findByTestId('chat-bank');
        expect(card.textContent).toContain('Pedido #1043');
        await user.click(within(card).getByRole('button', { name: 'Confirmar' }));
        await waitFor(() => expect(posted('/confirm')).toEqual({ kind: 'order', id: 'ord_1' }));
        cleanup();
        calls = [];
        answer(settings(), []);
        show(<ChatBankCard conversationId="cnv_1" />);
        await waitFor(() => expect(calls).toHaveLength(1));
        expect(screen.queryByTestId('chat-bank')).toBeNull();
    });
});
