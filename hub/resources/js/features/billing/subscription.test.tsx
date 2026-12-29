import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import type { BillingOverview, PlanInfo, Subscription, SubscriptionOption } from './api';
import { BillingPage } from './BillingPage';
import { alreadySubscribed, awaitingGateway, canSubscribe, invoiceTone, quoteFacts, subscriptionLive, subscriptionView } from './model';

/* Cobro automático y pago en línea en «Plan y facturación» (0.74.0, modulos.md M21). */

const NOW = new Date('2027-03-10T15:00:00Z');

const plan = (id: string, name: string, usd: string, cop: string): PlanInfo => ({ id, name, metric: 'contacts', included: 100, either: true, modules: ['analytics'], limits: {}, price_usd: usd, price_cop: cop });
const FREE = plan('diagnostico', 'Diagnóstico', '0', '0');
const CHAT = plan('conversaciones', 'Conversaciones', '59', '239000');
const GROW = plan('crecimiento', 'Crecimiento', '145', '499000');

function sub(over: Partial<Subscription> = {}): Subscription {
    return {
        id: 'bsub_1', provider: 'mercadopago', test: false, status: 'active', plan_id: 'conversaciones', cycle: 'monthly', currency: 'COP', amount: '239000.00', businesses: 1,
        start_at: null, apply_at: null, next_charge_at: '2027-04-10T15:00:00Z', last_charge_at: '2027-03-10T15:00:00Z', failed_at: null, retrying: false, failed_reason: null,
        cancel_mode: null, cancel_reason: null, cancelled_at: null, ends_at: null, created_at: '2027-03-10T15:00:00Z', ...over,
    };
}

function option(over: Partial<SubscriptionOption> = {}): SubscriptionOption {
    return {
        plan_id: 'crecimiento', plan: 'Crecimiento', cycle: 'monthly', provider: 'mercadopago', label: 'Mercado Pago', test: false, currency: 'COP', amount: '499000.00', months: 1, businesses: 1, extras: 0,
        lines: [{ concept: 'Plan Crecimiento', quantity: 1, unit_price: '499000.00' }], start_at: null, apply_at: null, paid_by: null, adjustment: null, replaces: false, ...over,
    };
}

function overview(over: Partial<BillingOverview> = {}): BillingOverview {
    return {
        account: { name: 'Pinturas', billing_status: 'active', billing_cycle: 'monthly', paid_until: null, grace_ends_at: null, trial_ends_at: null },
        plan: CHAT, plan_source: 'assigned', annual_discount_pct: 20, usage: { period: '2027-03', computed_at: '2027-03-10T10:00:00Z', meters: [] }, modules: [], plans: [FREE, CHAT, GROW],
        pending_request: null, invoices: [], can_manage_billing: true, subscription: null, can_end_plan: true,
        gateways: [{ key: 'mercadopago', label: 'Mercado Pago', test: false }, { key: 'paypal', label: 'PayPal', test: false }], ...over,
    };
}

const ws = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageBilling'] } as unknown as Workspace;
const assign = vi.fn();

function show(data: BillingOverview, url = '/facturacion') {
    vi.spyOn(api, 'get').mockResolvedValue(data);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace: ws, me: { user: { email: 'duena@pinturas.co' } } as unknown as Me }}>
                <MemoryRouter initialEntries={[url]}>
                    <BillingPage />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    vi.stubGlobal('location', { href: 'http://localhost/', origin: 'http://localhost', pathname: '/', search: '', hash: '', assign });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    assign.mockReset();
});

describe('qué se dice del cobro automático', () => {
    it.each([
        [null, 'offer'],
        [sub({ status: 'expired' }), 'offer'],
        [sub({ status: 'pending' }), 'pending'],
        [sub(), 'active'],
        [sub({ last_charge_at: null, start_at: '2027-04-01T00:00:00Z' }), 'scheduled'],
        [sub({ last_charge_at: null, start_at: '2027-03-01T00:00:00Z' }), 'active'],
        [sub({ status: 'past_due', retrying: true }), 'retrying'],
        [sub({ status: 'past_due' }), 'failed'],
        [sub({ status: 'cancelled', cancel_mode: 'plan', ends_at: '2027-04-10T00:00:00Z' }), 'ending_plan'],
        [sub({ status: 'cancelled', cancel_mode: 'invoices', ends_at: '2027-04-10T00:00:00Z' }), 'to_invoices'],
        [sub({ status: 'cancelled', cancel_mode: 'invoices', ends_at: '2027-03-01T00:00:00Z' }), 'off'],
    ] as const)('estado %#', (s, view) => {
        expect(subscriptionView(s, NOW)).toBe(view);
    });

    it('solo ofrece pagar en línea un plan con precio, a quien maneja la facturación y con una pasarela', () => {
        expect(canSubscribe(overview(), CHAT)).toBe(true);
        expect(canSubscribe(overview(), FREE)).toBe(false);
        expect(canSubscribe(overview({ gateways: [] }), CHAT)).toBe(false);
        expect(canSubscribe(overview({ can_manage_billing: false }), CHAT)).toBe(false);
        expect(alreadySubscribed(sub(), 'conversaciones', 'monthly')).toBe(true);
        expect(alreadySubscribed(sub(), 'conversaciones', 'annual')).toBe(false);
        expect(alreadySubscribed(sub({ status: 'cancelled' }), 'conversaciones', 'monthly')).toBe(false);
        expect(subscriptionLive(sub({ status: 'past_due' }))).toBe(true);
        expect(awaitingGateway(sub({ status: 'pending' }), 'bsub_1')).toBe(true);
        expect(awaitingGateway(sub(), 'bsub_1')).toBe(false);
        expect(invoiceTone('refunded')).toBe('outline');
    });

    it('dice cuándo se cobra, desde cuándo rige el plan, la diferencia y que reemplaza al de ahora', () => {
        expect(quoteFacts(option(), true, 'COP')).toEqual(['charge_now', 'plan_now']);
        expect(quoteFacts(option(), false, 'COP')).toEqual(['charge_now']);
        expect(quoteFacts(option({ start_at: '2027-04-01T00:00:00Z', apply_at: '2027-04-01T00:00:00Z', replaces: true }), true, 'COP')).toEqual(['charge_later', 'plan_later', 'replaces']);
        expect(quoteFacts(option({ start_at: '2027-04-01T00:00:00Z', adjustment: '180000.00', currency: 'USD' }), true, 'COP')).toEqual(['charge_later', 'plan_now', 'adjustment', 'currency']);
    });
});

