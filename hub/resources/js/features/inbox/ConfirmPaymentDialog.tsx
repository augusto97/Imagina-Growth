import { BadgeCheck, ReceiptText } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConfirmPayment, useContactPanel } from './api';
import { PAID_MESSAGE_MAX, confirmBody, confirmState, confirmableOrders, initialOrder, resultToast, showReceiptConfirm } from './chatPayment';

/**
 * «Confirmar pago» (0.32.0, revisión de módulos C4): quien atiende el chat vio el comprobante y da por pagado el pedido.
 * Elige el pedido (si hay varios esperando pago), decide si avisarle al cliente y puede cambiar el mensaje. Se abre
 * desde los pedidos del perfil o desde el comprobante en el chat (`receiptMessageId`). Solo se monta abierto.
 */
export function ConfirmPaymentDialog({
    conversationId,
    orderId,
    receiptMessageId,
    receiptLabel,
    onClose,
}: {
    conversationId: string;
    orderId?: string | null;
    receiptMessageId?: string | null;
    receiptLabel?: string | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const panel = useContactPanel(workspace.id, conversationId);
    const confirm = useConfirmPayment(workspace.id, conversationId);
    const orders = confirmableOrders(panel.data);
    const [picked, setPicked] = useState<string | null>(null);
    const selected = orders.find((o) => o.id === (picked ?? initialOrder(orders, orderId))) ?? null;
    const [notify, setNotify] = useState(true);
    const defaultText = selected ? t('inbox.payment.defaultMessage', { number: selected.number ?? '' }) : '';
    const [text, setText] = useState<string | null>(null);
    const message = text ?? defaultText;
    const state = selected ? confirmState(selected) : 'hidden';

    const submit = () => {
        if (!selected || state !== 'ready') return;
        confirm.mutate(confirmBody(selected.id, notify, message, defaultText, receiptMessageId), {
            onSuccess: (r) => {
                const shown = resultToast(r);
                const title = t(shown.key, { number: r.order.number });
                if (shown.tone === 'success') toast.success(title, shown.detail ?? undefined);
                else toast.info(title, shown.detail ?? undefined);
                onClose();
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    };

    return (
        <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('inbox.payment.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.payment.help')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {receiptLabel ? (
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:text-muted-foreground">
                            <ReceiptText className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
                            {t('inbox.payment.receipt', { detail: receiptLabel })}
                        </p>
                    ) : null}
                    {panel.isPending ? (
                        <p className="igr:text-support igr:text-muted-foreground">{t('inbox.payment.loading')}</p>
                    ) : orders.length === 0 ? (
                        <Callout tone="neutral">{t('inbox.payment.noOrders')}</Callout>
                    ) : (
                        <fieldset className="igr:space-y-1.5">
                            <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('inbox.payment.order')}</legend>
                            {orders.map((o) => (
                                <label
                                    key={o.id}
                                    className={cn(
                                        'igr:flex igr:cursor-pointer igr:items-center igr:justify-between igr:gap-2 igr:rounded-lg igr:border igr:px-3 igr:py-2 igr:text-support',
                                        selected?.id === o.id ? 'igr:border-primary/50 igr:bg-brand-soft' : 'igr:border-border',
                                    )}
                                >
                                    <span className="igr:flex igr:items-center igr:gap-2">
                                        <input
                                            type="radio"
                                            name={`pay-order-${conversationId}`}
                                            value={o.id}
                                            checked={selected?.id === o.id}
                                            onChange={() => {
                                                setPicked(o.id);
                                                setText(null);
                                            }}
                                        />
                                        #{o.number ?? '—'} · {t(`orderStatus.${o.status}`, { defaultValue: o.status })}
                                    </span>
                                    <span className="igr:tabular-nums">{formatMoney(o.total, o.currency ?? workspace.currency, workspace.locale)}</span>
                                </label>
                            ))}
                        </fieldset>
                    )}
                    {state === 'plugin_old' || state === 'site_off' ? (
                        <Callout tone="warning">{t(`inbox.payment.blocked.${state}`)}</Callout>
                    ) : null}
                    {selected && state === 'ready' ? (
                        <div className="igr:space-y-1.5">
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                <Checkbox checked={notify} onChange={(e) => setNotify(e.target.checked)} />
                                {t('inbox.payment.notify')}
                            </label>
                            {notify ? (
                                <>
                                    <Label htmlFor={`pay-msg-${conversationId}`} className="igr:sr-only">
                                        {t('inbox.payment.message')}
                                    </Label>
                                    <Textarea
                                        id={`pay-msg-${conversationId}`}
                                        value={message}
                                        onChange={(e) => setText(e.target.value)}
                                        maxLength={PAID_MESSAGE_MAX}
                                        rows={3}
                                    />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.payment.notifyHelp')}</p>
                                </>
                            ) : null}
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('inbox.payment.cancel')}
                        </Button>
                        <Button type="submit" loading={confirm.isPending} disabled={state !== 'ready' || (notify && message.trim() === '')}>
                            <BadgeCheck aria-hidden />
                            {t('inbox.payment.confirm')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * «Confirmar pago» junto al comprobante que leyó la IA (siempre «sin verificar»): abre el diálogo con ese comprobante en
 * la nota del pedido. No se muestra si el cliente no tiene un pedido esperando pago.
 */
export function ReceiptConfirmButton({ conversationId, messageId, direction, label }: { conversationId: string; messageId: string; direction: 'in' | 'out'; label: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const panel = useContactPanel(workspace.id, conversationId);
    const [open, setOpen] = useState(false);
    if (!showReceiptConfirm(direction, true, panel.data)) return null;
    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:py-0.5 igr:text-caption igr:font-medium igr:text-primary igr:outline-none igr:hover:bg-primary/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
            >
                <BadgeCheck className="igr:size-3.5" aria-hidden />
                {t('inbox.payment.open')}
            </button>
            {open ? <ConfirmPaymentDialog conversationId={conversationId} receiptMessageId={messageId} receiptLabel={label} onClose={() => setOpen(false)} /> : null}
        </>
    );
}
