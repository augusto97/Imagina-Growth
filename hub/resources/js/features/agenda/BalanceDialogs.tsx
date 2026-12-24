import { Banknote, Link2, Send } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { errorMessage } from '@/features/contacts/errors';
import { unsentLink } from '@/features/payments/payments';
import { RecordPaymentDialog } from '@/features/payments/RecordPaymentDialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { moneyText } from '@/lib/money';
import { toast } from '@/stores/toast';
import { hasNoChat, useBalanceActions } from './balanceApi';
import { money } from './model';
import type { BalanceDetail, BalancePayment, BookingBalance } from './types';

/** Lo que se está haciendo con el saldo: `ask` es la pregunta al marcar la cita como cumplida. */
export type BalanceStep = 'ask' | 'charge' | 'record' | 'waive' | { undo: BalancePayment } | null;

type Actions = ReturnType<typeof useBalanceActions>;

/**
 * Los diálogos para cobrar lo que falta de una cita (0.82.0, docs/diseno/anticipos-citas.md §4): el enlace, «Ya lo pagó aquí»,
 * deshacerlo, no cobrarlo y la pregunta al marcarla como cumplida. Las cifras vienen del servidor.
 */
export function BalanceDialogs({ id, name, balance, step, onStep }: { id: string; name: string; balance: BookingBalance | BalanceDetail; step: BalanceStep; onStep: (next: BalanceStep) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useBalanceActions(workspace.id, id);
    const due = money(balance.due, balance.currency, workspace.locale);
    const close = () => onStep(null);
    const undoing = step !== null && typeof step === 'object' ? step.undo : null;
    // Con el pago del enlace en proceso no se manda otro: podría pagar dos veces.
    const canCharge = !('can_charge' in balance) || balance.can_charge;
    const send = () =>
        actions.send.mutate(undefined, {
            onSuccess: () => {
                toast.success(t('agenda.pay.balance.charge.sent'));
                close();
            },
            // Se ve por qué no salió y el enlace para copiarlo.
            onError: () => onStep('charge'),
        });

    if (step === 'ask') {
        return (
            <Dialog open onOpenChange={(o) => !o && close()}>
                <DialogContent className="igr:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>{t('agenda.pay.balance.ask.title', { due })}</DialogTitle>
                        <DialogDescription>{t('agenda.pay.balance.ask.help')}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:grid igr:gap-2">
                        <Button onClick={() => onStep('record')}>
                            <Banknote />
                            {t('agenda.pay.balance.ask.here')}
                        </Button>
                        {canCharge ? (
                            <Button variant="outline" loading={actions.send.isPending} onClick={send}>
                                <Send />
                                {t('agenda.pay.balance.ask.link')}
                            </Button>
                        ) : null}
                        <Button variant="ghost" onClick={close}>
                            {t('agenda.pay.balance.ask.later')}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        );
    }
    if (step === 'charge') return <ChargeDialog balance={balance} due={due} name={name} actions={actions} onSend={send} onClose={close} />;
    if (step === 'record') return <RecordDialog balance={balance} due={due} actions={actions} onClose={close} />;
    if (step === 'waive') return <WaiveDialog due={due} actions={actions} onClose={close} />;
    if (undoing !== null) {
        const amount = money(undoing.amount, undoing.currency, workspace.locale);
        return (
            <ConfirmDialog
                open
                onOpenChange={(o) => !o && close()}
                title={t('agenda.pay.balance.undo.title', { amount })}
                description={t('agenda.pay.balance.undo.help')}
                confirmLabel={t('agenda.pay.balance.undo.confirm')}
                loading={actions.undo.isPending}
                onConfirm={() =>
                    actions.undo.mutate(undoing.id, {
                        onSuccess: () => {
                            toast.success(t('agenda.pay.balance.undo.done'));
                            close();
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        );
    }
    return null;
}

/** «Cobrar lo que falta»: el enlace del saldo, por el chat o para copiarlo. Si no salió, dice por qué y deja el enlace a la mano. */
function ChargeDialog({ balance, due, name, actions, onSend, onClose }: { balance: BookingBalance | BalanceDetail; due: string; name: string; actions: Actions; onSend: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const error = actions.send.error ?? actions.link.error;
    const current = 'link' in balance ? balance.link : null;
    const link = actions.link.data?.link ?? unsentLink(error) ?? current;
    const noChat = hasNoChat(actions.send.error);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('agenda.pay.balance.charge.title', { due })}</DialogTitle>
                    <DialogDescription>{t('agenda.pay.balance.charge.help', { name })}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-4" aria-live="polite">
                    {error !== null ? <Callout tone="warning">{errorMessage(error, t)}</Callout> : null}
                    {link?.url ? (
                        <CopyField
                            label={t('agenda.pay.balance.charge.link')}
                            value={link.url}
                            hint={link.expires_at !== null ? t('agenda.pay.balance.charge.until', { when: formatDateTime(link.expires_at, workspace.locale, workspace.timezone) }) : undefined}
                        />
                    ) : null}
                </div>
                <DialogFooter>
                    {link?.url ? null : (
                        <Button variant="outline" loading={actions.link.isPending} onClick={() => actions.link.mutate()}>
                            <Link2 />
                            {t('agenda.pay.balance.charge.create')}
                        </Button>
                    )}
                    {noChat ? (
                        <Button onClick={onClose}>{t('agenda.pay.balance.charge.close')}</Button>
                    ) : (
                        <Button loading={actions.send.isPending} onClick={onSend}>
                            <Send />
                            {t('agenda.pay.balance.charge.send')}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** «Ya lo pagó aquí»: todo lo que falta (ya escrito) o una parte, con qué y una nota para el equipo. */
function RecordDialog({ balance, due, actions, onClose }: { balance: BookingBalance | BalanceDetail; due: string; actions: Actions; onClose: () => void }) {
    const { t } = useTranslation();
    const processing = 'link' in balance && balance.link?.processing === true;
    return (
        <RecordPaymentDialog
            open
            title={t('agenda.pay.balance.record.title')}
            help={t('agenda.pay.balance.record.help', { due })}
            notice={processing ? <Callout tone="warning">{t('agenda.pay.balance.record.processing')}</Callout> : null}
            currency={balance.currency}
            initial={moneyText(balance.due)}
            problem={actions.paid.isError ? errorMessage(actions.paid.error, t) : null}
            loading={actions.paid.isPending}
            onChange={() => actions.paid.reset()}
            onSubmit={(payment) =>
                actions.paid.mutate(payment, {
                    onSuccess: () => {
                        toast.success(t('agenda.pay.balance.record.done'));
                        onClose();
                    },
                })
            }
            onClose={onClose}
        />
    );
}

/** «No cobrar lo que falta» (dueño y administradores), con el motivo. */
function WaiveDialog({ due, actions, onClose }: { due: string; actions: Actions; onClose: () => void }) {
    const { t } = useTranslation();
    const id = useId();
    const [reason, setReason] = useState('');
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={t('agenda.pay.balance.waive.title', { due })}
            description={t('agenda.pay.balance.waive.help')}
            confirmLabel={t('agenda.pay.balance.waive.confirm')}
            confirmDisabled={reason.trim() === ''}
            loading={actions.waive.isPending}
            onConfirm={() =>
                actions.waive.mutate(reason.trim(), {
                    onSuccess: () => {
                        toast.success(t('agenda.pay.balance.waive.done'));
                        onClose();
                    },
                    onError: (e) => toast.error(errorMessage(e, t)),
                })
            }
        >
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-reason`}>{t('agenda.pay.balance.waive.reason')}</Label>
                <Input id={`${id}-reason`} value={reason} maxLength={255} placeholder={t('agenda.pay.balance.waive.placeholder')} onChange={(e) => setReason(e.target.value)} />
            </div>
        </ConfirmDialog>
    );
}
