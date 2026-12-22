import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import type { BillingStatus } from '@/features/billing/api';
import { isApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type BillingByHand, type BillingStatusInput, type UsageBrake, useSetBillingStatus } from './api';

/* El estado de cobro de un cliente en Plataforma (0.81.0, modulos.md M21): cómo está, por qué, y ponerlo a mano. */

export interface AccountBillingState {
    id: string;
    name: string;
    billing_status: BillingStatus;
    grace_ends_at?: string | null;
    trial_ends_at?: string | null;
    by_hand?: BillingByHand | null;
    workspaces: { id: string; name: string; usage_status?: UsageBrake; usage_grace_ends_at?: string | null }[];
}

export type BillingChoice = 'auto' | 'trial' | 'grace' | 'active' | 'suspended';
export const BILLING_CHOICES: readonly BillingChoice[] = ['auto', 'trial', 'grace', 'active', 'suspended'];

/** Lo que se manda, o null si falta algo: la fecha de la prueba, los días de gracia o el motivo de lo que queda a mano. */
export function billingInput(choice: BillingChoice, form: { reason: string; until: string; days: number }): BillingStatusInput | null {
    const reason = form.reason.trim();
    if (choice === 'auto') return { status: 'auto' };
    if (choice === 'trial') return form.until === '' ? null : { status: 'trial', until: form.until };
    if (reason === '') return null;
    if (choice === 'grace') return form.days >= 1 && form.days <= 60 ? { status: 'grace', grace_days: form.days, reason } : null;
    return { status: choice, reason, ...(form.until !== '' ? { until: form.until } : {}) };
}

/** Mañana (AAAA-MM-DD): lo más pronto que puede terminar una prueba o un estado puesto a mano. */
export function tomorrow(now: Date = new Date()): string {
    return new Date(now.getTime() + 86_400_000).toISOString().slice(0, 10);
}

const TONE = { trial: 'secondary', active: 'success', grace: 'warning', suspended: 'destructive' } as const;

/** Cómo está el cobro de la cuenta: el estado, hasta cuándo, si lo puso alguien a mano y qué negocios se frenaron por volumen. */
export function BillingStateNote({ account: a, locale, className }: { account: AccountBillingState; locale: string; className?: string }) {
    const { t } = useTranslation();
    const hand = a.by_hand ?? null;
    const lines = [
        a.billing_status === 'trial' ? (a.trial_ends_at ? t('platform.billing.trialUntil', { date: formatDate(a.trial_ends_at, locale) }) : t('platform.billing.trialOpen')) : null,
        a.billing_status === 'grace' && a.grace_ends_at && !hand ? t('platform.accounts.graceUntil', { date: formatDate(a.grace_ends_at, locale) }) : null,
        hand ? (hand.until ? t('platform.billing.byHandUntil', { date: formatDate(hand.until, locale) }) : t('platform.billing.byHand')) : null,
        hand ? [hand.reason ? t('platform.billing.quoted', { reason: hand.reason }) : null, hand.by].filter((x) => x !== null).join(' · ') : null,
        ...a.workspaces
            .filter((ws) => ws.usage_status)
            .map((ws) =>
                ws.usage_status === 'suspended'
                    ? t('platform.billing.usageSuspended', { business: ws.name })
                    : t('platform.billing.usageGrace', { business: ws.name, date: formatDate(ws.usage_grace_ends_at, locale) }),
            ),
    ].filter((l) => l !== null && l !== '');
    return (
        <div className={className}>
            <Badge variant={TONE[a.billing_status]}>{t(`billing.status.${a.billing_status}`)}</Badge>
            {lines.map((l) => (
                <div key={l} className="igr:mt-1 igr:max-w-56 igr:text-xs igr:break-words igr:text-muted-foreground">
                    {l}
                </div>
            ))}
        </div>
    );
}

/** El botón que abre el cambio, con el nombre del cliente para el lector de pantalla. */
export function ChangeBillingState({ account }: { account: AccountBillingState }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button size="sm" variant="outline" aria-label={t('platform.billing.changeFor', { account: account.name })} onClick={() => setOpen(true)}>
                {t('platform.billing.change')}
            </Button>
            {open ? <BillingStateDialog account={account} onClose={() => setOpen(false)} /> : null}
        </>
    );
}

function BillingStateDialog({ account, onClose }: { account: AccountBillingState; onClose: () => void }) {
    const { t } = useTranslation();
    const save = useSetBillingStatus();
    const [choice, setChoice] = useState<BillingChoice>(account.by_hand ? 'auto' : account.billing_status === 'active' ? 'suspended' : 'active');
    const [reason, setReason] = useState('');
    const [until, setUntil] = useState('');
    const [days, setDays] = useState('7');
    const input = billingInput(choice, { reason, until, days: Number(days) });
    const submit = () =>
        input &&
        save.mutate(
            { account: account.id, ...input },
            {
                onSuccess: (r) => {
                    toast.success(t('platform.billing.saved', { account: account.name, status: t(`billing.status.${r.billing_status}`) }));
                    onClose();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <Dialog open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('platform.billing.title', { account: account.name })}</DialogTitle>
                    <DialogDescription>{t('platform.billing.help')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-4 igr:text-sm">
                    <label className="igr:block igr:space-y-1">
                        <span className="igr:font-medium">{t('platform.billing.choice')}</span>
                        <Select value={choice} onChange={(e) => setChoice(e.target.value as BillingChoice)}>
                            {BILLING_CHOICES.map((c) => (
                                <option key={c} value={c}>
                                    {t(`platform.billing.choices.${c}.label`)}
                                </option>
                            ))}
                        </Select>
                        <span className="igr:block igr:text-xs igr:text-muted-foreground">{t(`platform.billing.choices.${choice}.help`)}</span>
                    </label>
                    {choice === 'grace' ? (
                        <label className="igr:block igr:space-y-1">
                            <span className="igr:font-medium">{t('platform.billing.days')}</span>
                            <Input type="number" min={1} max={60} value={days} onChange={(e) => setDays(e.target.value)} className="igr:w-24" />
                        </label>
                    ) : null}
                    {choice === 'trial' || choice === 'active' || choice === 'suspended' ? (
                        <label className="igr:block igr:space-y-1">
                            <span className="igr:font-medium">{t(choice === 'trial' ? 'platform.billing.trialEnd' : 'platform.billing.until')}</span>
                            <Input type="date" value={until} min={tomorrow()} onChange={(e) => setUntil(e.target.value)} className="igr:w-44" />
                        </label>
                    ) : null}
                    {choice === 'grace' || choice === 'active' || choice === 'suspended' ? (
                        <label className="igr:block igr:space-y-1">
                            <span className="igr:font-medium">{t('platform.billing.reason')}</span>
                            <Input value={reason} maxLength={200} onChange={(e) => setReason(e.target.value)} placeholder={t('platform.billing.reasonPlaceholder')} />
                            <span className="igr:block igr:text-xs igr:text-muted-foreground">{t('platform.billing.reasonHelp')}</span>
                        </label>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button loading={save.isPending} disabled={input === null} onClick={submit}>
                        {t('platform.billing.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
