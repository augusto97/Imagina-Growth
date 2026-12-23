import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { chargesKey } from '@/features/charges/charges';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AppointmentPanel } from './AppointmentPanel';
import { refundPlan } from './model';
import type { Appointment, AppointmentDetail, AppointmentPayment, AppointmentReturnable, BalanceDetail, BookingOverview } from './types';

/* «Ya la devolví» de una cita cancelada, con cuánto se devolvió (0.85.0, docs/diseno/anticipos-citas.md §5.4): todo, una parte o nada más. */

const OWNER = ['viewWorkspace', 'useInbox', 'useLeads', 'editContacts', 'viewAllContacts', 'manageServices'];
const AGENT = ['viewWorkspace', 'useInbox', 'useLeads'];
const tz = 'America/Bogota';
const REFUNDED = '/api/w/ws_1/bookings/appointments/ap_1/refunded';

const overview = { services: [], staff: [], availability: [], timezone: tz, calendars: { google: false, microsoft: false }, settings: {} } as unknown as BookingOverview;
const payment: AppointmentPayment = { status: 'refund_due', amount: '80000.00', refunded: null, currency: 'COP', provider: 'Mercado Pago', method: 'PSE', paid_at: '2026-12-07T12:32:00Z', payment_id: '9001' };
const entered = (kind: string, amount: string, over: Partial<AppointmentPayment> = {}) => ({ ...payment, status: 'paid' as const, kind, amount, ...over });
const returnable = (returned: string, left: string, payments = [entered('deposit', left)]): AppointmentReturnable => ({ total: (Number(returned) + Number(left)).toFixed(2), returned, left, currency: 'COP', payments });

const base: Appointment = {
    id: 'ap_1', status: 'cancelled', channel: 'page', starts_at: '2026-12-09T15:00:00Z', ends_at: '2026-12-09T16:00:00Z',
    service: { id: 'bs_1', name: 'Clase por horas', location: 'onsite', color: null }, staff_id: null,
    contact: { id: 'ct_2', name: 'Andrea Gil', email: null, phone: null }, lead_id: null, calendar_synced: false, payment_status: 'refund_due', balance: null,
};

