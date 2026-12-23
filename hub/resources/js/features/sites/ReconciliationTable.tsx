import { CircleCheck, CircleX } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { Reconciliation } from '@/api/types';
import { Badge } from '@/components/ui/badge';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatNumber } from '@/lib/format';

type Known = Extract<Reconciliation, { available: true }>;

function Mark({ ok }: { ok: boolean }) {
    const { t } = useTranslation();
    return ok ? (
        <CircleCheck className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-label={t('reconciliation.match')} />
    ) : (
        <CircleX className="igr:size-4 igr:shrink-0 igr:text-destructive-icon" aria-label={t('reconciliation.mismatch')} />
    );
}

/**
 * Conciliación por estado WooCommerce ↔ hub: número de pedidos y suma del
 * total (api-connector.md §1.2 y §5.3). Es la prueba del criterio de la Fase 0.
 */
export function ReconciliationCard({ reconciliation, currency, locale, timezone }: { reconciliation: Reconciliation; currency: string; locale: string; timezone?: string }) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    if (!reconciliation.available) {
        return (
            <Card>
                <CardHeading className="igr:grid-cols-1" title={t('reconciliation.title')} description={t('reconciliation.unavailable')} />
            </Card>
        );
    }
    const money = (v: string) => formatMoney(v, reconciliation.currency ?? currency, locale);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                title={t('reconciliation.title')}
                help={
                    <HelpTip
                        label={t('reconciliation.whatIsCompared')}
                        content={t('reconciliation.help', { from: formatDateTime(reconciliation.from, locale, timezone), until: formatDateTime(reconciliation.until, locale, timezone) })}
                    />
                }
                description={t('reconciliation.description')}
                action={
                    <Badge variant={reconciliation.ok ? 'success' : 'destructive'}>
                        {reconciliation.ok ? <CircleCheck className="igr:size-3" aria-hidden /> : <CircleX className="igr:size-3" aria-hidden />}
                        {t(reconciliation.ok ? 'reconciliation.allMatch' : 'reconciliation.someMismatch')}
                    </Badge>
                }
            />
            {phone ? <Rows data={reconciliation} money={money} locale={locale} /> : <Columns data={reconciliation} money={money} locale={locale} />}
        </Card>
    );
}

interface Props {
    data: Known;
    money: (v: string) => string;
    locale: string;
}

const totalsOk = ({ totals }: Known): boolean => totals.wc_count === totals.hub_count && totals.wc_total === totals.hub_total;

/** En el celular, una fila por estado: si coincide, una sola cifra; si no, las dos. */
function Rows({ data, money, locale }: Props) {
    const { t } = useTranslation();
    const rows = [
        ...data.rows.map((r) => ({ ...r, name: t(`orderStatus.${r.status}`, { defaultValue: r.status }) })),
        { ...data.totals, status: 'total', name: t('reconciliation.total'), ok: totalsOk(data) },
    ];
    const orders = (n: number) => t('reconciliation.orders', { count: n, n: formatNumber(n, locale) });
    return (
        <ul className={CARD_ROWS}>
            {rows.map((row) => (
                <li key={row.status} data-testid={`rec-${row.status}`} className={cn('igr:flex igr:gap-3 igr:px-4 igr:py-2.5 igr:text-support', row.status === 'total' && 'igr:bg-muted/40')}>
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:font-medium">{row.name}</p>
                        {row.ok ? (
                            <p className="igr:text-muted-foreground igr:tabular-nums">
                                {orders(row.wc_count)} · {money(row.wc_total)}
                            </p>
                        ) : (
                            <>
                                <p className="igr:text-muted-foreground igr:tabular-nums">
                                    WooCommerce: {orders(row.wc_count)} · {money(row.wc_total)}
                                </p>
                                <p className="igr:text-destructive igr:tabular-nums">
                                    Imagina Growth: {orders(row.hub_count)} · {money(row.hub_total)}
                                </p>
                            </>
                        )}
                    </div>
                    <Mark ok={row.ok} />
                </li>
            ))}
        </ul>
    );
}

function Columns({ data, money, locale }: Props) {
    const { t } = useTranslation();
    const { totals } = data;
    const num = 'igr:text-right igr:tabular-nums';
    return (
        <Table>
            <THead>
                <TR className="igr:hover:bg-transparent">
                    <TH>{t('reconciliation.status')}</TH>
                    <TH className="igr:text-right">{t('reconciliation.wcOrders')}</TH>
                    <TH className="igr:text-right">{t('reconciliation.hubOrders')}</TH>
                    <TH className="igr:text-right">{t('reconciliation.wcTotal')}</TH>
                    <TH className="igr:text-right">{t('reconciliation.hubTotal')}</TH>
                    <TH className="igr:w-10 igr:text-center">
                        <span className="igr:sr-only">{t('reconciliation.result')}</span>
                    </TH>
                </TR>
            </THead>
            <TBody>
                {data.rows.map((row) => (
                    <TR key={row.status} className={cn(!row.ok && 'igr:bg-destructive-soft')} data-testid={`rec-${row.status}`}>
                        <TD>{t(`orderStatus.${row.status}`, { defaultValue: row.status })}</TD>
                        <TD className={num}>{formatNumber(row.wc_count, locale)}</TD>
                        <TD className={cn(num, row.wc_count !== row.hub_count && 'igr:font-medium igr:text-destructive')}>{formatNumber(row.hub_count, locale)}</TD>
                        <TD className={num}>{money(row.wc_total)}</TD>
                        <TD className={cn(num, row.wc_total !== row.hub_total && 'igr:font-medium igr:text-destructive')}>{money(row.hub_total)}</TD>
                        <MarkCell ok={row.ok} />
                    </TR>
                ))}
                <TR className="igr:bg-muted/40 igr:font-medium igr:hover:bg-muted/40">
                    <TD>{t('reconciliation.total')}</TD>
                    <TD className={num}>{formatNumber(totals.wc_count, locale)}</TD>
                    <TD className={num}>{formatNumber(totals.hub_count, locale)}</TD>
                    <TD className={num}>{money(totals.wc_total)}</TD>
                    <TD className={num}>{money(totals.hub_total)}</TD>
                    <MarkCell ok={totalsOk(data)} />
                </TR>
                {totals.wc_refunded !== undefined && totals.hub_refunded !== undefined ? (
                    <TR className="igr:hover:bg-transparent">
                        <TD className="igr:text-muted-foreground">{t('reconciliation.refunds')}</TD>
                        <TD />
                        <TD />
                        <TD className={cn(num, 'igr:text-muted-foreground')}>{money(totals.wc_refunded)}</TD>
                        <TD className={cn(num, 'igr:text-muted-foreground')}>{money(totals.hub_refunded)}</TD>
                        <MarkCell ok={totals.refunds_ok === true} />
                    </TR>
                ) : null}
            </TBody>
        </Table>
    );
}

function MarkCell({ ok }: { ok: boolean }) {
    return (
        <TD className="igr:text-center">
            <span className="igr:inline-flex">
                <Mark ok={ok} />
            </span>
        </TD>
    );
}
