import { ChevronDown, Minus, Plus, Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { useInboxProducts, useInboxTemplates, useProductOptions } from './api';
import { cartPayload, changeLine, lineKey, productQty, type SellCart } from './sellCart';
import { TemplateAsTextNote } from '@/features/channels/CapabilityNotes';
import type { ConversationAccount, InboxProduct, InboxProductOption, SendBody } from './types';

interface DialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSend: (body: Omit<SendBody, 'client_id'>) => void;
    busy: boolean;
}

/** Plantilla aprobada de WhatsApp (sirve fuera de la ventana de 24 h), con las variables que llena el agente. */
export function TemplateDialog({ open, onOpenChange, onSend, busy, initialId, account }: DialogProps & { initialId?: string | null; account?: ConversationAccount | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const templates = useInboxTemplates(workspace.id, open);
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

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('inbox.template.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.template.description')}</DialogDescription>
                </DialogHeader>
                {/* Un número sin plantillas de Meta (no oficial): la plantilla sale como texto, sin botones. */}
                {account ? <TemplateAsTextNote caps={account} name={account.name} /> : null}
                {list.length === 0 ? (
                    <p className="igr:text-sm igr:text-muted-foreground">{templates.isPending ? t('inbox.template.loading') : t('inbox.template.empty')}</p>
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
                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>
                        {t('inbox.cancel')}
                    </Button>
                    <Button
                        disabled={!selected}
                        loading={busy}
                        onClick={() =>
                            selected &&
                            onSend({
                                type: 'template',
                                template_id: selected.id,
                                variables: vars,
                            })
                        }
                    >
                        {t('inbox.composer.send')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Buscar productos y enviar la ficha (precio y stock en vivo), un carrito listo o un enlace de pago. */
export function ProductDialog({ open, onOpenChange, onSend, busy, conversationId }: DialogProps & { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [search, setSearch] = useState('');
    const q = useDebounced(search, 300);
    const products = useInboxProducts(workspace.id, q, open);
    const [cart, setCart] = useState<SellCart>({});
    // El producto con opciones que está abierto para elegir la suya (0.24.2).
    const [choosing, setChoosing] = useState<string | null>(null);
    const lines = Object.values(cart);
    const add = (p: InboxProduct, option: InboxProductOption | null, delta: number) => setCart((c) => changeLine(c, p, option, delta));
    const payload = cartPayload(cart);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('inbox.product.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.product.description')}</DialogDescription>
                </DialogHeader>
                <div className="igr:relative">
                    <Search className="igr:pointer-events-none igr:absolute igr:left-2 igr:top-2 igr:size-4 igr:text-muted-foreground" aria-hidden />
                    <Input
                        className="igr:pl-8"
                        placeholder={t('inbox.product.search')}
                        aria-label={t('inbox.product.search')}
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                </div>
                <ul className="igr:max-h-72 igr:space-y-1 igr:overflow-y-auto" aria-label={t('inbox.product.results')}>
                    {(products.data?.data ?? []).map((p) => (
                        <li key={p.id} className={cn('igr:rounded-md igr:border igr:p-2', !p.in_stock && 'igr:bg-muted/40')}>
                            <div className="igr:flex igr:items-center igr:gap-2">
                                {p.image ? (
                                    <img src={p.image} alt="" className="igr:size-10 igr:rounded igr:object-cover" loading="lazy" />
                                ) : (
                                    <div className="igr:size-10 igr:rounded igr:bg-muted" aria-hidden />
                                )}
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:truncate igr:text-[13px] igr:font-medium">{p.name}</p>
                                    <p className="igr:text-xs igr:text-muted-foreground">
                                        {p.price !== null ? formatMoney(p.price, p.currency ?? workspace.currency, workspace.locale) : '—'}
                                        {!p.in_stock ? (
                                            <Badge variant="warning" className="igr:ml-1.5">
                                                {t('inbox.product.outOfStock')}
                                            </Badge>
                                        ) : null}
                                    </p>
                                </div>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    loading={busy}
                                    onClick={() =>
                                        onSend({
                                            type: 'product',
                                            product_id: p.id,
                                        })
                                    }
                                >
                                    {t('inbox.product.sendCard')}
                                </Button>
                                {p.variable ? (
                                    <Button
                                        size="sm"
                                        variant={choosing === p.id ? 'secondary' : 'ghost'}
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
                            {p.variable && choosing === p.id ? (
                                <ProductOptions conversationId={conversationId} product={p} cart={cart} onChange={(option, delta) => add(p, option, delta)} />
                            ) : null}
                        </li>
                    ))}
                    {products.data && products.data.data.length === 0 ? (
                        <li className="igr:p-3 igr:text-center igr:text-xs igr:text-muted-foreground">{t('inbox.product.none')}</li>
                    ) : null}
                </ul>
                <p className="igr:text-xs igr:text-muted-foreground">
                    {lines.length === 0
                        ? t('inbox.product.cartEmpty')
                        : t('inbox.product.cartCount', {
                              count: lines.reduce((n, l) => n + l.qty, 0),
                          })}
                </p>
                <DialogFooter>
                    <Button variant="outline" disabled={lines.length === 0} loading={busy} onClick={() => onSend({ type: 'payment_link', items: payload })}>
                        {t('inbox.product.sendPayment')}
                    </Button>
                    <Button disabled={lines.length === 0} loading={busy} onClick={() => onSend({ type: 'cart_link', items: payload })}>
                        {t('inbox.product.sendCart')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Quitar y agregar unidades de una línea del carrito. */
function QtyControls({ name, qty, onLess, onMore, canAdd }: { name: string; qty: number; onLess: () => void; onMore: () => void; canAdd: boolean }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:items-center igr:gap-1">
            <Button size="icon" variant="ghost" aria-label={t('inbox.product.less', { name })} onClick={onLess} disabled={qty === 0}>
                <Minus aria-hidden />
            </Button>
            <span className="igr:w-4 igr:text-center igr:text-xs igr:tabular-nums">{qty}</span>
            <Button
                size="icon"
                variant="ghost"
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
            {options.isPending ? <p className="igr:text-xs igr:text-muted-foreground">{t('inbox.product.optionsLoading')}</p> : null}
            {options.isError ? (
                <p className="igr:text-xs igr:text-destructive" role="alert">
                    {options.error instanceof Error && options.error.message !== '' ? options.error.message : t('inbox.product.optionsError')}
                </p>
            ) : null}
            {options.isSuccess && list.length === 0 ? <p className="igr:text-xs igr:text-muted-foreground">{t('inbox.product.noOptions')}</p> : null}
            {list.map((o) => (
                <div key={o.id} className="igr:flex igr:items-center igr:gap-2 igr:pl-12">
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:truncate igr:text-xs igr:font-medium">{o.label}</p>
                        <p className="igr:text-xs igr:text-muted-foreground">
                            {o.price !== null ? formatMoney(o.price, product.currency ?? workspace.currency, workspace.locale) : '—'}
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
                <div className="igr:grid igr:grid-cols-3 igr:gap-2">
                    <div className="igr:space-y-1">
                        <Label htmlFor="inbox-coupon-kind">{t('inbox.coupon.kind')}</Label>
                        <Select id="inbox-coupon-kind" value={kind} onChange={(e) => setKind(e.target.value as typeof kind)}>
                            {(['percent', 'fixed_cart', 'free_shipping'] as const).map((k) => (
                                <option key={k} value={k}>
                                    {t(`inbox.coupon.kinds.${k}`)}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <div className="igr:space-y-1">
                        <Label htmlFor="inbox-coupon-amount">{t('inbox.coupon.amount')}</Label>
                        <Input id="inbox-coupon-amount" inputMode="decimal" disabled={kind === 'free_shipping'} value={amount} onChange={(e) => setAmount(e.target.value)} />
                    </div>
                    <div className="igr:space-y-1">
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
                        onClick={() =>
                            onSend({
                                type: 'coupon',
                                kind,
                                amount: Number(amount.replace(',', '.')) || 0,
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