/** La ficha de una cita cancelada; de fábrica, los $80.000 están por devolver. */
function open(detail: Partial<AppointmentDetail> = {}, abilities = OWNER) {
    const data = { ...base, notes: null, answers: [], created_at: null, location_detail: null, manage_url: null, meeting: null, meeting_issue: null, payment, refund: null, returnable: returnable('0.00', '80000.00'), ...detail };
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/bookings/appointments/') ? data : { data: [] }));
    const post = vi.spyOn(api, 'post').mockResolvedValue({ ...base, payment_status: 'paid' });
    const workspace = { id: 'ws_1', name: 'Imagina', country: 'CO', timezone: tz, currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const wrap = (node: ReactNode) => (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
    render(wrap(<AppointmentPanel appointment={{ ...base, payment_status: data.payment_status }} data={overview} tz={tz} today="2026-12-07" color="#000" onClose={() => undefined} />));
    return { post, client };
}
const press = async (user: ReturnType<typeof userEvent.setup>, name: string) => user.click(await screen.findByRole('button', { name }));
const ask = async (name: string) => within(await screen.findByRole('alertdialog', { name }));

beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-07T13:00:00Z') });
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('cuánto se devolvió', () => {
    it('todo viene elegido: no hay que escribir nada y dice dónde devolverlo primero', async () => {
        const user = userEvent.setup();
        const { post, client } = open();
        const refresh = vi.spyOn(client, 'invalidateQueries');
        await press(user, 'Ya la devolví');
        const dialog = await ask('¿Cuánto le devolviste a Andrea Gil?');
        expect(dialog.getByText('Devuélvele el dinero primero en Mercado Pago, con el pago 9001. Aquí solo queda anotado.')).toBeInTheDocument();
        expect(dialog.getByRole('radio', { name: /^Todo: \$80\.000/ })).toBeChecked();
        expect(dialog.queryByRole('textbox')).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Anotar la devolución' }));
        expect(post).toHaveBeenCalledWith(REFUNDED, { expected: '80000.00' });
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        // «Cobros» también se vuelve a leer: es el mismo dinero.
        expect(refresh).toHaveBeenCalledWith({ queryKey: chargesKey('ws_1') });
    });

    it('con una parte dice cuánto te quedas y que sigue en tus ventas', async () => {
        const user = userEvent.setup();
        const { post } = open();
        await press(user, 'Ya la devolví');
        const dialog = await ask('¿Cuánto le devolviste a Andrea Gil?');
        await user.click(dialog.getByRole('radio', { name: /^Una parte/ }));
        const field = dialog.getByRole('textbox', { name: 'Cuánto le devolviste (COP)' });
        expect(dialog.getByText('Lo más que puedes anotar es $80.000.')).toBeInTheDocument();
        await user.type(field, '60.000');
        expect(dialog.getByText('Te quedas con $20.000, que siguen en tus ventas.')).toBeInTheDocument();
        expect(field).toHaveAccessibleDescription(/Te quedas con \$20\.000/);
        await user.click(dialog.getByRole('button', { name: 'Anotar la devolución' }));
        expect(post).toHaveBeenCalledWith(REFUNDED, { amount: '60000', expected: '80000.00' });
    });

    it('no deja anotar 0, más de lo que pagó ni algo que no es un valor', async () => {
        const user = userEvent.setup();
        const { post } = open();
        await press(user, 'Ya la devolví');
        const dialog = await ask('¿Cuánto le devolviste a Andrea Gil?');
        await user.click(dialog.getByRole('radio', { name: /^Una parte/ }));
        const field = dialog.getByRole('textbox', { name: 'Cuánto le devolviste (COP)' });
        const submit = dialog.getByRole('button', { name: 'Anotar la devolución' });
        const tries: [string, string][] = [['', 'Escribe cuánto le devolviste.'], ['0', 'Escribe cuánto le devolviste.'], ['80.001', 'Lo más que puedes anotar es $80.000.'], ['1.2.3', 'Escribe cuánto le devolviste.']];
        for (const [text, says] of tries) {
            await user.clear(field);
            if (text !== '') await user.type(field, text);
            await user.click(submit);
            expect(dialog.getByRole('alert')).toHaveTextContent(says);
            expect(field).toHaveAttribute('aria-invalid', 'true');
        }
        expect(post).not.toHaveBeenCalled();
        // Los centavos no existen en pesos: va lo mismo que se ve debajo del campo.
        await user.clear(field);
        await user.type(field, '59999,60');
        expect(dialog.queryByRole('alert')).toBeNull();
        expect(dialog.getByText('= $60.000')).toBeInTheDocument();
        await user.click(submit);
        expect(post).toHaveBeenCalledWith(REFUNDED, { amount: '60000', expected: '80000.00' });
    });

    it('escribir todo lo que pagó es lo mismo que «Todo»', async () => {
        const user = userEvent.setup();
        const { post } = open();
        await press(user, 'Ya la devolví');
        const dialog = await ask('¿Cuánto le devolviste a Andrea Gil?');
        await user.click(dialog.getByRole('radio', { name: /^Una parte/ }));
        await user.type(dialog.getByRole('textbox', { name: 'Cuánto le devolviste (COP)' }), '80000');
        expect(dialog.queryByText(/Te quedas con/)).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Anotar la devolución' }));
        expect(post).toHaveBeenCalledWith(REFUNDED, { expected: '80000.00' });
    });

    it('si la cita cambió mientras tanto, lo dice ahí mismo y no se cierra', async () => {
        const user = userEvent.setup();
        const { post } = open();
        const says = 'Esta cita cambió mientras la mirabas: ya se le devolvieron $30.000 y quedan $50.000. Revísala antes de marcarla otra vez.';
        post.mockRejectedValue(new ApiError(422, 'validation', says, { status: says }));
        await press(user, 'Ya la devolví');
        const dialog = await ask('¿Cuánto le devolviste a Andrea Gil?');
        await user.click(dialog.getByRole('button', { name: 'Anotar la devolución' }));
        expect(await dialog.findByRole('alert')).toHaveTextContent(says);
        // Al cambiar algo, el error de antes se va.
        await user.click(dialog.getByRole('radio', { name: /^Una parte/ }));
        expect(dialog.queryByRole('alert')).toBeNull();
    });

    it('quien no administra ve en qué va, pero no la puede marcar', async () => {
        open({}, AGENT);
        expect(await screen.findByText(/Hay que devolverle \$80\.000/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Ya la devolví' })).toBeNull();
        cleanup();
        open({ payment: { ...payment, amount: '20000.00', refunded: '60000.00' }, returnable: returnable('60000.00', '20000.00') }, AGENT);
        expect(await screen.findByText('Faltan $20.000 por devolver.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Cerrar la devolución' })).toBeNull();
    });
});

describe('cuando ya se devolvió una parte', () => {
    it('por la pasarela: pregunta qué pasa con lo que queda, sin elegir por la persona', async () => {
        const user = userEvent.setup();
        const { post } = open({ payment: { ...payment, amount: '20000.00', refunded: '60000.00' }, returnable: returnable('60000.00', '20000.00') });
        expect(await screen.findByText('Se le devolvieron $60.000: quedan $20.000.')).toBeInTheDocument();
        expect(screen.getByText('Faltan $20.000 por devolver. Si te los quedas, cierra la devolución.')).toBeInTheDocument();
        await press(user, 'Cerrar la devolución');
        const dialog = await ask('¿Qué pasa con los $20.000 que quedan?');
        expect(dialog.getByText(/^Ya se le devolvieron \$60\.000 de \$80\.000\./)).toBeInTheDocument();
        for (const option of dialog.getAllByRole('radio')) expect(option).not.toBeChecked();
        const submit = () => dialog.getByRole('button', { name: /^(Anotar|Cerrar) la devolución$/ });
        expect(submit()).toBeDisabled();
        await user.click(dialog.getByRole('radio', { name: /^También se los devolví/ }));
        expect(submit()).toHaveTextContent('Anotar la devolución');
        await user.click(dialog.getByRole('radio', { name: /^Me quedo con ellos/ }));
        await user.click(submit());
        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(REFUNDED, { keep: true, expected: '20000.00' });
    });

    it('ya cerrada: dice cuánto se devolvió y que lo demás es del negocio, y deja anotar otra', async () => {
        const user = userEvent.setup();
        const { post } = open({ payment_status: 'paid', payment: { ...payment, status: 'paid', amount: '20000.00', refunded: '60000.00' }, returnable: returnable('60000.00', '20000.00') });
        expect(await screen.findByText('Devuelto en parte')).toBeInTheDocument();
        expect(screen.getByText('Se le devolvieron $60.000: quedan $20.000.')).toBeInTheDocument();
        expect(screen.getByText('Lo que quedó sigue en tus ventas.')).toBeInTheDocument();
        expect(screen.queryByText(/no se devuelve|Pagada/)).toBeNull();
        await press(user, 'Anotar otra devolución');
        const dialog = await ask('¿Cuánto más le devolviste a Andrea Gil?');
        expect(dialog.getByRole('radio', { name: /^Todo lo que quedaba: \$20\.000/ })).toBeChecked();
        await user.click(dialog.getByRole('radio', { name: /^Una parte/ }));
        await user.type(dialog.getByRole('textbox', { name: 'Cuánto le devolviste (COP)' }), '5000');
        expect(dialog.getByText('Te quedas con $15.000, que siguen en tus ventas.')).toBeInTheDocument();
        await user.click(dialog.getByRole('button', { name: 'Anotar la devolución' }));
        expect(post).toHaveBeenCalledWith(REFUNDED, { amount: '5000', expected: '20000.00' });
    });

    it('una cita que no se devolvió se puede marcar después', async () => {
        const user = userEvent.setup();
        open({ payment_status: 'paid', payment: { ...payment, status: 'paid' } });
        expect(await screen.findByText('El pago no se devuelve: canceló fuera del plazo o así lo decidieron.')).toBeInTheDocument();
        await press(user, 'Ya la devolví');
        expect((await ask('¿Cuánto le devolviste a Andrea Gil?')).getByRole('radio', { name: /^Todo/ })).toBeChecked();
    });

    it('devuelta del todo, ya no hay nada que marcar', async () => {
        open({ payment_status: 'refunded', payment: { ...payment, status: 'refunded' }, returnable: null });
        expect(await screen.findByText('Le devolvieron $80.000.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /devolv|devolución/i })).toBeNull();
    });
});

describe('con varios pagos', () => {
    const payments = [entered('balance', '36000.00', { payment_id: '9002' }), entered('balance', '20000.00', { provider: 'En el negocio', payment_id: null }), entered('deposit', '24000.00')];
    const balance: BalanceDetail = {
        total: '80000.00', reserved: '24000.00', paid: '80000.00', due: '0.00', waived: '0.00', currency: 'COP', link: null, can_charge: false, can_record: false, can_waive: false,
        payments: [{ id: 'pyl_2', status: 'paid', manual: false, amount: '36000.00', extra: '0.00', currency: 'COP', provider_label: 'Mercado Pago', method: 'PSE', payment_id: '9002', paid_at: null, by: null, note: null, can_undo: false }],
    };

    it('sale del último al que reservó la cita', () => {
        const plan = (amount: number) => refundPlan(payments, amount).map((x) => [x.payment.payment_id, x.amount]);
        expect(plan(80000)).toEqual([['9002', 36000], [null, 20000], ['9001', 24000]]);
        expect(plan(70000)).toEqual([['9002', 36000], [null, 20000], ['9001', 14000]]);
        expect(plan(10000)).toEqual([['9002', 10000]]);
        expect(refundPlan([entered('deposit', '99.90'), entered('balance', '0.20')], 100).map((x) => x.amount)).toEqual([99.9, 0.1]);
        expect(plan(0)).toEqual([]);
    });

    it('el diálogo dice cuánto devolver en cada pago', async () => {
        const user = userEvent.setup();
        open({ balance, payment: { ...payment, amount: '24000.00' }, returnable: returnable('0.00', '80000.00', payments) });
        await press(user, 'Ya la devolví');
        const dialog = await ask('¿Cuánto le devolviste a Andrea Gil?');
        expect(dialog.getByText('Devuélvele el dinero primero, por donde te pagó. Aquí solo queda anotado.')).toBeInTheDocument();
        const rows = () => within(dialog.getByRole('list', { name: 'Devuélvelo por donde entró' })).getAllByRole('listitem').map((x) => x.textContent);
        expect(rows()).toEqual(['Saldo: $36.000 · Mercado Pago · Pago 9002', 'Saldo: $20.000 · En el negocio', 'Anticipo: $24.000 · Mercado Pago · Pago 9001']);
        await user.click(dialog.getByRole('radio', { name: /^Una parte/ }));
        expect(dialog.queryByRole('list')).toBeNull();
        await user.type(dialog.getByRole('textbox', { name: 'Cuánto le devolviste (COP)' }), '40000');
        expect(rows()).toEqual(['Saldo: $36.000 · Mercado Pago · Pago 9002', 'Saldo: $4.000 · En el negocio']);
    });

    it('después de una parte, la ficha no dice que pagó menos sino cuánto se le devolvió', async () => {
        open({ payment_status: 'paid', balance: { ...balance, paid: '40000.00' }, payment: { ...payment, status: 'paid', amount: '24000.00' }, returnable: returnable('40000.00', '40000.00', payments.slice(1)) });
        expect(await screen.findByText('Se le devolvieron $40.000 de $80.000: quedan $40.000.')).toBeInTheDocument();
        expect(screen.getByText('Lo que quedó sigue en tus ventas.')).toBeInTheDocument();
        expect(screen.queryByText(/^Pagó|no se devuelve/)).toBeNull();
        expect(screen.getByRole('button', { name: 'Anotar otra devolución' })).toBeInTheDocument();
    });
});
