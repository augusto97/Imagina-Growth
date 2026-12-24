import { Undo2 } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useAppointmentRefund } from './balanceApi';
import { agreedPart, money, refundAccount, refundPlan } from './model';
import { RefundOptions, RefundPartField, useRefundPart, type RefundOption } from './RefundPart';
import type { AppointmentDetail, AppointmentReturnable } from './types';

/*
 * La devolución de una cita que no se va a atender (0.85.0, docs/diseno/anticipos-citas.md §5.4): en qué va y, para el dueño y los
 * administradores, cuánto se devolvió. Si al cancelarla se acordó una parte, esa viene elegida. Lo que se queda el negocio (una penalidad)
 * sigue en sus ventas. El dinero lo devuelve una persona, por donde entró: aquí solo se anota.
 */

/** En qué va: lo que falta por devolver (en ámbar) o lo que se quedó el negocio. Nada si la cita no tiene devolución. */
export function RefundNote({ detail }: { detail: AppointmentDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageServices');
    const payment = detail.payment ?? null;
    const account = refundAccount(detail);
    const returned = Number(account?.returned ?? 0) > 0;
    const show = (amount: string | number | null) => money(amount === null ? null : String(amount), account?.currency ?? payment?.currency ?? workspace.currency, workspace.locale);
    const owes = detail.payment_status === 'refund_due' && (account === null || Number(account.due) > 0);
    if (owes) {
        const agreed = account !== null && agreedPart(account);
        const how = detail.balance
            ? t(agreed ? 'agenda.pay.balance.refundHowPart' : 'agenda.pay.balance.refundHow')
            : payment !== null && payment.provider !== null && payment.payment_id !== null
              ? t('agenda.pay.refund.dueHow', { provider: payment.provider })
              : '';
        const says = agreed
            ? [
                  returned
                      ? t('agenda.pay.refund.dueRest', { amount: show(account.due), agreed: show(Number(account.returned) + Number(account.due)) })
                      : t('agenda.pay.refund.duePart', { amount: show(account.due), total: show(account.total), left: show(Number(account.left) - Number(account.due)) }),
                  how,
              ]
            : returned
              ? [t('agenda.pay.refund.rest', { amount: show(account?.left ?? null) }), canManage ? t('agenda.pay.refund.restKeep') : '']
              : [t('agenda.pay.refund.due', { amount: show(detail.refund?.amount ?? payment?.amount ?? null) }), how];
        return <p className="igr:text-warning">{says.filter((x) => x !== '').join(' ')}</p>;
    }
    const says = returned
        ? t('agenda.pay.refund.keptRest')
        : detail.payment_status === 'paid' && detail.status === 'cancelled'
          ? t('agenda.pay.refund.kept')
          : // Con un anticipo ya lo dice la primera línea de sus pagos.
            detail.payment_status === 'refunded' && !detail.balance
            ? t('agenda.pay.refund.returned', { amount: show(payment?.amount ?? null) })
            : null;
    return says === null ? null : <p className="igr:text-muted-foreground">{says}</p>;
}

/**
 * «Ya la devolví», «Cerrar la devolución» (salió una parte y falta decidir el resto) o «Anotar otra devolución». El diálogo va con la cuenta
 * que se veía al abrirlo, aunque la agenda se refresque por detrás: esa es la que confirma el servidor.
 */
export function AppointmentRefund({ detail, name }: { detail: AppointmentDetail; name: string }) {
    const { t } = useTranslation();
    const canManage = useCan('manageServices');
    const [asking, setAsking] = useState<{ account: AppointmentReturnable; closing: boolean } | null>(null);
    const account = refundAccount(detail);
    if (!canManage || account === null) return null;
    const returned = Number(account.returned) > 0;
    const closing = returned && detail.payment_status === 'refund_due' && !agreedPart(account);
    return (
        <>
            <Button size="sm" variant="outline" onClick={() => setAsking({ account, closing })}>
                <Undo2 />
                {t(closing ? 'agenda.pay.refund.close' : returned && !agreedPart(account) ? 'agenda.pay.refund.again' : 'agenda.pay.refund.done')}
            </Button>
            {asking !== null ? <RefundDialog id={detail.id} account={asking.account} closing={asking.closing} name={name} onClose={() => setAsking(null)} /> : null}
        </>
    );
}

type Choice = 'agreed' | 'all' | 'part' | 'keep';

/**
 * Cuánto se devolvió: lo que se acordó al cancelarla o todo (ya elegido), otra parte o, si ya salió algo, nada más. Si salió algo sin haber
 * acordado cuánto, no se elige por la persona.
 */
function RefundDialog({ id, account: r, closing, name, onClose }: { id: string; account: AppointmentReturnable; closing: boolean; name: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const refund = useAppointmentRefund(workspace.id, id);
    const planId = useId();
    const agreed = agreedPart(r);
    const [choice, setChoice] = useState<Choice | null>(closing ? (Number(r.due) > 0 ? null : 'keep') : agreed ? 'agreed' : 'all');
    const part = useRefundPart(r.left, r.currency ?? workspace.currency);
    const { show } = part;
    const returned = Number(r.returned) > 0;
    const kept = choice === 'part' ? part.kept : choice === 'agreed' ? show(Number(r.left) - Number(r.due)) : null;
    // Lo que se anota ahora; null si todavía no se sabe o no sale nada.
    const amount = choice === 'agreed' ? r.due : choice === 'all' || (choice === 'part' && part.whole) ? r.left : choice === 'part' && part.kept !== null ? String(part.value) : null;
    const [payment] = r.payments;
    const several = r.payments.length > 1;
    const plan = several && amount !== null ? refundPlan(r.payments, Number(amount)) : [];
    const help = closing
        ? t('agenda.pay.refund.ask.helpRest')
        : !several && payment?.provider && payment.payment_id
          ? t('agenda.pay.refund.ask.help', { provider: payment.provider, id: payment.payment_id })
          : t('agenda.pay.refund.ask.helpNoNumber');
    const options: RefundOption<Choice>[] = [
        ...(closing ? [{ value: 'keep' as const, title: t('agenda.pay.refund.ask.keep'), description: t('agenda.pay.refund.ask.keepHelp') }] : []),
        ...(agreed
            ? [
                  {
                      value: 'agreed' as const,
                      title: t(returned ? 'agenda.pay.refund.ask.agreedRest' : 'agenda.pay.refund.ask.agreed', { amount: show(r.due) }),
                      description: t('agenda.pay.refund.ask.left', { left: show(Number(r.left) - Number(r.due)) }),
                  },
              ]
            : []),
        {
            value: 'all',
            title: closing ? t('agenda.pay.refund.ask.also') : t(returned ? 'agenda.pay.refund.ask.allRest' : 'agenda.pay.refund.ask.all', { amount: show(r.left) }),
            description: t(closing ? 'agenda.pay.refund.ask.alsoHelp' : 'agenda.pay.refund.ask.allHelp'),
        },
        { value: 'part', title: t(closing ? 'agenda.pay.refund.ask.partMore' : agreed ? 'agenda.pay.refund.ask.partOther' : 'agenda.pay.refund.ask.part'), description: t('agenda.pay.refund.ask.partHelp') },
        ...(agreed && returned ? [{ value: 'keep' as const, title: t('agenda.pay.refund.ask.nothing'), description: t('agenda.pay.refund.ask.nothingHelp') }] : []),
    ];
    const submit = () => {
        if (choice === null || (choice === 'part' && !part.ready())) return;
        refund.mutate(
            { ...(amount === null ? { keep: true } : { amount }), expected: r.left },
            {
                onSuccess: () => {
                    toast.success(choice === 'keep' ? t('agenda.pay.refund.ask.savedKeep') : kept !== null ? t('agenda.pay.refund.ask.savedPart', { left: kept }) : t('agenda.pay.refund.saved'));
                    onClose();
                },
            },
        );
    };
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={closing ? t('agenda.pay.refund.ask.titleRest', { left: show(r.left) }) : t(returned ? 'agenda.pay.refund.ask.titleMore' : 'agenda.pay.refund.ask.title', { name })}
            description={`${returned ? `${t('agenda.pay.refund.ask.soFar', { amount: show(r.returned), total: show(r.total) })} ` : ''}${help}`}
            confirmLabel={t(choice === 'keep' ? 'agenda.pay.refund.close' : 'agenda.pay.refund.ask.submit')}
            confirmDisabled={choice === null}
            loading={refund.isPending}
            onConfirm={submit}
        >
            <div className="igr:space-y-4">
                {refund.error !== null ? <Callout tone="danger">{errorMessage(refund.error, t)}</Callout> : null}
                <RefundOptions
                    legend={t('agenda.pay.refund.ask.choose')}
                    plain
                    options={options}
                    chosen={choice}
                    onChoose={(value) => {
                        setChoice(value);
                        refund.reset();
                    }}
                />
                {choice === 'part' ? (
                    <RefundPartField
                        part={part}
                        label={t('agenda.pay.refund.ask.amount', { currency: part.currency })}
                        needed={t('agenda.pay.refund.ask.needed')}
                        most={t('agenda.pay.refund.ask.max', { max: show(r.left) })}
                        onEdit={refund.reset}
                    />
                ) : null}
                {plan.length > 0 ? (
                    <div className="igr:text-support">
                        <p id={planId} className="igr:font-medium">
                            {t('agenda.pay.refund.ask.plan')}
                        </p>
                        <ul aria-labelledby={planId} className="igr:mt-1 igr:space-y-1 igr:text-muted-foreground">
                            {plan.map(({ payment: p, amount: a }, i) => (
                                <li key={i} className="igr:break-words">
                                    {[t(p.kind === 'balance' ? 'agenda.pay.balance.rest' : 'agenda.pay.balance.deposit', { amount: show(a) }), p.provider, p.payment_id !== null ? t('agenda.pay.number', { id: p.payment_id }) : null]
                                        .filter((x) => x !== null)
                                        .join(' · ')}
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
            </div>
        </ConfirmDialog>
    );
}
