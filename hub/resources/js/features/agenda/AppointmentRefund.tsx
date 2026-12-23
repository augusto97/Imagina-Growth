import { Undo2 } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, moneyDigits } from '@/lib/format';
import { parseAmount } from '@/lib/money';
import { toast } from '@/stores/toast';
import { useAppointmentRefund } from './balanceApi';
import { money, refundPlan } from './model';
import type { AppointmentDetail, AppointmentReturnable } from './types';

/*
 * La devolución de una cita que no se va a atender (0.85.0, docs/diseno/anticipos-citas.md §5.4): en qué va y, para el dueño y los
 * administradores, cuánto se devolvió. Lo que se queda el negocio (una penalidad) sigue en sus ventas. El dinero lo devuelve una persona,
 * por donde entró: aquí solo se anota.
 */

/** En qué va: lo que falta por devolver (en ámbar) o lo que se quedó el negocio. Nada si la cita no tiene devolución. */
export function RefundNote({ detail }: { detail: AppointmentDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageServices');
    const payment = detail.payment ?? null;
    const returned = Number(detail.returnable?.returned ?? 0) > 0;
    const show = (amount: string | null) => money(amount, detail.returnable?.currency ?? payment?.currency ?? workspace.currency, workspace.locale);
    if (detail.payment_status === 'refund_due') {
        const how = detail.balance
            ? t('agenda.pay.balance.refundHow')
            : payment !== null && payment.provider !== null && payment.payment_id !== null
              ? t('agenda.pay.refund.dueHow', { provider: payment.provider })
              : '';
        const says = returned
            ? [t('agenda.pay.refund.rest', { amount: show(detail.returnable?.left ?? null) }), canManage ? t('agenda.pay.refund.restKeep') : '']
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
    if (!canManage) return null;
    const account = detail.returnable ?? null;
    const returned = Number(account?.returned ?? 0) > 0;
    const closing = returned && detail.payment_status === 'refund_due';
    return (
        <>
            {account !== null ? (
                <Button size="sm" variant="outline" onClick={() => setAsking({ account, closing })}>
                    <Undo2 />
                    {t(closing ? 'agenda.pay.refund.close' : returned ? 'agenda.pay.refund.again' : 'agenda.pay.refund.done')}
                </Button>
            ) : null}
            {asking !== null ? <RefundDialog id={detail.id} account={asking.account} closing={asking.closing} name={name} onClose={() => setAsking(null)} /> : null}
        </>
    );
}

type Choice = 'all' | 'part' | 'keep';

/** Cuánto se devolvió: todo (ya elegido), una parte o, si ya salió algo, nada más. En ese caso no se elige por la persona. */
function RefundDialog({ id, account: r, closing, name, onClose }: { id: string; account: AppointmentReturnable; closing: boolean; name: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const refund = useAppointmentRefund(workspace.id, id);
    const field = useId();
    const [choice, setChoice] = useState<Choice | null>(closing ? null : 'all');
    const [amount, setAmount] = useState('');
    const [tried, setTried] = useState(false);
    const currency = r.currency ?? workspace.currency;
    const show = (v: string | number) => formatMoney(v, currency, workspace.locale);
    // Se anota lo mismo que se ve debajo del campo: en pesos colombianos no hay centavos.
    const round = (v: number) => Number(v.toFixed(moneyDigits(currency)));
    const left = round(Number(r.left));
    const value = round(parseAmount(amount) ?? 0);
    const problem = value > left ? t('agenda.pay.refund.ask.max', { max: show(r.left) }) : value <= 0 && tried ? t('agenda.pay.refund.ask.needed') : null;
    const whole = choice === 'all' || (choice === 'part' && value === left);
    const kept = choice === 'part' && value > 0 && value < left ? show(Number(r.left) - value) : null;
    const returned = Number(r.returned) > 0;
    const [payment] = r.payments;
    const several = r.payments.length > 1;
    const plan = several && choice !== 'keep' && (whole || kept !== null) ? refundPlan(r.payments, whole ? Number(r.left) : value) : [];
    const help = closing
        ? t('agenda.pay.refund.ask.helpRest')
        : !several && payment?.provider && payment.payment_id
          ? t('agenda.pay.refund.ask.help', { provider: payment.provider, id: payment.payment_id })
          : t('agenda.pay.refund.ask.helpNoNumber');
    const options: { value: Choice; title: string; description: string }[] = [
        ...(closing ? [{ value: 'keep' as const, title: t('agenda.pay.refund.ask.keep'), description: t('agenda.pay.refund.ask.keepHelp') }] : []),
        {
            value: 'all',
            title: closing ? t('agenda.pay.refund.ask.also') : t(returned ? 'agenda.pay.refund.ask.allRest' : 'agenda.pay.refund.ask.all', { amount: show(r.left) }),
            description: t(closing ? 'agenda.pay.refund.ask.alsoHelp' : 'agenda.pay.refund.ask.allHelp'),
        },
        { value: 'part', title: t(closing ? 'agenda.pay.refund.ask.partMore' : 'agenda.pay.refund.ask.part'), description: t('agenda.pay.refund.ask.partHelp') },
    ];
    const submit = () => {
        if (choice === null) return;
        if (choice === 'part' && !whole && kept === null) {
            setTried(true);
            return;
        }
        refund.mutate(
            { ...(choice === 'keep' ? { keep: true } : whole ? {} : { amount: String(value) }), expected: r.left },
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
                <fieldset className="igr:space-y-2">
                    <legend className="igr:sr-only">{t('agenda.pay.refund.ask.choose')}</legend>
                    {options.map((o) => (
                        <ChoiceCard
                            key={o.value}
                            name={`${field}-choice`}
                            size="sm"
                            value={o.value}
                            checked={choice === o.value}
                            onChange={() => {
                                setChoice(o.value);
                                refund.reset();
                            }}
                            title={o.title}
                            description={o.description}
                        />
                    ))}
                </fieldset>
                {choice === 'part' ? (
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${field}-amount`}>{t('agenda.pay.refund.ask.amount', { currency })}</Label>
                        <MoneyInput
                            id={`${field}-amount`}
                            currency={currency}
                            locale={workspace.locale}
                            value={amount}
                            aria-invalid={problem !== null}
                            aria-describedby={`${field}-hint`}
                            onValueChange={(v) => {
                                setAmount(v);
                                setTried(false);
                                refund.reset();
                            }}
                        />
                        <p
                            key={problem !== null ? 'problem' : 'hint'}
                            id={`${field}-hint`}
                            role={problem !== null ? 'alert' : undefined}
                            className={problem !== null ? 'igr:text-caption igr:text-destructive' : kept !== null ? 'igr:text-support igr:font-medium' : 'igr:text-caption igr:text-muted-foreground'}
                        >
                            {problem ?? (kept !== null ? t('agenda.pay.refund.ask.left', { left: kept }) : t('agenda.pay.refund.ask.max', { max: show(r.left) }))}
                        </p>
                    </div>
                ) : null}
                {plan.length > 0 ? (
                    <div className="igr:text-support">
                        <p id={`${field}-plan`} className="igr:font-medium">
                            {t('agenda.pay.refund.ask.plan')}
                        </p>
                        <ul aria-labelledby={`${field}-plan`} className="igr:mt-1 igr:space-y-1 igr:text-muted-foreground">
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
