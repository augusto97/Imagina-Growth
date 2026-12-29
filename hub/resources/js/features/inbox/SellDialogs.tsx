import { ChevronDown, Clock, Image as ImageIcon, Minus, Package, Plus, Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { useDebounced } from '@/hooks/useDebounced';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatRelative } from '@/lib/format';
import { useDirectPayment, useInboxProducts, useInboxTemplates, useProductOptions } from './api';
import type { LaterWhen, NotYet } from './later';
import { LoadFailed } from './LoadFailed';
import { ShippingStep } from './ShippingStep';
import { cartPayload, changeLine, directItems, lineKey, productQty, type SellCart } from './sellCart';
import { MAX_PHOTOS, productsBody, togglePick } from './sellPhotos';
import { TemplateAsTextNote } from '@/features/channels/CapabilityNotes';
import { blockedByError } from '@/lib/staleQuery';
import { plusTax } from '@/lib/plusTax';
import type { ConversationAccount, InboxProduct, InboxProductOption, SendBody } from './types';

interface DialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSend: (body: Omit<SendBody, 'client_id'>) => void;
    busy: boolean;
}

/**
 * Plantilla aprobada de WhatsApp (sirve fuera de la ventana de 24 h), con las variables que llena el agente. Con `notYet` (0.84.0)
 * la que se intentó enviar tiene que esperar: se queda abierta con el motivo y «Programar para esa hora».
 */
