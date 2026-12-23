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
import { AppointmentRefund, RefundNote } from './AppointmentRefund';
import type { BalanceStep } from './BalanceDialogs';
import { agreedPart, balanceText, money, refundAccount } from './model';
import { PartBack } from './PaymentParts';
import type { AppointmentDetail, AppointmentRefund as AppointmentRefundDue, BalanceDetail } from './types';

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
    const account = refundAccount(detail);
    // La pasarela pudo devolver solo el anticipo: sigue «por devolver» hasta que se devuelva también lo demás.
    const depositBack = detail.payment_status === 'refunded' || (refund !== null && !(account?.payments ?? []).some((p) => p.kind !== 'balance'));
    // Si al cancelarla se acordó devolver solo una parte (0.85.0), cuánto sale de cada pago: de alguno puede no salir nada.
    const give = (is: (p: AppointmentRefundDue['payments'][number]) => boolean) => {
        const due = account !== null && agreedPart(account) ? refund?.payments.find(is) : undefined;
        return due !== undefined ? t('agenda.pay.balance.give', { amount: show(due.amount) }) : null;
    };
    // Con una parte devuelta (0.85.0) se dice cuánto y de cuánto: «Pagó $40.000 de $80.000» no sería verdad.
    const back = account !== null && Number(account.returned) > 0 ? account : null;
    const link = balance.link;

    return (
        <div className="igr:space-y-2.5">
            <p className="igr:font-medium">
                {back !== null
                    ? t('agenda.pay.balance.returnedOf', { amount: show(back.returned), total: show(back.total), left: show(back.left) })
                    : detail.payment_status === 'refunded'
                      ? t(Number(balance.paid) > 0 ? 'agenda.pay.balance.returnedPart' : 'agenda.pay.balance.returned')
                      : balanceText(balance, workspace.locale, t)}
            </p>
            <RefundNote detail={detail} />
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
                        give={give((p) => p.kind !== 'balance')}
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
                        give={give((x) => x.id === p.id)}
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
            {refund !== null || detail.status === 'cancelled' ? (
                <AppointmentRefund detail={detail} name={name} />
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
    give,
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
    /** «Devuélvele $4.000 de este pago.» (0.85.0), si se acordó devolver una parte y sale de aquí. */
    give: string | null;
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
                    {give !== null ? <p className="igr:text-caption igr:text-warning">{give}</p> : null}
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
