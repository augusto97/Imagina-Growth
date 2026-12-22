import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { parseAmount } from '@/lib/money';
import { toast } from '@/stores/toast';
import { type ChargeSource, type PaymentLink, type PaymentLinkKind, useCharge } from './api';
import { CHARGE_HOURS, chargeProblem, DEFAULT_CHARGE_HOURS, MAX_CONCEPT, unsentLink } from './payments';

/**
 * «Cobrar» (0.51.0): un enlace de pago o de anticipo de Mercado Pago o Wompi por un monto y un concepto. Desde el chat sale
 * enseguida por ahí; desde el lead, por su chat si tiene uno (o se copia). Si no pudo salir (fuera de la hora legal, ventana
 * cerrada), el enlace queda creado y se muestra para copiarlo.
 */
export function ChargeDialog({
    open,
    onOpenChange,
    source,
    provider,
    currency,
    hasChat,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    source: ChargeSource;
    provider: string | null;
    currency: string | null;
    /** Desde el lead: si la persona tiene un chat por donde mandarlo. */
    hasChat: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const charge = useCharge(workspace.id, source);
    const [kind, setKind] = useState<PaymentLinkKind>('payment');
    const [concept, setConcept] = useState('');
    const [amount, setAmount] = useState('');
    const [hours, setHours] = useState<number>(DEFAULT_CHARGE_HOURS);
    const [send, setSend] = useState(true);
    const [problem, setProblem] = useState<ReturnType<typeof chargeProblem>>(null);
    // El enlace creado que hay que copiar a mano (no salió por el chat, o se pidió solo crearlo).
    const [created, setCreated] = useState<{ link: PaymentLink; note: string | null } | null>(null);
    const money = currency ?? workspace.currency;
    const viaChat = source.kind === 'chat' || (hasChat && send);

    const close = (next: boolean) => {
        if (!next) {
            setCreated(null);
            setProblem(null);
            setConcept('');
            setAmount('');
            setKind('payment');
            setHours(DEFAULT_CHARGE_HOURS);
            setSend(true);
            charge.reset();
        }
        onOpenChange(next);
    };

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        const found = chargeProblem(concept, amount);
        setProblem(found);
        const value = parseAmount(amount);
        if (found !== null || value === null) return;
        charge.mutate(
            { kind, concept: concept.trim(), amount: value, hours, ...(viaChat ? { client_id: crypto.randomUUID(), send: true } : { send: false }) },
            {
                onSuccess: (result) => {
                    if (viaChat) {
                        toast.success(t('payments.charge.sent'));
                        close(false);
                    } else {
                        setCreated({ link: result.link, note: null });
                    }
                },
                onError: (error) => {
                    const link = unsentLink(error);
                    if (link) setCreated({ link, note: errorMessage(error, t) });
                    else toast.error(errorMessage(error, t));
                },
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={close}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('payments.charge.title')}</DialogTitle>
                    <DialogDescription>{provider ? t('payments.charge.descriptionWith', { provider }) : t('payments.charge.description')}</DialogDescription>
                </DialogHeader>
                {created ? (
                    <div className="igr:space-y-3" data-testid="charge-created">
                        {created.note ? <Callout tone="warning">{created.note}</Callout> : <p className="igr:text-support">{t('payments.charge.created')}</p>}
                        <p className="igr:text-support igr:font-medium">
                            {created.link.concept} · {formatMoney(created.link.amount, created.link.currency, workspace.locale)}
                        </p>
                        <div className="igr:flex igr:items-center igr:gap-2">
                            <Input readOnly value={created.link.url ?? ''} aria-label={t('payments.charge.link')} className="igr:font-mono igr:text-xs" />
                            <CopyButton value={created.link.url ?? ''} label={t('payments.charge.copy')} />
                        </div>
                    </div>
                ) : (
                    <form id="igr-charge-form" onSubmit={submit} className="igr:grid igr:gap-3">
                        <SegmentedControl<PaymentLinkKind>
                            label={t('payments.charge.kind')}
                            value={kind}
                            onChange={setKind}
                            options={(['payment', 'deposit'] as const).map((k) => ({ value: k, label: t(`payments.kinds.${k}`) }))}
                        />
                        <div className="igr:space-y-1">
                            <Label htmlFor="charge-concept">{t('payments.charge.concept')}</Label>
                            <Input id="charge-concept" maxLength={MAX_CONCEPT} placeholder={t(`payments.charge.conceptHint.${kind}`)} value={concept} onChange={(e) => setConcept(e.target.value)} />
                            <FieldError message={problem === 'concept' ? t('payments.charge.problems.concept') : undefined} />
                        </div>
                        <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                            <div className="igr:space-y-1">
                                <Label htmlFor="charge-amount">{t('payments.charge.amount', { currency: money })}</Label>
                                <Input id="charge-amount" inputMode="decimal" autoComplete="off" value={amount} onChange={(e) => setAmount(e.target.value)} />
                                <FieldError message={problem === 'amount' ? t('payments.charge.problems.amount') : undefined} />
                            </div>
                            <div className="igr:space-y-1">
                                <Label htmlFor="charge-hours">{t('payments.charge.hours')}</Label>
                                <Select id="charge-hours" value={String(hours)} onChange={(e) => setHours(Number(e.target.value))}>
                                    {CHARGE_HOURS.map((h) => (
                                        <option key={h} value={h}>
                                            {t(`payments.charge.hoursOptions.${h}`)}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        </div>
                        {parseAmount(amount) !== null ? (
                            <p className="igr:text-caption igr:text-muted-foreground" data-testid="charge-preview">
                                {t(`payments.charge.preview.${kind}`, { amount: formatMoney(parseAmount(amount) ?? 0, money, workspace.locale) })}
                            </p>
                        ) : null}
                        {source.kind === 'lead' && hasChat ? (
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                <Checkbox checked={send} onChange={(e) => setSend(e.target.checked)} />
                                {t('payments.charge.sendChat')}
                            </label>
                        ) : null}
                    </form>
                )}
                <DialogFooter>
                    {created ? (
                        <Button onClick={() => close(false)}>{t('payments.charge.done')}</Button>
                    ) : (
                        <>
                            <Button variant="outline" onClick={() => close(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" form="igr-charge-form" loading={charge.isPending}>
                                {viaChat ? t('payments.charge.submitSend') : t('payments.charge.submitCreate')}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
