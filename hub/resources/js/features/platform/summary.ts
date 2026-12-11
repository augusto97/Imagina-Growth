import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { formatMoney } from '@/lib/format';

/*
 * Resumen del negocio de la plataforma (0.34.0, revisión de módulos A14, modulos.md M21): `GET /api/platform/summary`
 * (`App\Domain\Billing\Queries\PlatformSummary`). Lo que se factura al mes sigue la regla de la factura sugerida (el
 * precio del plan por negocio abierto) y solo cuenta a los clientes activos o en gracia.
 */

export interface MoneyRow {
    currency: string;
    amount: string;
}

export interface PlatformSummary {
    clients: { total: number; agencies: number; direct: number; new_this_month: number; without_plan: number };
    billing: { trial: number; active: number; grace: number; suspended: number };
    workspaces: { open: number; closed: number };
    monthly: (MoneyRow & { accounts: number })[];
    open_invoices: { count: number; overdue: number; by_currency: MoneyRow[] };
    paid_this_month: MoneyRow[];
    month: string;
}

export function usePlatformSummary(enabled = true) {
    return useQuery({
        queryKey: ['platform', 'summary'],
        queryFn: ({ signal }) => api.get<PlatformSummary>('/api/platform/summary', signal),
        enabled,
    });
}

/**
 * Montos en varias monedas en una línea («$ 478.000 + US$ 49»), sin sumar monedas distintas. Sin montos (o todos en
 * cero) devuelve null: la pantalla dice «—» o su propio texto, nunca «$0» inventado en una moneda.
 */
export function moneyLine(rows: readonly MoneyRow[], locale = 'es-CO'): string | null {
    const shown = rows.filter((r) => Number(r.amount) !== 0);
    if (shown.length === 0) {
        return null;
    }
    return shown.map((r) => formatMoney(r.amount, r.currency, locale)).join(' + ');
}

/** Cuántos clientes pagan hoy según su plan (la suma de las cuentas de cada moneda). */
export function payingAccounts(summary: PlatformSummary): number {
    return summary.monthly.reduce((n, r) => n + r.accounts, 0);
}
