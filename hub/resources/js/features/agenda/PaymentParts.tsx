import { CircleAlert, Clock, HandCoins, Undo2, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { errorMessage } from '@/features/contacts/errors';
import { paidInAll } from '@/features/payments/payments';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAgendaMutations } from './api';
import { money, paidWith, PAYMENT_FILTERS } from './model';
import type { AppointmentPayment, PaymentCounts } from './types';

const ICON: Record<keyof PaymentCounts, LucideIcon> = { unplaced: CircleAlert, refund_due: Undo2, held: Clock, balance: HandCoins };

/** Los pagos por resolver (0.79.0): un botón por cada cosa que hay; sin ninguna, no aparece nada. */
export function PaymentFilters({ counts, value, onChange }: { counts: PaymentCounts | undefined; value: keyof PaymentCounts | null; onChange: (next: keyof PaymentCounts | null) => void }) {
    const { t } = useTranslation();
    const shown = PAYMENT_FILTERS.filter((k) => (counts?.[k] ?? 0) > 0 || k === value);
    if (shown.length === 0) return null;
    return (
        <ChipGroup label={t('agenda.pay.filters.label')} className="igr:shrink-0 igr:border-b igr:px-3 igr:py-2">
            {shown.map((k) => (
                <Chip key={k} pressed={value === k} icon={ICON[k]} count={counts?.[k] ?? 0} onClick={() => onChange(value === k ? null : k)}>
                    {t(`agenda.pay.filters.${k}`)}
                </Chip>
            ))}
        </ChipGroup>
    );
}

/** «Pagó $80.000 con Mercado Pago (PSE) · 7 ene 2027, 10:32 a. m. · Pago 123456789»: el número sirve para buscarlo al devolverlo. */
export function PaymentLine({ payment }: { payment: AppointmentPayment }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <span className="igr:block">
            {[paidWith({ ...payment, amount: paidInAll(payment.amount, payment.refunded) }, workspace.locale, t), payment.paid_at !== null ? formatDateTime(payment.paid_at, workspace.locale, workspace.timezone) : ''].filter((x) => x !== '').join(' · ')}
            {payment.payment_id !== null ? (
                <span className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1 igr:text-muted-foreground">
                    <span className="igr:break-all">{t('agenda.pay.number', { id: payment.payment_id })}</span>
                    <CopyButton value={payment.payment_id} label={t('agenda.pay.copyNumber')} size="icon" variant="ghost" className="igr:size-7" />
                </span>
            ) : null}
            <PartBack refunded={payment.refunded} left={payment.amount} currency={payment.currency} />
        </span>
    );
}

/** «Se le devolvieron $30.000: quedan $50.000.» (0.84.0): una parte de un pago que sigue recibido. Nada si no se devolvió nada. */
export function PartBack({ refunded, left, currency }: { refunded: string | null | undefined; left: string | null; currency: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (Number(refunded ?? 0) <= 0) return null;
    const show = (v: string | null) => money(v, currency ?? workspace.currency, workspace.locale);
    return <span className="igr:mt-0.5 igr:block">{t('agenda.pay.refund.part', { amount: show(refunded ?? null), left: show(left) })}</span>;
}

/**
 * «Ya la devolví» (dueño y administradores): la devolución se hace en la pasarela; aquí deja de contar como venta. Con un
 * anticipo (0.82.0), `total` es todo lo que pagó y `several`, si entró en varios pagos: cada uno se devuelve por donde llegó.
 */
export function RefundedButton({ id, payment, name, total, several = false, onDone }: { id: string; payment: AppointmentPayment; name: string; total?: string; several?: boolean; onDone?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { refunded } = useAgendaMutations(workspace.id);
    const canManage = useCan('manageServices');
    const [asking, setAsking] = useState(false);
    if (!canManage) return null;
    const amount = money(total ?? payment.amount, payment.currency ?? workspace.currency, workspace.locale);
    const help = several ? 'agenda.pay.refund.helpSeveral' : payment.payment_id !== null ? 'agenda.pay.refund.help' : 'agenda.pay.refund.helpNoNumber';
    return (
        <>
            <Button size="sm" variant="outline" onClick={() => setAsking(true)}>
                <Undo2 />
                {t('agenda.pay.refund.done')}
            </Button>
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('agenda.pay.refund.title', { amount, name })}
                description={t(help, { provider: payment.provider ?? '', id: payment.payment_id ?? '' })}
                confirmLabel={t('agenda.pay.refund.confirm')}
                loading={refunded.isPending}
                onConfirm={() =>
                    refunded.mutate(id, {
                        onSuccess: () => {
                            toast.success(t('agenda.pay.refund.saved'));
                            setAsking(false);
                            onDone?.();
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </>
    );
}
