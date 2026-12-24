import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { errorMessage } from '@/features/contacts/errors';
import { RecordPaymentDialog } from '@/features/payments/RecordPaymentDialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { moneyText } from '@/lib/money';
import { toast } from '@/stores/toast';
import { useRecordLeadPayment } from './api';
import { partlyPaid } from './logic';
import type { LeadRow } from './types';

export type PayingLead = Pick<LeadRow, 'id' | 'value' | 'won_at' | 'paid' | 'won_by_payment'>;

/**
 * «Anotar un pago» de un lead (0.85.0, modulos.md M18): lo que pagó en efectivo, por transferencia o con datáfono. Dice antes qué cambia: si
 * estaba abierto queda ganado y en las ventas cuenta lo que va pagando; si lo ganó el equipo, su venta ya contaba con su valor. `value` es el
 * valor del negocio que se acababa de escribir al marcarlo ganado.
 */
export function LeadPaymentDialog({ open, lead, value, wonLabel, onClose }: { open: boolean; lead: PayingLead; value?: string; wonLabel: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const pay = useRecordLeadPayment(workspace.id, lead.id);
    const [total, setTotal] = useState('');
    const money = (v: string) => formatMoney(v, workspace.currency, workspace.locale);
    const worth = value !== undefined && value !== '' ? value : (lead.value ?? '');
    const known = Number(worth) > 0;
    const due = partlyPaid({ value: worth, paid: lead.paid })?.due ?? null;
    const byTeam = lead.won_at !== null && !lead.won_by_payment && Number(lead.value ?? 0) > 0;
    const help = [
        due !== null ? t('leads.payment.due', { due: money(due) }) : null,
        byTeam ? t('leads.payment.byTeam', { value: money(lead.value ?? '0') }) : lead.won_at === null ? t('leads.payment.opens', { stage: wonLabel }) : t('leads.payment.counts'),
    ].filter((line) => line !== null);
    return (
        <RecordPaymentDialog
            open={open}
            help={help.join(' ')}
            currency={workspace.currency}
            // Si ya había pagado algo, lo de siempre es que pague lo que falta.
            initial={moneyText(due)}
            problem={pay.isError ? errorMessage(pay.error, t) : null}
            loading={pay.isPending}
            onChange={() => pay.reset()}
            onClose={onClose}
            onSubmit={(payment) =>
                pay.mutate(
                    { ...payment, ...(known ? (worth !== lead.value ? { value: worth } : {}) : total !== '' ? { value: total } : {}) },
                    {
                        onSuccess: () => {
                            toast.success(t('payments.record.done'));
                            setTotal('');
                            onClose();
                        },
                    },
                )
            }
        >
            {known ? (
                due === null && !byTeam ? <p className="igr:text-support igr:text-muted-foreground">{t('leads.payment.worth', { value: money(worth) })}</p> : null
            ) : (
                <div className="igr:space-y-1.5">
                    <Label htmlFor={`${id}-total`}>{t('leads.payment.total')}</Label>
                    <MoneyInput id={`${id}-total`} currency={workspace.currency} locale={workspace.locale} value={total} onValueChange={setTotal} aria-describedby={`${id}-total-help`} />
                    <p id={`${id}-total-help`} className="igr:text-caption igr:text-muted-foreground">
                        {t('leads.payment.totalHelp')}
                    </p>
                </div>
            )}
        </RecordPaymentDialog>
    );
}
