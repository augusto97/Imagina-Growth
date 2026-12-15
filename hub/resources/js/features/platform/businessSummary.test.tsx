import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import { api } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { BusinessSummary } from './BusinessSummary';
import { type PlatformSummary, billingParts, moneyLine, payingAccounts } from './summary';

/*
 * Resumen del negocio en la consola de la plataforma (0.34.0, revisión de módulos A14, modulos.md M21).
 */

function summary(over: Partial<PlatformSummary> = {}): PlatformSummary {
    return {
        clients: { total: 7, agencies: 2, direct: 5, new_this_month: 1, without_plan: 0 },
        billing: { trial: 2, active: 4, grace: 1, suspended: 0 },
        workspaces: { open: 11, closed: 1 },
        monthly: [
            { currency: 'COP', amount: '478000.00', accounts: 2 },
            { currency: 'USD', amount: '49.00', accounts: 1 },
        ],
        open_invoices: { count: 2, overdue: 1, by_currency: [{ currency: 'COP', amount: '239000.00' }] },
        paid_this_month: [{ currency: 'USD', amount: '49.00' }],
        month: '2027-01',
        ...over,
    };
}

function show(data: PlatformSummary) {
    vi.spyOn(api, 'get').mockResolvedValue(data);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <BusinessSummary />
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('montos del resumen', () => {
    it('no suma monedas distintas ni inventa un cero', () => {
        expect(moneyLine([])).toBeNull();
        expect(moneyLine([{ currency: 'COP', amount: '0.00' }])).toBeNull();
        expect(moneyLine(summary().monthly)).toBe(`${formatMoney('478000.00', 'COP')} + ${formatMoney('49.00', 'USD')}`);
    });

    it('los clientes que pagan son la suma de cada moneda', () => {
        expect(payingAccounts(summary())).toBe(3);
        expect(payingAccounts(summary({ monthly: [] }))).toBe(0);
    });

    it('del cobro dice solo quiénes no están al día (0.59.0)', () => {
        expect(billingParts({ trial: 2, grace: 1, suspended: 0 })).toEqual([{ key: 'trial', count: 2 }, { key: 'grace', count: 1 }]);
        expect(billingParts({ trial: 0, grace: 0, suspended: 0 })).toEqual([]);
    });
});

describe('BusinessSummary', () => {
    it('muestra clientes, cobro, lo del mes y lo que falta por cobrar', async () => {
        show(summary());
        expect(await screen.findByText('Clientes al día')).toBeTruthy();
        expect(api.get).toHaveBeenCalledWith('/api/platform/summary', expect.anything());
        expect(screen.getByText('Agencias 2 · directos 5 · nuevos 1')).toBeTruthy();
        expect(screen.getByText('Prueba 2 · gracia 1')).toBeTruthy();
        expect(screen.getByText(moneyLine(summary().monthly) ?? '')).toBeTruthy();
        expect(screen.getByText('De 3 clientes que pagan')).toBeTruthy();
        expect(screen.getByText(formatMoney('239000.00', 'COP'))).toBeTruthy();
        expect(screen.getByText('2 facturas abiertas · vencidas: 1')).toBeTruthy();
        expect(screen.getByText(/Negocios abiertos: 11 · cerrados: 1 · cobrado en enero de 2027/)).toBeTruthy();
    });

    it('sin facturas ni planes dice «Nada» y avisa de los clientes sin plan', async () => {
        show(
            summary({
                clients: { total: 1, agencies: 0, direct: 1, new_this_month: 1, without_plan: 1 },
                monthly: [],
                open_invoices: { count: 0, overdue: 0, by_currency: [] },
                paid_this_month: [],
            }),
        );
        expect(await screen.findByText('Nada')).toBeTruthy();
        expect(screen.getByText('—')).toBeTruthy();
        expect(screen.getByText('De 0 clientes que pagan')).toBeTruthy();
        expect(screen.getByText(/nada todavía · 1 cliente sin plan/)).toBeTruthy();
    });
});