export function TemplateDialog({
    open,
    onOpenChange,
    onSend,
    busy,
    initialId,
    account,
    conversationId,
    notYet,
    onSchedule,
}: DialogProps & {
    initialId?: string | null;
    account?: ConversationAccount | null;
    conversationId?: string;
    notYet?: NotYet | null;
    onSchedule?: (body: Omit<SendBody, 'client_id'>, when: LaterWhen) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const templates = useInboxTemplates(workspace.id, open, conversationId);
    const [picked, setId] = useState('');
    // Elegida desde los atajos del editor (ventana cerrada): se abre con esa plantilla.
    const id = picked !== '' ? picked : (initialId ?? '');
    const [allVars, setAllVars] = useState<Record<string, Record<string, string>>>({});
    const list = templates.data?.data ?? [];
    const selected = list.find((x) => x.id === id) ?? list[0];
    const vars = selected ? (allVars[selected.id] ?? {}) : {};
    const setVar = (name: string, value: string) =>
        selected &&
        setAllVars((a) => ({
            ...a,
            [selected.id]: { ...(a[selected.id] ?? {}), [name]: value },
        }));
    const waits = notYet && selected && notYet.template === selected.id ? notYet : null;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('inbox.template.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.template.description')}</DialogDescription>
                </DialogHeader>
                {/* Un número sin plantillas de Meta (no oficial): la plantilla sale como texto, sin botones. */}
                {account ? <TemplateAsTextNote caps={account} name={account.name} className="igr:mb-4" /> : null}
                {blockedByError(templates) ? (
                    <LoadFailed text={t('inbox.template.failed')} onRetry={() => void templates.refetch()} />
                ) : list.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{templates.isPending ? t('inbox.template.loading') : t('inbox.template.empty')}</p>
                ) : (
                    <div className="igr:space-y-3">
                        <div className="igr:space-y-1">
                            <Label htmlFor="inbox-template">{t('inbox.template.pick')}</Label>
                            <Select id="inbox-template" value={selected?.id ?? ''} onChange={(e) => setId(e.target.value)}>
                                {list.map((tpl) => (
                                    <option key={tpl.id} value={tpl.id}>
                                        {tpl.name} · {t(`inbox.template.category.${tpl.category}`, { defaultValue: tpl.category })}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {(selected?.variables ?? []).map((v) => (
                            <div key={v} className="igr:space-y-1">
                                <Label htmlFor={`inbox-var-${v}`}>{t('inbox.template.variable', { name: v })}</Label>
                                <Input id={`inbox-var-${v}`} value={vars[v] ?? ''} onChange={(e) => setVar(v, e.target.value)} />
                            </div>
                        ))}
                    </div>
                )}
                {waits ? (
                    <Callout tone="warning" icon={Clock} className="igr:mt-3">
                        {waits.message}
                    </Callout>
                ) : null}
                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>
                        {t('inbox.cancel')}
                    </Button>
                    {/* Si tiene que esperar, enviarla ahora daría lo mismo: el botón la deja programada. */}
                    <Button
                        disabled={!selected}
                        loading={busy}
                        onClick={() => {
                            if (!selected) return;
                            const body = { type: 'template' as const, template_id: selected.id, variables: vars };
                            if (waits && onSchedule) onSchedule(body, { at: waits.at });
                            else onSend(body);
                        }}
                    >
                        {t(waits && onSchedule ? 'inbox.template.scheduleAt' : 'inbox.composer.send')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Buscar productos y enviar la ficha (precio y stock en vivo), un carrito listo o, si nada se envía (0.75.0), un enlace de
 * pago directo. Si algo se envía y la tienda sabe calcularlo (0.80.0), el enlace de pago pide antes la dirección y la
 * tarifa (`ShippingStep`). Con `photos` (el canal
 * manda imágenes, 0.27.0) cada producto sale como foto con su nombre, precio y enlace, y se pueden elegir hasta 3 para
 * mandarlos juntos. Los que salen del archivo de una tienda (0.95.0) solo se mandan: ahí no hay carrito, y se dice de cuándo
 * son sus precios.
 */
export function ProductDialog({
    open,
    onOpenChange,
    onSend,
    busy,
    conversationId,
    photos = false,
    max = MAX_PHOTOS,
}: DialogProps & { conversationId: string; photos?: boolean; max?: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [search, setSearch] = useState('');
    const q = useDebounced(search, 300);
    const now = useNow();
    const products = useInboxProducts(workspace.id, q, open);
    const hasCart = products.data?.cart !== false;
    const catalog = products.data?.catalog ?? null;
    const [cart, setCart] = useState<SellCart>({});
    // El producto con opciones que está abierto para elegir la suya (0.24.2).
    const [choosing, setChoosing] = useState<string | null>(null);
    const lines = Object.values(cart);
    const add = (p: InboxProduct, option: InboxProductOption | null, delta: number) => setCart((c) => changeLine(c, p, option, delta));
    const payload = cartPayload(cart);
    // Mientras la tienda no diga que nada se envía, solo el carrito listo.
    const payment = useDirectPayment(workspace.id, conversationId, open ? directItems(cart) : '').data;
    const direct = payment?.direct === true && lines.length > 0;
    const shippable = payment?.shipping === true && lines.length > 0;
    const [shipping, setShipping] = useState(false);
    // Los productos elegidos para mandar juntos (0.27.0), en el orden en que se eligieron; siguen elegidos al buscar otro.
    const [picked, setPicked] = useState<string[]>([]);
    const sendProducts = (ids: string[]) => {
        const body = productsBody(ids, photos, max);
        if (body) onSend(body);
    };

    if (open && shipping && shippable) {
        return (
            <Dialog open onOpenChange={onOpenChange}>
                <DialogContent className="igr:flex igr:max-w-lg igr:flex-col igr:gap-3 igr:max-sm:p-4">
                    <ShippingStep conversationId={conversationId} items={payload} busy={busy} onBack={() => setShipping(false)} onSend={onSend} />
                </DialogContent>
            </Dialog>
        );
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            {/* En columna: la lista es lo único que se desplaza y el total y los botones quedan a la vista (0.25.1). */}
            <DialogContent className="igr:flex igr:max-w-lg igr:flex-col igr:gap-3 igr:max-sm:p-4">
                <DialogHeader className="igr:mb-0">
                    <DialogTitle>{t('inbox.product.title')}</DialogTitle>
                    <DialogDescription>{t(hasCart ? 'inbox.product.description' : catalog?.stale ? 'inbox.product.descriptionLink' : 'inbox.product.descriptionFile')}</DialogDescription>
                </DialogHeader>
                <div className="igr:relative igr:shrink-0">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input
                        className="igr:pl-8"
                        placeholder={t('inbox.product.search')}
                        aria-label={t('inbox.product.search')}
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                </div>
                {catalog !== null ? (
                    <p className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">
                        {catalog.stale ? t('inbox.product.catalogOld') : catalog.at !== null ? t('inbox.product.catalog', { when: formatRelative(catalog.at, workspace.locale, now) }) : null}
                    </p>
                ) : null}
                {/* 0.81.0: si no cargó, se dice y se puede reintentar; antes la lista se quedaba vacía. */}
                {blockedByError(products) ? <LoadFailed text={t('inbox.product.failed')} onRetry={() => void products.refetch()} className="igr:shrink-0" /> : null}
                {products.isPending || products.isPlaceholderData ? (
                    <p role="status" className="igr:shrink-0 igr:text-support igr:text-muted-foreground">
                        {t('inbox.product.searching')}
                    </p>
                ) : null}
                <ul className="igr:-mx-1 igr:min-h-24 igr:flex-1 igr:space-y-1.5 igr:overflow-y-auto igr:px-1 igr:sm:max-h-80" aria-label={t('inbox.product.results')}>
                    {(products.data?.data ?? []).map((p) => (
                        <li key={p.id} className={cn('igr:rounded-xl igr:bg-muted/50 igr:p-2', !p.in_stock && 'igr:opacity-80')}>
                            {/* En el celular el nombre ocupa su línea (hasta dos) y los botones bajan a la siguiente. */}
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1.5">
                                <input
                                    type="checkbox"
                                    className="igr:shrink-0"
                                    checked={picked.includes(p.id)}
                                    disabled={!picked.includes(p.id) && picked.length >= max}
                                    onChange={() => setPicked((x) => togglePick(x, p.id, max))}
                                    aria-label={t('inbox.sellPhotos.pick', { name: p.name })}
                                    title={!picked.includes(p.id) && picked.length >= max ? t('inbox.sellPhotos.max', { count: max }) : undefined}
                                />
                                <ProductThumb src={p.image} />
                                <div className={cn('igr:min-w-0 igr:flex-1', p.cart !== false && 'igr:basis-[calc(100%-3.25rem)] igr:sm:basis-0')}>
                                    <p className="igr:line-clamp-2 igr:text-support igr:font-medium" title={p.name}>
                                        {p.name}
                                    </p>
                                    <p className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                        {p.price !== null ? plusTax(formatMoney(p.price, p.currency ?? workspace.currency, workspace.locale), p.plus_tax, p.price) : p.cart !== false ? '—' : catalog?.stale ? null : t('inbox.product.noPrice')}
                                        {!p.in_stock ? <Badge variant="warning">{t('inbox.product.outOfStock')}</Badge> : null}
                                    </p>
                                </div>
                                <div className={cn('igr:flex igr:items-center igr:gap-1', p.cart !== false && 'igr:max-sm:w-full igr:max-sm:justify-end igr:max-sm:pl-[4.5rem]')}>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        className="igr:h-8 igr:px-2.5 igr:text-caption igr:max-sm:mr-auto igr:max-sm:-ml-2.5"
                                        loading={busy}
                                        onClick={() => sendProducts([p.id])}
                                    >
                                        {photos ? t('inbox.sellPhotos.sendOne') : t('inbox.product.sendCard')}
                                    </Button>
                                    {p.cart === false ? null : p.variable ? (
                                        <Button
                                            size="sm"
                                            variant={choosing === p.id ? 'secondary' : 'soft'}
                                            className="igr:h-8 igr:px-2.5 igr:text-caption"
                                            aria-expanded={choosing === p.id}
                                            onClick={() => setChoosing((x) => (x === p.id ? null : p.id))}
                                            disabled={!p.in_stock}
                                            title={!p.in_stock ? t('inbox.product.outOfStockHelp') : undefined}
                                        >
                                            {productQty(cart, p.id) > 0 ? t('inbox.product.optionsCount', { count: productQty(cart, p.id) }) : t('inbox.product.chooseOption')}
                                            <ChevronDown aria-hidden className={cn('igr:transition-transform', choosing === p.id && 'igr:rotate-180')} />
                                        </Button>
                                    ) : (
                                        <QtyControls
                                            name={p.name}
                                            qty={cart[lineKey(p.id)]?.qty ?? 0}
                                            onLess={() => add(p, null, -1)}
                                            onMore={() => add(p, null, 1)}
                                            canAdd={p.in_stock}
                                        />
                                    )}
                                </div>
                            </div>
                            {p.variable && choosing === p.id ? (
                                <ProductOptions conversationId={conversationId} product={p} cart={cart} onChange={(option, delta) => add(p, option, delta)} />
                            ) : null}
                        </li>
                    ))}
                    {products.data && products.data.data.length === 0 ? (
                        <li className="igr:p-3 igr:text-center igr:text-caption igr:text-muted-foreground">{t('inbox.product.none')}</li>
                    ) : null}
                </ul>
                {picked.length > 0 ? (
                    <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:px-2.5 igr:py-2" role="group" aria-label={t('inbox.sellPhotos.group')}>
                        <ImageIcon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        <div className="igr:min-w-0 igr:flex-1 igr:text-caption">
                            <p className="igr:font-medium">
                                {t('inbox.sellPhotos.picked', { count: picked.length })} · {t('inbox.sellPhotos.max', { count: max })}
                            </p>
                            <p className="igr:text-muted-foreground">{max > MAX_PHOTOS && picked.length > 1 ? t('inbox.sellPhotos.hintCarousel') : photos ? t('inbox.sellPhotos.hintPhotos') : t('inbox.sellPhotos.hintText')}</p>
                        </div>
                        <Button size="sm" variant="ghost" className="igr:h-8 igr:text-caption" onClick={() => setPicked([])}>
                            {t('inbox.sellPhotos.clear')}
                        </Button>
                        <Button size="sm" className="igr:h-8 igr:text-caption" loading={busy} onClick={() => sendProducts(picked)}>
                            {photos ? t('inbox.sellPhotos.send', { count: picked.length }) : t('inbox.sellPhotos.sendText', { count: picked.length })}
                        </Button>
                    </div>
                ) : null}
                {hasCart ? (
                    <p className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">
                        {lines.length === 0
                            ? t('inbox.product.cartEmpty')
                            : t('inbox.product.cartCount', {
                                  count: lines.reduce((n, l) => n + l.qty, 0),
                              })}
                        {lines.length > 0 ? <span className="igr:block">{t(direct ? 'inbox.product.payDirect' : shippable ? 'inbox.product.payShipping' : 'inbox.product.payInStore')}</span> : null}
                    </p>
                ) : null}
                {hasCart ? (
                    <DialogFooter className="igr:mt-0 igr:shrink-0">
                        {direct ? (
                            <Button variant="outline" loading={busy} onClick={() => onSend({ type: 'payment_link', items: payload })}>
                                {t('inbox.product.sendPayment')}
                            </Button>
                        ) : null}
                        {shippable ? (
                            <Button variant="outline" disabled={busy} onClick={() => setShipping(true)}>
                                {t('inbox.product.withShipping')}
                            </Button>
                        ) : null}
                        <Button disabled={lines.length === 0} loading={busy} onClick={() => onSend({ type: 'cart_link', items: payload })}>
                            {t('inbox.product.sendCart')}
                        </Button>
                    </DialogFooter>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

/**
 * La foto del producto, o un paquete si no hay o no carga (0.25.1): la URL viene de la tienda y puede estar vencida,
 * bloquear el enlace desde otro dominio o ser http.
 */
export function ProductThumb({ src }: { src: string | null | undefined }) {
    const [failed, setFailed] = useState<string | null>(null);
    if (!src || failed === src) {
        return (
            <span className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-card igr:text-muted-foreground" aria-hidden>
                <Package className="igr:size-4.5" />
            </span>
        );
    }
    return <img src={src} alt="" className="igr:size-10 igr:shrink-0 igr:rounded-lg igr:bg-card igr:object-cover" loading="lazy" referrerPolicy="no-referrer" onError={() => setFailed(src)} />;
}

/** Quitar y agregar unidades de una línea del carrito. */
function QtyControls({ name, qty, onLess, onMore, canAdd }: { name: string; qty: number; onLess: () => void; onMore: () => void; canAdd: boolean }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:items-center igr:gap-0.5 igr:rounded-lg igr:bg-card igr:p-0.5 igr:shadow-xs">
            <Button size="icon" variant="ghost" className="igr:size-7" aria-label={t('inbox.product.less', { name })} onClick={onLess} disabled={qty === 0}>
                <Minus aria-hidden />
            </Button>
            <span className="igr:w-5 igr:text-center igr:text-caption igr:font-medium igr:tabular-nums">{qty}</span>
            <Button
                size="icon"
                variant="ghost"
                className="igr:size-7"
                aria-label={t('inbox.product.more', { name })}
                onClick={onMore}
                disabled={!canAdd}
                title={!canAdd ? t('inbox.product.outOfStockHelp') : undefined}
            >
                <Plus aria-hidden />
            </Button>
        </div>
    );
}

/** Las opciones de un producto variable, en vivo de la tienda, cada una con sus unidades (0.24.2). */
function ProductOptions({
    conversationId,
    product,
    cart,
    onChange,
}: {
    conversationId: string;
    product: InboxProduct;
    cart: SellCart;
    onChange: (option: InboxProductOption, delta: number) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useProductOptions(workspace.id, conversationId, product.id, true);
    const list = options.data?.data ?? [];
    return (
        <div className="igr:mt-2 igr:space-y-1 igr:border-t igr:pt-2" role="group" aria-label={t('inbox.product.optionsOf', { name: product.name })}>
            {options.isPending ? <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.product.optionsLoading')}</p> : null}
            {blockedByError(options) ? (
                <p className="igr:text-caption igr:text-destructive" role="alert">
                    {options.error instanceof Error && options.error.message !== '' ? options.error.message : t('inbox.product.optionsError')}
                </p>
            ) : null}
            {options.isSuccess && list.length === 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.product.noOptions')}</p> : null}
            {list.map((o) => (
                <div key={o.id} className="igr:flex igr:items-center igr:gap-2 igr:sm:pl-[3.25rem]">
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:truncate igr:text-caption igr:font-medium">{o.label}</p>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {o.price !== null ? plusTax(formatMoney(o.price, product.currency ?? workspace.currency, workspace.locale), product.plus_tax, o.price) : '—'}
                            {!o.in_stock ? (
                                <Badge variant="warning" className="igr:ml-1.5">
                                    {t('inbox.product.outOfStock')}
                                </Badge>
                            ) : null}
                        </p>
                    </div>
                    <QtyControls
                        name={`${product.name} (${o.label})`}
                        qty={cart[lineKey(product.id, o.id)]?.qty ?? 0}
                        onLess={() => onChange(o, -1)}
                        onMore={() => onChange(o, 1)}
                        canAdd={o.in_stock}
                    />
                </div>
            ))}
        </div>
    );
}

/** Cupón único para este contacto (máximo 50%). */
export function CouponDialog({ open, onOpenChange, onSend, busy }: DialogProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [kind, setKind] = useState<'percent' | 'fixed_cart' | 'free_shipping'>('percent');
    const [amount, setAmount] = useState('10');
    const [days, setDays] = useState('7');
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('inbox.coupon.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.coupon.description')}</DialogDescription>
                </DialogHeader>
                {/* En el celular el tipo va solo en su línea: en un tercio se leía «Por…». */}
                <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:sm:grid-cols-3">
                    <div className="igr:col-span-2 igr:space-y-1.5 igr:sm:col-span-1">
                        <Label htmlFor="inbox-coupon-kind">{t('inbox.coupon.kind')}</Label>
                        <Select
                            id="inbox-coupon-kind"
                            value={kind}
                            onChange={(e) => {
                                const next = e.target.value as typeof kind;
                                setKind(next);
                                // El «10» de un porcentaje no puede quedar como un cupón de $10 (0.75.0).
                                setAmount(next === 'percent' ? '10' : '');
                            }}
                        >
                            {(['percent', 'fixed_cart', 'free_shipping'] as const).map((k) => (
                                <option key={k} value={k}>
                                    {t(`inbox.coupon.kinds.${k}`)}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="inbox-coupon-amount">{t('inbox.coupon.amount')}</Label>
                        <MoneyInput id="inbox-coupon-amount" currency={workspace.currency} locale={workspace.locale} percent={kind !== 'fixed_cart'} disabled={kind === 'free_shipping'} value={amount} onValueChange={setAmount} />
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="inbox-coupon-days">{t('inbox.coupon.days')}</Label>
                        <Input id="inbox-coupon-days" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} />
                    </div>
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>
                        {t('inbox.cancel')}
                    </Button>
                    <Button
                        loading={busy}
                        disabled={kind !== 'free_shipping' && !(Number(amount) > 0)}
                        onClick={() =>
                            onSend({
                                type: 'coupon',
                                kind,
                                amount: Number(amount) || 0,
                                days: Number(days) || 7,
                            })
                        }
                    >
                        {t('inbox.coupon.send')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
