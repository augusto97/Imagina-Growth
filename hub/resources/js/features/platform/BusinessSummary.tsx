import { Building2, CircleDollarSign, Receipt, Users } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { formatNumber, formatPeriod } from '@/lib/format';
import { billingParts, moneyLine, payingAccounts, usePlatformSummary } from './summary';

/**
 * Resumen del negocio arriba de «Clientes» en la consola de la plataforma (0.34.0, revisión de módulos A14, modulos.md
 * M21): cuántos clientes hay y cómo va su cobro, cuántos negocios, lo que se factura al mes según los planes y lo que
 * falta por cobrar. Si no carga, no estorba: la lista de clientes sigue debajo.
 */
export function BusinessSummary() {
    const { t } = useTranslation();
    const summary = usePlatformSummary();

    if (summary.isPending) {
        return (
            <StatGrid>
                <StatCardSkeleton />
                <StatCardSkeleton />
                <StatCardSkeleton />
                <StatCardSkeleton />
            </StatGrid>
        );
    }
    if (summary.isError) {
        return null;
    }

    const s = summary.data;
    const month = formatPeriod(s.month);
    const monthly = moneyLine(s.monthly);
    const pending = moneyLine(s.open_invoices.by_currency);
    const paid = moneyLine(s.paid_this_month);

    return (
        <section aria-label={t('platform.summary.title')} className="igr:space-y-2">
            <StatGrid>
                <StatCard
                    icon={Users}
                    label={t('platform.summary.clients')}
                    value={formatNumber(s.clients.total)}
                    hint={t('platform.summary.clientsHint', { agencies: s.clients.agencies, direct: s.clients.direct, fresh: s.clients.new_this_month })}
                />
                <StatCard
                    icon={Building2}
                    tone="sky"
                    label={t('platform.summary.billing')}
                    value={formatNumber(s.billing.active)}
                    hint={
                        billingParts(s.billing)
                            .map((part) => t(`platform.summary.billingPart.${part.key}`, { count: part.count }))
                            .join(' · ') || t('platform.summary.billingAllSet')
                    }
                />
                <StatCard
                    icon={CircleDollarSign}
                    tone="emerald"
                    label={t('platform.summary.monthly')}
                    help={t('platform.summary.monthlyHelp')}
                    value={monthly ?? '—'}
                    hint={t('platform.summary.monthlyHint', { count: payingAccounts(s) })}
                />
                <StatCard
                    icon={Receipt}
                    tone="amber"
                    label={t('platform.summary.pending')}
                    value={pending ?? t('platform.summary.nothingPending')}
                    hint={t('platform.summary.pendingHint', { count: s.open_invoices.count, overdue: s.open_invoices.overdue })}
                />
            </StatGrid>
            <p className="igr:text-caption igr:text-muted-foreground">
                {t('platform.summary.footer', {
                    open: s.workspaces.open,
                    closed: s.workspaces.closed,
                    month,
                    paid: paid ?? t('platform.summary.nothingPaid'),
                })}
                {s.clients.without_plan > 0 ? ` · ${t('platform.summary.withoutPlan', { count: s.clients.without_plan })}` : null}
            </p>
        </section>
    );
}
