import { Download, ExternalLink } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney, formatPeriod } from '@/lib/format';
import { type BillingOverview, type Invoice, invoicePdfUrl } from './api';
import { bannerText, billingBanner, dueInvoices, invoiceTone, trialNotice } from './model';

/** El mes de una factura, o los que cubre una anual. */
export function InvoicePeriod({ invoice }: { invoice: Invoice }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const month = formatPeriod(invoice.period, workspace.locale);
    if ((invoice.months ?? 1) <= 1 || !invoice.period_end) return <>{month}</>;
    return <>{t('billing.invoices.range', { from: month, to: formatPeriod(invoice.period_end, workspace.locale) })}</>;
}

/** Pagar y bajar el PDF. `due`: arriba de la página, donde el nombre del botón dice «la factura» para no repetir el de la lista. */
export function InvoiceActions({ invoice, due = false, className }: { invoice: Invoice; due?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const payable = invoice.payment_url !== null && (invoice.status === 'sent' || invoice.status === 'overdue');
    if (!payable && !invoice.has_pdf) return null;
    return (
        <div className={cn('igr:flex igr:gap-1.5', className)}>
            {payable ? (
                <Button asChild size="sm">
                    <a href={invoice.payment_url ?? undefined} target="_blank" rel="noopener noreferrer" aria-label={t(due ? 'billing.invoices.payDue' : 'billing.invoices.payFor', { number: invoice.number })}>
                        <ExternalLink />
                        {t('billing.invoices.pay')}
                    </a>
                </Button>
            ) : null}
            {invoice.has_pdf ? (
                <Button asChild size="sm" variant="outline">
                    <a href={invoicePdfUrl(workspace.id, invoice.id)} download aria-label={t(due ? 'billing.invoices.pdfDue' : 'billing.invoices.pdfFor', { number: invoice.number })}>
                        <Download />
                        {t('billing.invoices.pdf')}
                    </a>
                </Button>
            ) : null}
        </div>
    );
}

/** Las facturas en el celular: una debajo de otra, con lo que vale, cuándo vence y sus botones a la vista. */
export function InvoiceList({ invoices }: { invoices: Invoice[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <ul aria-label={t('billing.invoices.title')} className={CARD_ROWS}>
            {invoices.map((inv) => (
                <li key={inv.id} className="igr:px-4 igr:py-3.5">
                    <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                        <div className="igr:min-w-0">
                            <p className="igr:text-support igr:font-semibold">{inv.number}</p>
                            <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">
                                <InvoicePeriod invoice={inv} />
                            </p>
                        </div>
                        <div className="igr:flex igr:shrink-0 igr:flex-col igr:items-end igr:gap-1">
                            <span className="igr:text-body igr:font-semibold igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</span>
                            <Badge variant={invoiceTone(inv.status)}>{t(`billing.invoiceStatus.${inv.status}`)}</Badge>
                        </div>
                    </div>
                    {inv.due_at && (inv.status === 'sent' || inv.status === 'overdue') ? <DueDate invoice={inv} className="igr:mt-1 igr:text-support" /> : null}
                    <InvoiceActions invoice={inv} className="igr:mt-3 igr:*:flex-1" />
                </li>
            ))}
        </ul>
    );
}

function DueDate({ invoice, className }: { invoice: Invoice; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const late = invoice.status === 'overdue';
    return (
        <p className={cn(late ? 'igr:font-medium igr:text-destructive' : 'igr:text-muted-foreground', className)}>
            {t(late ? 'billing.invoices.dueWas' : 'billing.invoices.dueOn', { date: formatDate(invoice.due_at, workspace.locale, workspace.timezone) })}
        </p>
    );
}

/**
 * Lo que hay que resolver, arriba de todo (0.84.0): el aviso de la cuenta (prueba, gracia o pausa) y, con una factura por pagar, su
 * valor, su fecha y «Pagar» ahí mismo, sin bajar hasta la lista. Con el cobro automático andando, solo se pide la vencida.
 */
export function BillingAlerts({ data, keep }: { data: BillingOverview; keep: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const banner = billingBanner(data.account.billing_status, data.account.grace_ends_at, data.account.trial_ends_at);
    const text = banner ? bannerText(banner.kind, data.account.billing_reason) : '';
    const due = dueInvoices(data);
    // El aviso de una factura vencida ya lo dice: el botón va ahí y no en otro bloque.
    const together = banner !== null && banner.kind !== 'trial' && (data.account.billing_reason ?? 'overdue') === 'overdue';
    const rows = <DueRows invoices={due} />;
    const late = due.some((inv) => inv.status === 'overdue');
    return (
        <>
            {banner ? (
                <Callout tone={banner.tone === 'critical' ? 'danger' : 'warning'} title={t(`${text}.title`)} action={trialNotice(data) ? keep : undefined}>
                    {t(`${text}.body`, { date: formatDate(banner.until, workspace.locale, workspace.timezone) })}
                    {together ? rows : null}
                </Callout>
            ) : null}
            {due.length > 0 && !together ? (
                <Callout tone={late ? 'danger' : 'info'} title={t(late ? 'billing.invoices.lateTitle' : 'billing.invoices.dueTitle', { count: due.length })}>
                    {rows}
                </Callout>
            ) : null}
        </>
    );
}

function DueRows({ invoices }: { invoices: Invoice[] }) {
    const { workspace } = useWorkspace();
    if (invoices.length === 0) return null;
    return (
        <ul className="igr:mt-2 igr:space-y-2.5">
            {invoices.map((inv) => (
                <li key={inv.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2">
                    <div className="igr:min-w-0 igr:flex-1 igr:basis-52">
                        <p className="igr:font-semibold igr:text-foreground">
                            <span className="igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</span>
                            <span className="igr:font-normal igr:text-muted-foreground"> · {inv.number}</span>
                        </p>
                        <p>
                            <InvoicePeriod invoice={inv} />
                        </p>
                        {inv.due_at ? <DueDate invoice={inv} /> : null}
                    </div>
                    <InvoiceActions invoice={inv} due className="igr:max-sm:w-full igr:max-sm:*:flex-1" />
                </li>
            ))}
        </ul>
    );
}

/** Las facturas del plan: en una tabla o, en el celular, una debajo de otra. Vacía, solo dice cuándo aparecen. */
export function InvoicesCard({ invoices }: { invoices: Invoice[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('billing.invoices.title')} description={t(invoices.length === 0 ? 'billing.invoices.emptyHelp' : 'billing.invoices.description')} />
            {invoices.length === 0 ? null : phone ? (
                <InvoiceList invoices={invoices} />
            ) : (
                <div className="igr:border-t">
                    <Table aria-label={t('billing.invoices.title')}>
                        <THead>
                            <TR>
                                <TH>{t('billing.invoices.number')}</TH>
                                <TH>{t('billing.invoices.period')}</TH>
                                <TH className="igr:text-right">{t('billing.invoices.total')}</TH>
                                <TH>{t('billing.invoices.status')}</TH>
                                <TH>{t('billing.invoices.due')}</TH>
                                <TH className="igr:text-right">
                                    <span className="igr:sr-only">{t('billing.invoices.actions')}</span>
                                </TH>
                            </TR>
                        </THead>
                        <TBody>
                            {invoices.map((inv) => (
                                <TR key={inv.id}>
                                    <TD className="igr:font-medium">{inv.number}</TD>
                                    <TD>
                                        <InvoicePeriod invoice={inv} />
                                    </TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatMoney(inv.total, inv.currency, workspace.locale)}</TD>
                                    <TD>
                                        {/* Lo normal es que esté pagada: el color queda para la que falta o se venció. */}
                                        {inv.status === 'paid' ? <span className="igr:text-muted-foreground">{t('billing.invoiceStatus.paid')}</span> : <Badge variant={invoiceTone(inv.status)}>{t(`billing.invoiceStatus.${inv.status}`)}</Badge>}
                                    </TD>
                                    <TD className="igr:text-muted-foreground">{formatDate(inv.due_at, workspace.locale, workspace.timezone)}</TD>
                                    <TD>
                                        <InvoiceActions invoice={inv} className="igr:justify-end" />
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </div>
            )}
        </Card>
    );
}
