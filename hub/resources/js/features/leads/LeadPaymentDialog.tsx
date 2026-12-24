import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { errorMessage } from '@/features/contacts/errors';
import { RecordPaymentDialog } from '@/features/payments/RecordPaymentDialog';
import { useContactQuotes } from '@/features/sales-quotes/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { moneyText } from '@/lib/money';
import { toast } from '@/stores/toast';
import { useRecordLeadPayment } from './api';
import { partlyPaid } from './logic';
import type { LeadRow } from './types';

/** Sin `contact` no se sabe si debe una cotización: el pago se anota como siempre. */
export type PayingLead = Pick<LeadRow, 'id' | 'value' | 'won_at' | 'paid' | 'won_by_payment'> & Partial<Pick<LeadRow, 'contact'>>;

/** Lo que se elige en «¿De qué es el pago?» si no es de ninguna cotización. */
const OTHER = 'otra';

/**
 * «Anotar un pago» de un lead (0.85.0, modulos.md M18): lo que pagó en efectivo, por transferencia o con datáfono. Dice antes qué cambia: si
 * estaba abierto queda ganado y en las ventas cuenta lo que va pagando; si lo ganó el equipo, su venta ya contaba con su valor. `value` es el
 * valor del negocio que se acababa de escribir al marcarlo ganado. Si aceptó una cotización que todavía debe (0.92.0), sale elegida: el pago va
 * por ella y su anticipo queda pagado, en vez de sumar aparte.
 */
export function LeadPaymentDialog({ open, lead, value, wonLabel, onClose }: { open: boolean; lead: PayingLead; value?: string; wonLabel: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const pay = useRecordLeadPayment(workspace.id, lead.id);
    const [total, setTotal] = useState('');
    const [of, setOf] = useState<string | null>(null);
    const mine = useContactQuotes(workspace.id, open ? (lead.contact?.id ?? null) : null);
    const owed = (mine.data?.data ?? []).filter((q) => q.state === 'accepted' && q.can.pay && q.money !== null && !q.money.processing && Number(q.money.left) > 0);
    const quote = of === OTHER ? undefined : (owed.find((q) => q.id === of) ?? owed[0]);
    const money = (v: string) => formatMoney(v, workspace.currency, workspace.locale);
    const worth = value !== undefined && value !== '' ? value : (lead.value ?? '');
    const known = Number(worth) > 0;
    const due = partlyPaid({ value: worth, paid: lead.paid })?.due ?? null;
    const byTeam = lead.won_at !== null && !lead.won_by_payment && Number(lead.value ?? 0) > 0;
    const help = [
        due !== null && quote === undefined ? t('leads.payment.due', { due: money(due) }) : null,
        byTeam ? t('leads.payment.byTeam', { value: money(lead.value ?? '0') }) : lead.won_at === null ? t('leads.payment.opens', { stage: wonLabel }) : t('leads.payment.counts'),
    ].filter((line) => line !== null);
    return (
        <RecordPaymentDialog
            open={open}
            help={help.join(' ')}
            // Lo que se sabe de la persona suele estar ya aquí; si no llega, se anota como siempre.
            pending={mine.isPending && mine.isFetching && mine.failureCount === 0}
            currency={quote?.currency ?? workspace.currency}
            // Si ya había pagado algo, lo de siempre es que pague lo que falta; de una cotización, lo que toca: su anticipo o el resto.
            initial={quote?.money ? moneyText(Number(quote.money.next) > 0 ? quote.money.next : quote.money.left) : moneyText(due)}
            problem={pay.isError ? errorMessage(pay.error, t) : null}
            loading={pay.isPending}
            onChange={() => pay.reset()}
            onClose={onClose}
            onSubmit={(payment) =>
                pay.mutate(
                    { ...payment, ...(quote ? { quote_id: quote.id } : known ? (worth !== lead.value ? { value: worth } : {}) : total !== '' ? { value: total } : {}) },
                    {
                        onSuccess: () => {
                            toast.success(t('payments.record.done'));
                            setTotal('');
                            onClose();
                        },
                    },
                )
            }
            notice={
                owed.length > 0 ? (
                    <Field label={t('leads.payment.of')}>
                        {(field) => (
                            <Select {...field} value={quote?.id ?? OTHER} onChange={(e) => setOf(e.target.value)}>
                                {owed.map((q) => (
                                    <option key={q.id} value={q.id}>
                                        {t('leads.payment.ofQuote', { name: q.name, left: formatMoney(q.money?.left ?? '0', q.currency, workspace.locale) })}
                                    </option>
                                ))}
                                <option value={OTHER}>{t('leads.payment.ofOther')}</option>
                            </Select>
                        )}
                    </Field>
                ) : undefined
            }
        >
            {quote !== undefined ? null : known ? (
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