describe('pagar un plan en línea', () => {
    it('muestra el valor y cuándo se cobra, pide el correo de Mercado Pago y lleva a autorizarlo', async () => {
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) =>
            Promise.resolve(url.endsWith('/quote') ? { options: [option(), option({ provider: 'paypal', label: 'PayPal', currency: 'USD', amount: '145.00' })] } : { id: 'bsub_9', url: 'https://www.mercadopago.com.co/subscriptions/checkout?id=9' }),
        );
        show(overview());
        const buttons = await screen.findAllByRole('button', { name: /^Elegir este plan: / });
        fireEvent.click(buttons[1] as HTMLElement);
        const dialog = await screen.findByRole('dialog');
        expect(await within(dialog).findByText(formatMoney('499000.00', 'COP', 'es-CO'))).toBeTruthy();
        expect(within(dialog).getByText('El primer cobro es hoy, al autorizarlo.')).toBeTruthy();
        const go = within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Continuar a Mercado Pago' });
        expect(go.disabled).toBe(true);
        fireEvent.change(within(dialog).getByLabelText('Correo de tu cuenta de Mercado Pago'), { target: { value: ' paga@correo.co ' } });
        fireEvent.click(go);
        await waitFor(() => expect(assign).toHaveBeenCalledWith('https://www.mercadopago.com.co/subscriptions/checkout?id=9'));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/billing/subscription', { plan_id: 'crecimiento', cycle: 'monthly', provider: 'mercadopago', amount: '499000.00', payer_email: 'paga@correo.co' });
    });

    it('con PayPal muestra los dólares y no pide el correo; si el valor cambió, lo vuelve a consultar', async () => {
        let quotes = 0;
        vi.spyOn(api, 'post').mockImplementation((url: string) => {
            if (url.endsWith('/quote')) {
                quotes++;
                return Promise.resolve({ options: [option(), option({ provider: 'paypal', label: 'PayPal', currency: 'USD', amount: '145.00' })] });
            }
            return Promise.reject(new ApiError(409, 'http', 'El valor cambió.', {}, { reason: 'amount_changed' }));
        });
        show(overview());
        fireEvent.click((await screen.findAllByRole('button', { name: /^Elegir este plan: / }))[1] as HTMLElement);
        const dialog = await screen.findByRole('dialog');
        fireEvent.click(await within(dialog).findByRole('radio', { name: /PayPal/ }));
        expect(within(dialog).getByText(formatMoney('145.00', 'USD', 'es-CO'))).toBeTruthy();
        expect(within(dialog).queryByLabelText('Correo de tu cuenta de Mercado Pago')).toBeNull();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Continuar a PayPal' }));
        await waitFor(() => expect(quotes).toBe(2));
        expect(assign).not.toHaveBeenCalled();
    });

    it('sin pasarelas se sigue pidiendo el plan al equipo y no aparece el cobro automático', async () => {
        show(overview({ gateways: [] }));
        expect((await screen.findAllByRole('button', { name: /^Pedir este plan: / })).length).toBeGreaterThan(0);
        expect(screen.queryByText('Cobro automático')).toBeNull();
        expect(screen.queryByRole('button', { name: /^Elegir este plan: / })).toBeNull();
    });
});

describe('el cobro automático activo', () => {
    it('dice cuánto y cuándo cobra, y al cancelar deja elegir si sigue con el plan', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ subscription: null });
        show(overview({ subscription: sub() }));
        expect(await screen.findByText(/se renueva solo con Mercado Pago\. El próximo cobro es el 10 de abr/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
        const dialog = await screen.findByRole('alertdialog');
        fireEvent.click(within(dialog).getByRole('radio', { name: /Dejar el plan Conversaciones/ }));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Dejar el plan' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/billing/subscription/cancel', { mode: 'plan' }));
    });

    it('elegir un plan sin precio es cancelar el cobro y dejar el plan', async () => {
        show(overview({ subscription: sub() }));
        fireEvent.click((await screen.findAllByRole('button', { name: /^Elegir este plan: / }))[0] as HTMLElement);
        const dialog = await screen.findByRole('alertdialog');
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /Dejar el plan Conversaciones/ }).checked).toBe(true);
    });

    it('si el cobro falló lo dice y ofrece cambiar el medio de pago', async () => {
        show(overview({ subscription: sub({ status: 'past_due', failed_at: '2027-03-09T15:00:00Z', failed_reason: 'no tenía cupo o saldo suficiente' }) }));
        expect(await screen.findByText('No se pudo cobrar')).toBeTruthy();
        expect(screen.getByText('Motivo: no tenía cupo o saldo suficiente.')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Cambiar medio de pago' })).toBeTruthy();
    });

    it('al volver de la pasarela consulta si ya quedó activo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ subscription: sub() });
        show(overview({ subscription: sub() }), '/facturacion?suscripcion=bsub_1');
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/billing/subscription/refresh'));
        expect(post).toHaveBeenCalledTimes(1);
    });
});
