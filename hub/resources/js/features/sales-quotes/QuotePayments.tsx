import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { PaymentLink } from '@/features/payments/api';
import { UndoRecordedDialog } from '@/features/payments/UndoRecordedDialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatMoney } from '@/lib/format';

/** Cada pago de la cotización (0.92.0): cuánto, con qué y cuándo. El que se anotó por error se deshace aquí mismo; el de la pasarela se devuelve allá. */
export function QuotePayments({ payments }: { payments: PaymentLink[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [undoing, setUndoing] = useState<PaymentLink | null>(null);
    if (payments.length === 0) return null;
    return (
        <>
            <ul aria-label={t('salesQuotes.view.payments')} className="igr:divide-y igr:border-y">
                {payments.map((p) => {
                    const money = (value: string) => formatMoney(value, p.currency, workspace.locale);
                    const left = p.paid_amount ?? p.amount;
                    // Si le devolvieron una parte, `paid_amount` es lo que queda: se dice lo que pagó y, aparte, lo devuelto.
                    const said = { amount: money(String(Number(left) + Number(p.refunded_amount ?? 0))), method: p.payment_method ?? '', when: formatDateTime(p.paid_at, workspace.locale, workspace.timezone) };
                    return (
                        <li key={p.id} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:py-2 igr:text-support">
                            <div className="igr:min-w-0 igr:space-y-0.5">
                                <p className="igr:break-words igr:tabular-nums">
                                    {t(p.payment_method === null ? 'payments.card.paid' : 'payments.card.paidWith', said)}
                                    {p.status === 'refunded' ? (
                                        <Badge variant="secondary" className="igr:ml-2">
                                            {t('payments.status.refunded')}
                                        </Badge>
                                    ) : null}
                                </p>
                                {p.status === 'paid' && Number(p.refunded_amount ?? 0) > 0 ? <p className="igr:text-caption">{t('payments.card.refundedPart', { amount: money(p.refunded_amount ?? '0'), left: money(left) })}</p> : null}
                                {p.note ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{t('payments.record.noted', { note: p.note })}</p> : null}
                            </div>
                            {p.can_undo ? (
                                <Button size="sm" variant="ghost" className="igr:shrink-0 igr:pointer-coarse:h-10" onClick={() => setUndoing(p)}>
                                    {t('payments.undo.open')}
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {undoing !== null ? <UndoRecordedDialog open link={undoing} onClose={() => setUndoing(null)} /> : null}
        </>
    );
}
