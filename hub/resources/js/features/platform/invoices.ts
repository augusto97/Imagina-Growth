import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import type { Invoice, InvoiceStatus } from '@/features/billing/api';
import { api } from '@/lib/api';

/* Las facturas de todos los clientes (0.81.0, `PlatformInvoicesController`): la pestaña Facturas y la ficha del cliente. */

export type SettleMethod = 'transfer' | 'cash' | 'card' | 'other';
export const SETTLE_METHODS: readonly SettleMethod[] = ['transfer', 'cash', 'card', 'other'];

export interface PlatformInvoice extends Invoice {
    account_id: string | null;
    account: string | null;
    /** `subscription`: la cobra sola Mercado Pago o PayPal. */
    source?: string;
    /** Cómo y quién la marcó, si fue a mano. */
    paid_method: SettleMethod | null;
    settled_by: string | null;
    can_undo: boolean;
}

interface InvoicesPage {
    data: PlatformInvoice[];
    total: number;
    has_more: boolean;
}

export interface InvoiceFilters {
    q: string;
    status: InvoiceStatus | '';
    /** Solo las de este cliente (su ficha). */
    account?: string;
}

export const INVOICE_STATUSES: readonly InvoiceStatus[] = ['overdue', 'sent', 'draft', 'paid', 'void', 'refunded'];

const BASE = '/api/platform/invoices';

export function usePlatformInvoices(filters: InvoiceFilters) {
    return useInfiniteQuery({
        queryKey: ['platform', 'invoices', filters],
        initialPageParam: 1,
        queryFn: ({ pageParam, signal }) => {
            const p = new URLSearchParams();
            if (filters.q.trim() !== '') p.set('q', filters.q.trim());
            if (filters.status !== '') p.set('status', filters.status);
            if (filters.account) p.set('account', filters.account);
            if (pageParam > 1) p.set('page', String(pageParam));
            const query = p.toString();
            return api.get<InvoicesPage>(query === '' ? BASE : `${BASE}?${query}`, signal);
        },
        getNextPageParam: (last, pages) => (last.has_more ? pages.length + 1 : undefined),
    });
}

export type InvoiceActionInput =
    | { invoice: string; action: 'send' | 'void' | 'undo' }
    | { invoice: string; action: 'paid'; paid_at: string; method: SettleMethod };

export function useInvoiceAction() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (v: InvoiceActionInput) => {
            const { invoice, action, ...body } = v;
            return api.post<Invoice & { sent_to?: number }>(`${BASE}/${invoice}/${action}`, body);
        },
        onSuccess: () => void qc.invalidateQueries({ queryKey: ['platform'] }),
    });
}

/** Todavía se debe o no se ha enviado: se puede enviar, marcar pagada o anular. */
export function invoiceOpen(status: InvoiceStatus): boolean {
    return status === 'draft' || status === 'sent' || status === 'overdue';
}

/** El día de hoy para quien mira la pantalla (AAAA-MM-DD). */
export function today(now: Date = new Date()): string {
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}
