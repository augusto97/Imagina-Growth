import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import { type CollectionsData, type PlatformPayment, type PlatformSubscription, monthlyRecurring } from './collections';
import { CollectionsTab } from './CollectionsTab';
import { PaymentsPanel } from './PaymentsSettings';
import type { SettingField, SettingsSection } from './settings-api';

/* Plataforma → Cobros y Ajustes → Cobros en línea (0.74.0, modulos.md M21). */

const sub = (over: Partial<PlatformSubscription> = {}): PlatformSubscription => ({
    id: 'bsub_1', provider: 'mercadopago', test: false, status: 'active', plan_id: 'conversaciones', cycle: 'monthly', currency: 'COP', amount: '239000.00', businesses: 1,
    start_at: null, apply_at: null, next_charge_at: '2027-04-10T15:00:00Z', last_charge_at: '2027-03-10T15:00:00Z', failed_at: null, retrying: false, failed_reason: null, missing_since: null, cancel_mode: null, cancel_reason: null,
    cancelled_at: null, ends_at: null, created_at: null, account_id: 'acc_1', account: 'Pinturas', plan: 'Conversaciones', stopping: false, last_synced_at: null, ...over,
});
const payment = (over: Partial<PlatformPayment> = {}): PlatformPayment => ({
    id: 'bpay_1', provider: 'paypal', kind: 'payment', status: 'approved', amount: '59.00', refunded: null, currency: 'USD', method: null, review: null, test: false, reference: '3C67', paid_at: '2027-03-10T15:00:00Z',
    created_at: null, account_id: 'acc_1', account: 'Pinturas', invoice: 'IGR-2027-0001', ...over,
});

const ws = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP' } as unknown as Workspace;

function wrap(ui: React.ReactNode) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: ws, me: {} as Me }}>
                <MemoryRouter>{ui}</MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Plataforma → Cobros', () => {
    it('suma lo que entra solo cada mes por moneda, sin las canceladas ni las de prueba', () => {
        expect(monthlyRecurring([sub(), sub({ cycle: 'annual', amount: '2294400.00' }), sub({ currency: 'USD', amount: '59.00', status: 'past_due' }), sub({ status: 'cancelled' }), sub({ test: true })])).toEqual([
            { currency: 'COP', amount: '430200.00' },
            { currency: 'USD', amount: '59.00' },
        ]);
    });

    it('sin pasarelas lleva a los ajustes', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ gateways: [], subscriptions: [], review: [], payments: [] } satisfies CollectionsData);
        wrap(<CollectionsTab />);
        expect(await screen.findByText('Todavía no cobras en línea')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ajustes de cobro' }).getAttribute('href')).toContain('seccion=payments');
    });

    it('muestra quién paga solo, los pagos por revisar con su motivo, y cancela con confirmación', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            gateways: [{ key: 'mercadopago', label: 'Mercado Pago', test: false }], subscriptions: [sub(), sub({ id: 'bsub_2', account: 'Dental', status: 'cancelled', stopping: true, cancel_mode: 'invoices' })],
            review: [payment({ id: 'bpay_9', review: 'duplicate' })], payments: [payment()],
        } satisfies CollectionsData);
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        wrap(<CollectionsTab />);
        expect(await screen.findByText('1 cliente con cobro automático')).toBeTruthy();
        expect(screen.getByText('La factura ya estaba pagada: este pago está repetido.')).toBeTruthy();
        expect(screen.getByText('Confirmando con la pasarela que no cobre más')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Ya lo revisé' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/payments/bpay_9/reviewed'));
        fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
        const dialog = await screen.findByRole('alertdialog');
        expect(within(dialog).getByText('¿Cancelar el cobro automático de Pinturas?')).toBeTruthy();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Cancelar el cobro' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/subscriptions/bsub_1/cancel'));
    });

    it('dice qué cobro no llegó, por qué falló otro y cuánto se devolvió', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            gateways: [{ key: 'mercadopago', label: 'Mercado Pago', test: false }],
            subscriptions: [sub({ missing_since: '2027-04-10T15:00:00Z' }), sub({ id: 'bsub_2', status: 'past_due', failed_at: '2027-04-10T15:00:00Z', failed_reason: 'no tenía cupo o saldo suficiente' })],
            review: [payment({ id: 'bpay_9', review: 'partial', refunded: '10.00' })], payments: [payment({ refunded: '10.00' })],
        } satisfies CollectionsData);
        wrap(<CollectionsTab />);
        expect(await screen.findByText(/No llegó el cobro del .*: míralo en la pasarela/)).toBeTruthy();
        expect(screen.getByText(/Falló el .*: no tenía cupo o saldo suficiente/)).toBeTruthy();
        expect(screen.getByText(/Se devolvieron .*10.*La factura sigue pagada/)).toBeTruthy();
        expect(screen.getByText(/10.* devueltos/)).toBeTruthy();
    });
});

describe('Ajustes → Cobros en línea', () => {
    const field = (key: string, configured: boolean): SettingField => ({ key, type: 'text', options: null, min: null, max: null, generate: null, value: null, fallback: null, source: null, configured, hint: null });
    const section = (paypal: boolean): SettingsSection => ({
        key: 'payments',
        fields: [field('mercadopago_webhook_secret', false), field('paypal_webhook_id', paypal)],
        info: {
            configured: true,
            gateways: {
                mercadopago: { configured: true, test: false, webhook_url: 'https://x/webhooks/cobros/mercadopago', last_webhook_at: null },
                paypal: { configured: paypal, test: true, webhook_url: 'https://x/webhooks/cobros/paypal', last_webhook_at: '2027-03-10T15:00:00Z' },
            },
        },
    });

    it('dice qué falta y prueba cada pasarela con el resultado a la vista', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValueOnce({ ok: true, provider: 'mercadopago', name: 'IMAGINAGROWTH', currency: 'COP', test: false });
        wrap(<PaymentsPanel section={section(false)} dirty={false} />);
        expect(screen.getByText('Faltan los avisos')).toBeTruthy();
        expect(screen.getByText('Sin conectar')).toBeTruthy();
        const [mp, pp] = screen.getAllByRole<HTMLButtonElement>('button', { name: 'Probar' });
        expect(pp?.disabled).toBe(true);
        fireEvent.click(mp as HTMLElement);
        expect(await screen.findByText('Las llaves funcionan. Cuenta: IMAGINAGROWTH, cobra en COP.')).toBeTruthy();
        expect(post).toHaveBeenCalledWith('/api/platform/settings/payments/test', { provider: 'mercadopago' });
        post.mockRejectedValueOnce(new ApiError(422, 'validation', 'La llave no sirve.', {}, { ok: false, provider: 'mercadopago', message: 'La llave no sirve.' }));
        fireEvent.click(mp as HTMLElement);
        expect(await screen.findByText('La llave no sirve.')).toBeTruthy();
    });

    it('activa los avisos de PayPal y no deja probar con cambios sin guardar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sections: [] });
        wrap(<PaymentsPanel section={section(true)} dirty={false} />);
        fireEvent.click(screen.getByRole('button', { name: 'Revisar los avisos' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/settings/payments/paypal-webhook', {}));
        cleanup();
        wrap(<PaymentsPanel section={section(true)} dirty />);
        expect(screen.getAllByRole<HTMLButtonElement>('button', { name: 'Probar' }).every((b) => b.disabled)).toBe(true);
        expect(screen.getByText('Guarda los cambios para probarlos.')).toBeTruthy();
    });
});
