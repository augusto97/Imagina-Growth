import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { MonthBillingDialog } from './MonthBilling';
import { type MonthBillingPreview, billingPeriods, skippedReasons } from './monthBilling';

/*
 * Facturar el mes en lote desde la consola de la plataforma (0.34.0, revisión de módulos A14, modulos.md M21).
 */

function preview(over: Partial<MonthBillingPreview> = {}): MonthBillingPreview {
    return {
        period: '2027-01',
        accounts: [
            { id: 'acc_1', name: 'Café La Montaña', plan: 'Plan Conversaciones', quantity: 2, currency: 'COP', total: '478000.00' },
            { id: 'acc_2', name: 'Dental Sonrisa', plan: 'Plan Tienda · Inicio', quantity: 1, currency: 'USD', total: '49.00' },
        ],
        totals: [
            { currency: 'COP', amount: '478000.00' },
            { currency: 'USD', amount: '49.00' },
        ],
        skipped: { invoiced: 1, trial: 2, suspended: 0, without_plan: 0, free: 0, annual: 0, subscription: 0 },
        ...over,
    };
}

function show(data: MonthBillingPreview, onClose = vi.fn()) {
    vi.spyOn(api, 'get').mockResolvedValue(data);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MonthBillingDialog onClose={onClose} now={new Date(2027, 0, 12)} />
        </QueryClientProvider>,
    );
    return onClose;
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica del lote', () => {
    it('ofrece el mes actual y los dos anteriores, aun al cambiar de año', () => {
        expect(billingPeriods(new Date(2027, 0, 12))).toEqual(['2027-01', '2026-12', '2026-11']);
        expect(billingPeriods(new Date(2027, 5, 30), 2)).toEqual(['2027-06', '2027-05']);
    });

    it('solo dice los motivos con cuentas, en orden', () => {
        expect(skippedReasons({ trial: 2, invoiced: 1, free: 0 })).toEqual([
            { reason: 'invoiced', count: 1 },
            { reason: 'trial', count: 2 },
        ]);
        expect(skippedReasons({})).toEqual([]);
        expect(skippedReasons({ annual: 1 })).toEqual([{ reason: 'annual', count: 1 }]);
    });
});

describe('MonthBillingDialog', () => {
    it('muestra a quién se factura, el total por moneda y a quién no', async () => {
        show(preview());

        expect(await screen.findByText('Café La Montaña')).toBeTruthy();
        expect(screen.getByText('Plan Conversaciones · 2 negocios')).toBeTruthy();
        expect(screen.getByText(`2 facturas por ${formatMoney('478000.00', 'COP')} + ${formatMoney('49.00', 'USD')}`)).toBeTruthy();
        expect(screen.getByText('1 cliente ya tiene su factura de ese mes')).toBeTruthy();
        expect(screen.getByText('2 clientes están en prueba')).toBeTruthy();
        expect(screen.queryByText(/está suspendido|están suspendidos/)).toBeNull();
        expect(api.get).toHaveBeenCalledWith('/api/platform/invoices/batch?period=2027-01', expect.anything());
    });

    it('crea las facturas del mes elegido, en borrador o enviadas', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ period: '2027-01', created: 2, numbers: ['IGR-2027-0001', 'IGR-2027-0002'], skipped: {} });
        const onClose = show(preview());

        await screen.findByText('Café La Montaña');
        fireEvent.click(screen.getByRole('checkbox'));
        fireEvent.click(screen.getByRole('button', { name: 'Crear y enviar 2 facturas' }));

        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/invoices/batch', { period: '2027-01', send: true }));
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });

    it('sin nada nuevo no deja confirmar', async () => {
        show(preview({ accounts: [], totals: [], skipped: { invoiced: 3, trial: 0, suspended: 0, without_plan: 0, free: 0, annual: 0, subscription: 0 } }));

        expect(await screen.findByText('No hay nada nuevo para facturar en ese mes.')).toBeTruthy();
        expect(screen.getByText('3 clientes ya tienen su factura de ese mes')).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Crear 0 facturas en borrador' }).disabled).toBe(true);
    });
});
