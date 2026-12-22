import { Ban, Clock3, MapPin, Wallet } from 'lucide-react';
import { type ChangeEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import {
    type AddressDraft,
    type DiscountType,
    EMPTY_ADDRESS,
    type OrderActionKind,
    type OrderActionsOfOrder,
    type OrdersData,
    type OrdersSettings,
    addressBody,
    addressValid,
    canWithdraw,
    discountError,
    hoursOptions,
    openActionKey,
    orderActionButtons,
    ordersBody,
    ordersChanged,
    useOrdersSettings,
    useRequestOrderAction,
    useSaveOrdersSettings,
    useWithdrawOrderAction,
} from './orderActions';

const ICONS: Record<OrderActionKind, typeof Ban> = { cancel: Ban, address: MapPin, prepay: Wallet };

/**
 * Pedidos desde el chat (0.48.0) en «Últimos pedidos» del perfil: la pregunta que espera al cliente (con «Retirar») o los
 * botones «Cancelar», «Cambiar dirección» y, en la contraentrega, «Pagar ya». Cada uno le pregunta al cliente con
 * botones; la tienda solo cambia si él toca «Sí».
 */
export function OrderActionsRow({ conversationId, order }: { conversationId: string; order: OrderActionsOfOrder & { id: string; number: string | null } }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState<OrderActionKind | null>(null);
    const withdraw = useWithdrawOrderAction(workspace.id, conversationId);
    const number = order.number ?? '—';
    const pending = order.open_action ?? null;

    if (pending) {
        return (
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2 igr:rounded-md igr:bg-muted/60 igr:px-2 igr:py-1.5 igr:text-support">
                <span className="igr:flex igr:min-w-0 igr:items-start igr:gap-1.5">
                    <Clock3 className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning" aria-hidden />
                    <span>
                        {t(openActionKey(pending))}
                        <span className="igr:block igr:text-muted-foreground">
                            {t(`inbox.orderActions.by.${pending.requested_by}`)}
                            {pending.expires_at ? ` · ${t('inbox.orderActions.until', { when: formatDateTime(pending.expires_at, workspace.locale, workspace.timezone) })}` : ''}
                        </span>
                    </span>
                </span>
                {canWithdraw(pending) ? (
                    <Button
                        size="sm"
                        variant="ghost"
                        className="igr:h-6 igr:shrink-0 igr:px-2"
                        loading={withdraw.isPending}
                        onClick={() =>
                            withdraw.mutate(pending.id, {
                                onSuccess: () => toast.success(t('inbox.orderActions.withdrawn')),
                                onError: (e) => toast.error(errorMessage(e, t)),
                            })
                        }
                    >
                        {t('inbox.orderActions.withdraw')}
                    </Button>
                ) : null}
            </div>
        );
    }

    const buttons = orderActionButtons(order);
    if (buttons.length === 0) return null;
    // El porqué de cada botón apagado, a la vista (0.81.0): en el celular el título del botón no se puede ver.
    const reasons = [...new Set(buttons.flatMap((b) => (b.blocked === null ? [] : [b.blocked])))];
    const reasonId = (reason: string) => `order-blocked-${order.id}-${reason}`;
    return (
        <>
            <div className="igr:flex igr:flex-wrap igr:gap-1">
                {buttons.map((b) => {
                    const Icon = ICONS[b.kind];
                    return (
                        <Button
                            key={b.kind}
                            size="sm"
                            variant="outline"
                            className="igr:h-7 igr:px-2"
                            disabled={b.blocked !== null}
                            aria-describedby={b.blocked !== null ? reasonId(b.blocked) : undefined}
                            title={b.blocked !== null ? t(`inbox.orderActions.blocked.${b.blocked}`) : undefined}
                            onClick={() => setOpen(b.kind)}
                        >
                            <Icon aria-hidden />
                            {t(`inbox.orderActions.${b.kind}`)}
                        </Button>
                    );
                })}
            </div>
            {reasons.map((reason) => (
                <p key={reason} id={reasonId(reason)} className="igr:text-caption igr:text-muted-foreground">
                    {/* Con otros botones que sí se pueden, se dice de cuál se habla. */}
                    {buttons.some((b) => b.blocked === null) || reasons.length > 1 ? (
                        <span className="igr:font-medium">
                            {buttons
                                .filter((b) => b.blocked === reason)
                                .map((b) => t(`inbox.orderActions.${b.kind}`))
                                .join(', ')}
                            {': '}
                        </span>
                    ) : null}
                    {t(`inbox.orderActions.blocked.${reason}`)}
                </p>
            ))}
            {open === 'address' ? <AddressDialog conversationId={conversationId} orderId={order.id} number={number} onClose={() => setOpen(null)} /> : null}
            {open === 'cancel' || open === 'prepay' ? <AskDialog conversationId={conversationId} orderId={order.id} number={number} kind={open} onClose={() => setOpen(null)} /> : null}
        </>
    );
}

/** Cancelar o pagar ya: una confirmación que dice qué le llega al cliente (y el descuento del pago anticipado). */
function AskDialog({ conversationId, orderId, number, kind, onClose }: { conversationId: string; orderId: string; number: string; kind: 'cancel' | 'prepay'; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const request = useRequestOrderAction(workspace.id, conversationId);
    const settings = useOrdersSettings(workspace.id, kind === 'prepay');
    const prepay = settings.data?.settings.prepay;
    const discount = prepay ? discountText(prepay.discount_type, prepay.discount_value, workspace.currency, workspace.locale) : null;

    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => (o ? null : onClose())}
            title={t(kind === 'cancel' ? 'inbox.orderActions.cancelTitle' : 'inbox.orderActions.prepayTitle', { number })}
            description={
                kind === 'cancel' ? (
                    t('inbox.orderActions.cancelHelp')
                ) : (
                    <>
                        {t('inbox.orderActions.prepayHelp', { hours: prepay?.hours ?? 24 })}{' '}
                        {prepay ? (discount ? t('inbox.orderActions.prepayDiscount', { discount }) : t('inbox.orderActions.prepayNoDiscount')) : null}
                    </>
                )
            }
            confirmLabel={t('inbox.orderActions.ask')}
            cancelLabel={t('inbox.orderActions.cancelLabel')}
            tone={kind === 'cancel' ? 'danger' : 'default'}
            loading={request.isPending}
            onConfirm={() =>
                request.mutate(
                    { order_id: orderId, kind },
                    {
                        onSuccess: () => {
                            toast.success(t('inbox.orderActions.asked'));
                            onClose();
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    },
                )
            }
        />
    );
}

/** «Cambiar dirección»: la dirección nueva, que el cliente confirma con un botón en el chat. */
function AddressDialog({ conversationId, orderId, number, onClose }: { conversationId: string; orderId: string; number: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const request = useRequestOrderAction(workspace.id, conversationId);
    const [draft, setDraft] = useState<AddressDraft>(EMPTY_ADDRESS);
    const [tried, setTried] = useState(false);
    const valid = addressValid(draft);
    const set = (key: keyof AddressDraft) => (e: ChangeEvent<HTMLInputElement>) => setDraft((d) => ({ ...d, [key]: e.target.value }));
    const field = (key: keyof AddressDraft, max: number, required = false) => (
        <div className="igr:space-y-1.5">
            <Label htmlFor={`oac-${key}`}>{t(`inbox.orderActions.fields.${key}`)}</Label>
            <Input id={`oac-${key}`} value={draft[key]} maxLength={max} aria-required={required} onChange={set(key)} autoComplete="off" />
        </div>
    );

    const submit = () => {
        setTried(true);
        if (!valid) return;
        request.mutate(
            { order_id: orderId, kind: 'address', address: addressBody(draft) },
            {
                onSuccess: () => {
                    toast.success(t('inbox.orderActions.asked'));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('inbox.orderActions.addressTitle', { number })}</DialogTitle>
                    <DialogDescription>{t('inbox.orderActions.addressHelp')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {field('address_1', 200, true)}
                    {field('address_2', 200)}
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        {field('city', 100, true)}
                        {field('state', 100)}
                    </div>
                    {field('postcode', 20)}
                    {tried && !valid ? <p className="igr:text-support igr:text-destructive">{t('inbox.orderActions.addressInvalid')}</p> : null}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('inbox.orderActions.cancelLabel')}
                        </Button>
                        <Button type="submit" loading={request.isPending}>
                            {t('inbox.orderActions.ask')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** «5 %» o «$ 5.000»; null sin descuento. */
function discountText(type: DiscountType, value: string, currency: string, locale: string): string | null {
    if (type === 'none' || !(Number(value) > 0)) return null;
    return type === 'percent' ? `${formatNumber(Number(value), locale)} %` : formatMoney(value, currency, locale);
}

/** Ajustes de la bandeja → «Pedidos desde el chat» (0.48.0): cancelar desde la contraentrega, pago anticipado y sus cifras. */
export function OrdersCard() {
    const { workspace } = useWorkspace();
    const data = useOrdersSettings(workspace.id);
    if (data.isError) return <ErrorState error={data.error} onRetry={() => void data.refetch()} />;
    if (data.isPending) return <Skeleton className="igr:h-48" />;
    return <OrdersForm key={JSON.stringify(data.data.settings)} data={data.data} />;
}

function OrdersForm({ data }: { data: OrdersData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const save = useSaveOrdersSettings(workspace.id);
    const [draft, setDraft] = useState<OrdersSettings>(() => ({ prepay: { ...data.settings.prepay }, cod_cancel: data.settings.cod_cancel }));
    const setPrepay = (patch: Partial<OrdersSettings['prepay']>) => setDraft((d) => ({ ...d, prepay: { ...d.prepay, ...patch } }));
    const error = discountError(draft, data.limits.percent_max);
    const s = data.stats;
    const currency = s.prepay.currency ?? workspace.currency;
    const money = (v: string) => formatMoney(v, currency, workspace.locale);

    return (
        <Card className="igr:flex igr:flex-col">
            <CardHeader>
                <CardTitle>{t('inbox.orderActions.settings.title')}</CardTitle>
                <CardDescription>{t('inbox.orderActions.settings.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:flex-1 igr:space-y-5">
                {data.plugin.old_sites.length > 0 ? (
                    <Callout tone="warning">
                        {t('inbox.orderActions.settings.oldPlugin', { version: data.plugin.version, sites: data.plugin.old_sites.map((site) => site.name).join(', ') })}
                    </Callout>
                ) : null}
                <Switch
                    checked={draft.cod_cancel}
                    disabled={!canManage}
                    onCheckedChange={(v) => setDraft((d) => ({ ...d, cod_cancel: v }))}
                    label={t('inbox.orderActions.settings.codCancel')}
                    description={t('inbox.orderActions.settings.codCancelHelp')}
                />
                <div className="igr:space-y-3">
                    <Switch
                        checked={draft.prepay.enabled}
                        disabled={!canManage}
                        onCheckedChange={(v) => setPrepay({ enabled: v })}
                        label={t('inbox.orderActions.settings.prepay')}
                        description={t('inbox.orderActions.settings.prepayHelp')}
                    />
                    <div className="igr:grid igr:gap-3 igr:pl-1 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="orders-discount-type">{t('inbox.orderActions.settings.discountType')}</Label>
                            <Select id="orders-discount-type" value={draft.prepay.discount_type} disabled={!canManage} onChange={(e) => setPrepay({ discount_type: e.target.value as DiscountType })}>
                                {(['percent', 'fixed', 'none'] as const).map((type) => (
                                    <option key={type} value={type}>
                                        {t(`inbox.orderActions.settings.discountTypes.${type}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {draft.prepay.discount_type !== 'none' ? (
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="orders-discount-value">{t('inbox.orderActions.settings.discountValue')}</Label>
                                <MoneyInput
                                    id="orders-discount-value"
                                    currency={workspace.currency}
                                    locale={workspace.locale}
                                    percent={draft.prepay.discount_type === 'percent'}
                                    value={draft.prepay.discount_value === '0' ? '' : draft.prepay.discount_value}
                                    disabled={!canManage}
                                    aria-invalid={error !== null}
                                    onValueChange={(v) => setPrepay({ discount_value: v })}
                                />
                                {error ? (
                                    <p className="igr:text-support igr:text-destructive">
                                        {t(error === 'max' ? 'inbox.orderActions.settings.discountMax' : 'inbox.orderActions.settings.discountRequired', { max: data.limits.percent_max })}
                                    </p>
                                ) : draft.prepay.discount_type === 'percent' ? (
                                    <p className="igr:text-xs igr:text-muted-foreground">{t('inbox.orderActions.settings.discountPercentHelp', { max: data.limits.percent_max })}</p>
                                ) : null}
                            </div>
                        ) : null}
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="orders-hours">{t('inbox.orderActions.settings.hours')}</Label>
                            <Select id="orders-hours" value={String(draft.prepay.hours)} disabled={!canManage} onChange={(e) => setPrepay({ hours: Number(e.target.value) })}>
                                {hoursOptions(draft.prepay.hours).map((h) => (
                                    <option key={h} value={h}>
                                        {t('inbox.orderActions.settings.hoursValue', { count: h })}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    </div>
                </div>
                <div className="igr:space-y-1.5">
                    <p className="igr:text-xs igr:font-medium igr:text-muted-foreground">{t('inbox.orderActions.settings.stats', { days: s.days })}</p>
                    <dl className="igr:grid igr:gap-2 igr:text-support igr:sm:grid-cols-3">
                        <Stat label={t('inbox.orderActions.settings.statCancel')} value={t('inbox.orderActions.settings.statOf', { done: s.cancel.done, asked: s.cancel.asked })} />
                        <Stat label={t('inbox.orderActions.settings.statAddress')} value={t('inbox.orderActions.settings.statOf', { done: s.address.done, asked: s.address.asked })} />
                        <Stat label={t('inbox.orderActions.settings.statPrepay')} value={t('inbox.orderActions.settings.statOf', { done: s.prepay.paid, asked: s.prepay.offered })} />
                    </dl>
                    {s.prepay.paid > 0 ? (
                        <p className="igr:text-xs igr:text-muted-foreground">
                            {t('inbox.orderActions.settings.statPaidTotal', { total: money(s.prepay.paid_total) })}
                            {Number(s.prepay.discount_total) > 0 ? ` · ${t('inbox.orderActions.settings.statDiscount', { total: money(s.prepay.discount_total) })}` : ''}
                        </p>
                    ) : null}
                </div>
            </CardContent>
            {canManage ? (
                <CardFooter className="igr:justify-end">
                    <Button
                        size="sm"
                        loading={save.isPending}
                        disabled={!ordersChanged(draft, data.settings) || error !== null}
                        onClick={() =>
                            save.mutate(ordersBody(draft), {
                                onSuccess: () => toast.success(t('inbox.orderActions.settings.saved')),
                                onError: (e) => toast.error(errorMessage(e, t)),
                            })
                        }
                    >
                        {t('inbox.orderActions.settings.save')}
                    </Button>
                </CardFooter>
            ) : null}
        </Card>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <div className="igr:rounded-md igr:border igr:border-border igr:px-2.5 igr:py-1.5">
            <dt className="igr:text-xs igr:text-muted-foreground">{label}</dt>
            <dd className="igr:font-medium igr:tabular-nums">{value}</dd>
        </div>
    );
}
