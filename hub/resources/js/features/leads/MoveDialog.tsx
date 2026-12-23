import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import type { MoveExtra } from './api';
import type { PreviousOrder, Stage } from './types';

/** El lead sale de ganado: de qué etapa, con cuánto y si la venta es un pedido de la tienda. */
export interface LeavingWon {
    stage: string;
    value: string | null;
    order: boolean;
    /** Se ganó mientras la pantalla lo mostraba abierto: seguramente acaba de pagar. */
    justNow?: boolean;
}

/**
 * Lo que hace falta para mover un lead: al ganar, el valor (va a los anuncios) o si es la venta del pedido con el que ya se había
 * ganado; al perder, el motivo. Al sacarlo de ganado dice antes qué pasa con esa venta (0.84.0).
 */
export function MoveDialog({
    stage,
    initialValue,
    previousOrder = null,
    leaving = null,
    onCancel,
    onConfirm,
}: {
    stage: Stage | null;
    initialValue: string | null;
    previousOrder?: PreviousOrder | null;
    leaving?: LeavingWon | null;
    onCancel: () => void;
    onConfirm: (extra: MoveExtra) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const order = stage?.kind === 'won' ? previousOrder : null;
    const [sale, setSale] = useState<'order' | 'other'>('order');
    const [value, setValue] = useState(order ? '' : (initialValue ?? ''));
    const [reason, setReason] = useState('');
    const kind = stage?.kind ?? 'open';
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
                    leaving.order ? t('leads.move.leaveOrder') : leaving.value !== null ? t('leads.move.leaveValue', { value: money(leaving.value) }) : t('leads.move.leaveSale'),
                ]
                    .filter(Boolean)
                    .join(' ')
              : t('leads.move.lostHelp');
    return (
        <Dialog open={stage !== null} onOpenChange={(open) => (!open ? onCancel() : undefined)}>
            <DialogContent>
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
                            ...(kind === 'lost' ? { lost_reason: reason.trim() || null } : {}),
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
                        </div>
                    ) : null}
                    {kind === 'lost' ? (
                        <div className="igr:space-y-1">
                            <Label htmlFor="lead-lost-reason">{t('leads.move.reason')}</Label>
                            <Input id="lead-lost-reason" maxLength={120} value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t('leads.move.reasonPlaceholder')} autoFocus />
                        </div>
                    ) : null}
                    {leaving && kind === 'open' ? <p className="igr:text-support igr:text-muted-foreground">{t('leads.move.buyAgain')}</p> : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onCancel}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit">{kind === 'won' ? t('leads.move.markWon') : kind === 'lost' ? t('leads.move.markLost') : t('leads.move.moveTo', { stage: stage?.label })}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
