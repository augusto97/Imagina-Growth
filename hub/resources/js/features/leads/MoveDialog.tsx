import type { TFunction } from 'i18next';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import type { MoveExtra } from './api';
import { useLostReasons } from './close/api';
import { lostBody, lostStart } from './close/lost';
import { LostReasonField } from './close/LostReasonField';
import type { LostHint } from './close/types';
import type { PreviousOrder, Stage } from './types';

/** El lead sale de ganado: de qué etapa, con cuánto, si la venta es un pedido de la tienda y lo que ya había pagado (0.85.0). */
export interface LeavingWon {
    stage: string;
    value: string | null;
    order: boolean;
    paid?: string | null;
    won_by_payment?: boolean;
    /** Se ganó mientras la pantalla lo mostraba abierto: seguramente acaba de pagar. */
    justNow?: boolean;
}

/** Qué pasa con la venta al sacarlo de ganado: el pedido y lo que ya pagó siguen contando; el valor que se le puso a mano, no. */
function leaveText(leaving: LeavingWon, t: TFunction, money: (v: string) => string): string {
    if (leaving.order) return t('leads.move.leaveOrder');
    const paid = Number(leaving.paid ?? 0) > 0 ? money(leaving.paid ?? '0') : null;
    if (paid !== null && leaving.won_by_payment) return t('leads.move.leavePaid', { paid });
    if (leaving.value === null) return t('leads.move.leaveSale');
    return paid !== null ? t('leads.move.leaveValuePaid', { value: money(leaving.value), paid }) : t('leads.move.leaveValue', { value: money(leaving.value) });
}

/**
 * Lo que hace falta para mover un lead: al ganar, el valor (va a los anuncios) o si es la venta del pedido con el que ya se había
 * ganado; al perder, el motivo, ya marcado si se leyó en la conversación (0.92.0). Al sacarlo de ganado dice antes qué pasa con esa venta (0.84.0).
 */
export function MoveDialog({
    stage,
    initialValue,
    previousOrder = null,
    leaving = null,
    lostHint = null,
    back,
    onCancel,
    onConfirm,
    onPart,
}: {
    stage: Stage | null;
    initialValue: string | null;
    previousOrder?: PreviousOrder | null;
    leaving?: LeavingWon | null;
    lostHint?: LostHint | null;
    /** A dónde vuelve el foco al cerrar (en el tablero, a la tarjeta que se movió). */
    back?: ((e: Event) => void) | undefined;
    onCancel: () => void;
    onConfirm: (extra: MoveExtra) => void;
    /** «Solo pagó una parte» (0.85.0): se anota ese pago en vez de contar la venta completa. Trae el valor que ya se había escrito. */
    onPart?: (value: string) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const order = stage?.kind === 'won' ? previousOrder : null;
    const [sale, setSale] = useState<'order' | 'other'>('order');
    const [value, setValue] = useState(order ? '' : (initialValue ?? ''));
    const [reason, setReason] = useState(() => lostStart(lostHint));
    const kind = stage?.kind ?? 'open';
    const reasons = useLostReasons(workspace.id, kind === 'lost');
    const money = (v: string) => formatMoney(v, workspace.currency, workspace.locale);
    const sameOrder = order !== null && sale === 'order';
    const from = leaving?.stage ?? '';
    const title = kind === 'won' ? t('leads.move.wonTitle') : kind === 'lost' ? t('leads.move.lostTitle') : t('leads.move.leaveTitle', { stage: from });
    const help =
        kind === 'won'
            ? sameOrder
                ? t('leads.move.sameOrderHelp')
                : t('leads.move.wonHelp')
            : leaving
              ? [
                    leaving.justNow ? t('leads.move.justNow', { stage: from }) : null,
                    leaving.justNow ? t('leads.move.leaveJustNow') : leaveText(leaving, t, money),
                ]
                    .filter(Boolean)
                    .join(' ')
              : t('leads.move.lostHelp');
    return (
        <Dialog open={stage !== null} onOpenChange={(open) => (!open ? onCancel() : undefined)}>
            <DialogContent onCloseAutoFocus={back}>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{help}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        onConfirm({
                            ...(kind === 'won' ? (sameOrder ? {} : { value: value === '' ? null : value }) : {}),
                            ...(order ? { same_order: sameOrder } : {}),
                            ...(kind === 'lost' ? lostBody(reason, reasons.data) : {}),
                            ...(leaving ? { leave_won: true } : {}),
                        });
                    }}
                >
                    {order ? (
                        <SegmentedControl
                            label={t('leads.move.whichSale')}
                            value={sale}
                            onChange={setSale}
                            options={[
                                { value: 'order', label: t(order.number !== null ? 'leads.move.theOrder' : 'leads.move.itsOrder', { number: order.number, value: money(order.amount) }) },
                                { value: 'other', label: t('leads.move.otherSale') },
                            ]}
                        />
                    ) : null}
                    {kind === 'won' && !sameOrder ? (
                        <div className="igr:space-y-1">
                            <Label htmlFor="lead-won-value">{t('leads.move.value')}</Label>
                            <MoneyInput id="lead-won-value" currency={workspace.currency} locale={workspace.locale} value={value} onValueChange={setValue} autoFocus />
                            {onPart ? (
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {t('leads.move.whole')}{' '}
                                    <Button type="button" variant="link" className="igr:h-auto igr:p-0 igr:text-caption igr:pointer-coarse:h-10" onClick={() => onPart(value)}>
                                        {t('leads.move.part')}
                                    </Button>
                                </p>
                            ) : null}
                        </div>
                    ) : null}
                    {kind === 'lost' ? <LostReasonField value={reason} onChange={setReason} hint={lostHint} autoFocus /> : null}
                    {leaving && kind === 'open' ? <p className="igr:text-support igr:text-muted-foreground">{t('leads.move.buyAgain')}</p> : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onCancel}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" autoFocus={kind === 'lost' && lostHint !== null}>{kind === 'won' ? t('leads.move.markWon') : kind === 'lost' ? t('leads.move.markLost') : t('leads.move.moveTo', { stage: stage?.label })}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
