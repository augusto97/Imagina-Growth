import { Banknote, CircleSlash2, Link2, Undo2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { CopyButton } from '@/components/ui/copy-field';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { paidInAll } from '@/features/payments/payments';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import type { BalanceStep } from './BalanceDialogs';
import { balanceText, money } from './model';
import { PartBack, RefundedButton } from './PaymentParts';
import type { AppointmentDetail, BalanceDetail } from './types';

/**
 * El dinero de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §4): «Pagó $24.000 de $80.000 ·
 * Faltan $56.000», cada pago por donde entró, lo que hay que devolver y cómo cobrar lo que falta.
 */
export function BalanceSummary({ detail, balance, name, onStep }: { detail: AppointmentDetail; balance: BalanceDetail; name: string; onStep: (next: BalanceStep) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canCollect = useCan('useInbox');
    const show = (amount: string | null) => money(amount, balance.currency, workspace.locale);
    const when = (iso: string | null) => (iso === null ? null : formatDateTime(iso, workspace.locale, workspace.timezone));
    const deposit = detail.payment ?? null;
    const refund = detail.refund ?? null;
    // La pasarela pudo devolver solo el anticipo: sigue «por devolver» hasta que se devuelva también lo demás.
    const depositBack = detail.payment_status === 'refunded' || (refund !== null && !refund.payments.some((p) => p.kind !== 'balance'));
    const received = (refund?.payments.length ?? 0) || balance.payments.filter((p) => p.status === 'paid').length + 1;
    const kept = detail.payment_status === 'paid' && detail.status === 'cancelled';
    const link = balance.link;

    return (
        <div className="igr:space-y-2.5">
            <p className="igr:font-medium">{detail.payment_status === 'refunded' ? t(Number(balance.paid) > 0 ? 'agenda.pay.balance.returnedPart' : 'agenda.pay.balance.returned') : balanceText(balance, workspace.locale, t)}</p>
            {refund !== null ? (
                <p className="igr:text-warning">
                    {t('agenda.pay.refund.due', { amount: show(refund.amount) })} {t('agenda.pay.balance.refundHow')}
                </p>
            ) : kept ? (
                <p className="igr:text-muted-foreground">{t('agenda.pay.refund.kept')}</p>
            ) : null}
            <ul className="igr:space-y-2" aria-label={t('agenda.pay.balance.list')}>
                {deposit !== null ? (
                    <PaymentRow
                        title={t('agenda.pay.balance.deposit', { amount: show(paidInAll(deposit.amount, deposit.refunded)) })}
                        by={deposit.provider}
                        method={deposit.method}
                        manual={false}
                        details={[when(deposit.paid_at)]}
                        number={deposit.payment_id}
                        returned={depositBack}
                        part={<PartBack refunded={deposit.refunded} left={deposit.amount} currency={deposit.currency} />}
                    />
                ) : null}
                {balance.payments.map((p) => (
                    <PaymentRow
                        key={p.id}
                        title={t('agenda.pay.balance.rest', { amount: show(Number(p.amount) > 0 ? paidInAll(p.amount, p.refunded) : p.extra) })}
                        by={p.provider_label}
                        method={p.method}
                        manual={p.manual}
                        details={[when(p.paid_at), p.by !== null ? t('agenda.pay.balance.by', { name: p.by }) : null]}
                        number={p.payment_id}
                        returned={p.status === 'refunded'}
                        part={<PartBack refunded={p.refunded} left={p.amount} currency={p.currency} />}
                        note={p.note}
                        extra={Number(p.extra) > 0 ? t(p.manual ? 'agenda.pay.balance.extraHere' : 'agenda.pay.balance.extra', { amount: show(p.extra), provider: p.provider_label ?? '' }) : null}
                        undo={p.can_undo && canCollect ? { label: t('agenda.pay.balance.undo.aria', { amount: show(p.amount) }), run: () => onStep({ undo: p }) } : null}
                    />
                ))}
            </ul>
            {link !== null && Number(balance.due) > 0 ? (
                <p className="igr:text-muted-foreground">
                    {link.processing
                        ? t('agenda.pay.balance.processing', { amount: show(link.amount) })
                        : link.expires_at !== null
                          ? t('agenda.pay.balance.linkUntil', { when: when(link.expires_at) ?? '' })
                          : null}
                </p>
            ) : null}
            {refund !== null || kept ? (
                deposit !== null ? <RefundedButton id={detail.id} payment={deposit} name={name} total={refund?.amount ?? balance.paid} several={received > 1} /> : null
            ) : canCollect && (balance.can_charge || balance.can_record) ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    {balance.can_charge ? (
                        <Button size="sm" onClick={() => onStep('charge')}>
                            <Link2 />
                            {t('agenda.pay.balance.charge.open')}
                        </Button>
                    ) : null}
                    {balance.can_record ? (
                        <Button size="sm" variant="outline" onClick={() => onStep('record')}>
                            <Banknote />
                            {t('agenda.pay.balance.record.open')}
                        </Button>
                    ) : null}
                    {balance.can_waive ? (
                        <MoreMenu label={t('agenda.pay.balance.more')} size="sm">
                            <DropdownMenuItem onSelect={() => onStep('waive')}>
                                <CircleSlash2 />
                                {t('agenda.pay.balance.waive.open')}
                            </DropdownMenuItem>
                        </MoreMenu>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

/** «Saldo: $56.000 en el negocio (efectivo)», cuándo, quién lo registró y, si fue por la pasarela, el número para buscarlo. */
function PaymentRow({
    title,
    by,
    method,
    manual,
    details,
    number,
    returned,
    part,
    note = null,
    extra = null,
    undo = null,
}: {
    title: string;
    by: string | null;
    method: string | null;
    manual: boolean;
    details: (string | null)[];
    number: string | null;
    returned: boolean;
    /** Lo que se le devolvió a medias de ese pago (0.84.0). */
    part: ReactNode;
    note?: string | null;
    extra?: string | null;
    undo?: { label: string; run: () => void } | null;
}) {
    const { t } = useTranslation();
    const how = manual ? t('agenda.pay.balance.here') : by !== null ? t('agenda.pay.with', { provider: by }) : '';
    return (
        <li className="igr:border-l-2 igr:pl-3">
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <p>
                        {[title, how, method !== null ? `(${method})` : ''].filter((x) => x !== '').join(' ')}
                        {returned ? (
                            <Badge variant="outline" className="igr:ml-1.5">
                                {t('agenda.pay.balance.back')}
                            </Badge>
                        ) : null}
                    </p>
                    <p className="igr:text-caption igr:text-muted-foreground">{details.filter((x) => x !== null).join(' · ')}</p>
                    {part}
                </div>
                {undo !== null ? (
                    <Button size="sm" variant="ghost" className="igr:-mt-1 igr:shrink-0" aria-label={undo.label} onClick={undo.run}>
                        <Undo2 />
                        {t('agenda.pay.balance.undo.open')}
                    </Button>
                ) : null}
            </div>
            {number !== null ? (
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                    <span className="igr:break-all">{t('agenda.pay.number', { id: number })}</span>
                    <CopyButton value={number} label={t('agenda.pay.copyNumber')} size="icon" variant="ghost" className="igr:size-7" />
                </p>
            ) : null}
            {note !== null ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">«{note}»</p> : null}
            {extra !== null ? <p className="igr:text-caption igr:text-warning">{extra}</p> : null}
        </li>
    );
}
