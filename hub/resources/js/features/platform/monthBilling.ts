import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { MoneyRow } from './summary';

/*
 * Facturar el mes en lote (0.34.0, revisión de módulos A14, modulos.md M21): `GET|POST /api/platform/invoices/batch`
 * (`App\Domain\Billing\Invoices\IssueMonthInvoices`). La regla es la de la factura sugerida: el precio del plan por
 * negocio abierto, solo de las cuentas activas o en gracia. Es idempotente por mes: una cuenta que ya tiene su factura
 * de ese mes (a mano o de otro lote) no se vuelve a facturar.
 */

export type SkipReason = 'invoiced' | 'trial' | 'suspended' | 'without_plan' | 'free' | 'annual' | 'subscription';

export const SKIP_REASONS: readonly SkipReason[] = ['invoiced', 'trial', 'suspended', 'without_plan', 'free', 'annual', 'subscription'];

export interface MonthBillingPreview {
    period: string;
    accounts: { id: string; name: string; plan: string; quantity: number; extra_lines?: string[]; currency: string; total: string }[];
    totals: MoneyRow[];
    skipped: Record<SkipReason, number>;
}

export interface MonthBillingResult {
    period: string;
    created: number;
    numbers: string[];
    /** Las que quedaron en borrador porque ningún correo salió (0.81.0). */
    unsent?: string[];
    skipped: Record<SkipReason, number>;
}

const BATCH = '/api/platform/invoices/batch';

export function useMonthBillingPreview(period: string, enabled: boolean) {
    return useQuery({
        queryKey: ['platform', 'invoices-batch', period],
        queryFn: ({ signal }) => api.get<MonthBillingPreview>(`${BATCH}?period=${encodeURIComponent(period)}`, signal),
        enabled,
        staleTime: 0,
    });
}

export function useIssueMonthBilling() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (v: { period: string; send: boolean }) => api.post<MonthBillingResult>(BATCH, v),
        onSuccess: () => void qc.invalidateQueries({ queryKey: ['platform'] }),
    });
}

/** Los meses que se pueden facturar desde el panel: el actual y los dos anteriores (Y-m), del más nuevo al más viejo. */
export function billingPeriods(now: Date = new Date(), count = 3): string[] {
    const out: string[] = [];
    for (let i = 0; i < count; i++) {
        const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
        out.push(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`);
    }
    return out;
}

/** Los motivos con cuentas que se saltan, en el orden de `SKIP_REASONS` (los que están en cero no se dicen). */
export function skippedReasons(skipped: Partial<Record<SkipReason, number>>): { reason: SkipReason; count: number }[] {
    return SKIP_REASONS.map((reason) => ({ reason, count: skipped[reason] ?? 0 })).filter((r) => r.count > 0);
}
