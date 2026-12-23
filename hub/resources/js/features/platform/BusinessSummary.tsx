import { useTranslation } from 'react-i18next';
import { Card } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Skeleton } from '@/components/ui/skeleton';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { moneyLine, payingAccounts, usePlatformSummary } from './summary';

/**
 * Cómo va el negocio de la plataforma, arriba de «Clientes» (0.34.0, modulos.md M21): cuántos clientes hay, lo que se factura al mes
 * según los planes, lo cobrado este mes y lo que falta por cobrar. Si no carga, no estorba: la lista sigue debajo.
 */
export function BusinessSummary() {
    const { t } = useTranslation();
    const summary = usePlatformSummary();
    if (blockedByError(summary)) return null;
    if (summary.isPending) return <Skeleton className="igr:h-24" />;

    const s = summary.data;
    const paid = moneyLine(s.paid_this_month);
    const pending = moneyLine(s.open_invoices.by_currency);
    const overdue = s.open_invoices.overdue;
    return (
        <Card className="igr:overflow-hidden">
            <FigureStrip bleed label={t('platform.summary.title')} className="igr:border-t-0">
                <FigureItem
                    size="lg"
                    label={t('platform.summary.clients')}
                    value={formatNumber(s.clients.total)}
                    hint={[
                        t('platform.summary.businesses', { count: s.workspaces.open }),
                        s.clients.new_this_month > 0 ? t('platform.summary.fresh', { count: s.clients.new_this_month }) : null,
                        s.billing.trial > 0 ? t('platform.summary.trial', { count: s.billing.trial }) : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                />
                <FigureItem size="lg" label={t('platform.summary.monthly')} help={t('platform.summary.monthlyHelp')} value={moneyLine(s.monthly) ?? '—'} hint={t('platform.summary.monthlyHint', { count: payingAccounts(s) })} />
                <FigureItem size="lg" label={t('platform.summary.paid')} value={paid ?? t('platform.summary.nothingPaid')} />
                <FigureItem
                    size="lg"
                    to="?pestana=invoices"
                    label={t('platform.summary.pending')}
                    value={pending ?? t('platform.summary.nothingPending')}
                    tone={overdue > 0 ? 'warning' : undefined}
                    hint={s.open_invoices.count === 0 ? undefined : [t('platform.summary.pendingHint', { count: s.open_invoices.count }), overdue > 0 ? t('platform.accounts.overdue', { count: overdue }) : null].filter(Boolean).join(' · ')}
                />
            </FigureStrip>
        </Card>
    );
}
