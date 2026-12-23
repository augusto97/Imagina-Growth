import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { MoneyRow } from './summary';

/*
 * Facturar el mes en lote (0.34.0, revisión de módulos A14, modulos.md M21): `GET|POST /api/platform/invoices/batch`
 * (`App\Domain\Billing\Invoices\IssueMonthInvoices`). La regla es la de la factura sugerida: el precio del plan por
 * negocio abierto, solo de las cuentas activas o en gracia. Es idempotente por mes: una cuenta que ya tiene su factura
 * de ese mes (a mano o de otro lote) no se vuelve a facturar.
 *
 * Los correos salen por la cola (0.84.0, P18): `GET invoices/run` dice en qué van y cuáles no salieron.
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
    /** Las que van saliendo por correo. */
    sending?: number;
    /** Los clientes a los que no se les pudo crear. */
    failed?: string[];
    skipped: Record<SkipReason, number>;
}

/** El último envío de facturas del mes (`InvoiceRun` del hub). */
export interface InvoiceRun {
    total: number;
    sent: number;
    sending: number;
    /** Cuándo empezó. */
    since: string;
    failed: { id: string; number: string; account: string; reason: 'no_email' | 'mail' }[];
}

const BATCH = '/api/platform/invoices/batch';
const RUN = '/api/platform/invoices/run';
export const RUN_KEY = ['platform', 'invoices-run'] as const;

const minutesSince = (run: InvoiceRun, now: Date) => (now.getTime() - new Date(run.since).getTime()) / 60_000;

/** Cada cuánto se vuelve a preguntar: seguido mientras sale, más despacio si se demora y nada cuando terminó. */
export function runPoll(run: InvoiceRun | null | undefined, now: Date = new Date()): number | false {
    if (!run || run.sending === 0) return false;
    return minutesSince(run, now) < 5 ? 2000 : 15000;
}

/** Más de diez minutos no es lo normal ni con cien clientes: la cola del servidor puede estar detenida. */
export function runIsSlow(run: InvoiceRun, now: Date = new Date()): boolean {
    return run.sending > 0 && minutesSince(run, now) > 10;
}

export function useInvoiceRun() {
    return useQuery({
        queryKey: RUN_KEY,
        queryFn: ({ signal }) => api.get<{ run: InvoiceRun | null }>(RUN, signal),
        refetchInterval: (query) => runPoll(query.state.data?.run),
    });
}

export function useRetryInvoiceRun() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ run: InvoiceRun | null }>(`${RUN}/retry`, {}),
        onSuccess: (data) => qc.setQueryData(RUN_KEY, data),
    });
}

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
