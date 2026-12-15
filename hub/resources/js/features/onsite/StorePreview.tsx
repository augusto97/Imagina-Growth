import { Flame, ShoppingCart, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { previewAddress, previewHeight } from './livePreview';
import { countdownText, fillStoreText, popularityMin, samplePrices, storeBarButton, storeBarMode, suggestLimit } from './store';
import type { OnsiteOptions, WidgetContent, WidgetDesign, WidgetKind, WidgetTheme } from './types';

/*
 * Vista previa de los widgets de conversión en la tienda (0.55.0). Su paquete (`igr-w-store.js`) depende del carrito, del
 * botón de compra de la ficha, de las recomendaciones y de las cifras del producto, que no existen en la página de
 * ejemplo del hub (`onsite/widgets/{id}/preview` y `templates/{key}/preview` responden `not_available` para estos tipos),
 * así que el editor y la galería los pintan aquí: una ficha de producto de ejemplo con el widget encima, con los colores
 * y los textos del borrador y cifras de ejemplo en la moneda del espacio de trabajo.
 */

/** La cuenta regresiva de ejemplo sin fecha de fin (o ya pasada): 2 d 03:15:20. */
const SAMPLE_COUNTDOWN = (2 * 86_400 + 3 * 3600 + 15 * 60 + 20) * 1000;
/** Lo que lleva el carrito de ejemplo frente al mínimo de envío gratis. */
const SAMPLE_CART_SHARE = 0.6;
/** Precios de los sugeridos de ejemplo frente al del producto. */
const SUGGEST_SHARE = [0.65, 0.35, 0.5, 0.8];

interface SceneProps {
    kind: WidgetKind;
    design: WidgetDesign;
    content: WidgetContent;
    endsAt: string | null;
    mobile: boolean;
    /** La miniatura de la galería: todo más chico y sin poder tocar. */
    compact?: boolean;
}

/** Lo que dice el widget con las cifras de ejemplo (también lo usan las notas de abajo de la vista previa). */
function useSample(content: WidgetContent, endsAt: string | null) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [now] = useState(() => Date.now());
    const prices = samplePrices(workspace.currency);
    const money = (n: number) => formatMoney(n, workspace.currency, workspace.locale);
    const amount = Number(content.amount) > 0 ? Number(content.amount) : prices.freeShipping;
    const cart = Math.round(amount * SAMPLE_CART_SHARE);
    const ends = endsAt ? new Date(endsAt).getTime() : NaN;
    const left = Number.isFinite(ends) && ends > now ? ends - now : SAMPLE_COUNTDOWN;
    return {
        vars: {
            faltan: money(amount - cart),
            minimo: money(amount),
            tiempo: storeBarMode(content) === 'countdown' ? countdownText(left) : t('onsite.store.preview.timeLeft'),
            dia: t('onsite.store.preview.tomorrow'),
            n: formatNumber(Math.max(popularityMin(content.min), 24), workspace.locale),
        },
        price: money(prices.product),
        related: (t('onsite.store.preview.related', { returnObjects: true }) as string[]).map((name, i) => ({ name, price: money(Math.round(prices.product * (SUGGEST_SHARE[i] ?? 0.5))) })),
    };
}

/** La ficha de producto de ejemplo con el widget encima (el editor la pone en el marco del dispositivo; la galería, en la tarjeta). */
export function StoreScene({ kind, design, content, endsAt, mobile, compact = false }: SceneProps) {
    const { t } = useTranslation();
    const sample = useSample(content, endsAt);
    const theme: WidgetTheme = design.theme;
    const fill = (text: string | undefined) => fillStoreText(text ?? '', sample.vars);
    const small = compact ? 'igr:text-[9px] igr:leading-tight' : 'igr:text-[13px]';
    const colors = { background: theme.background, color: theme.text };
    const accent = { background: theme.accent, color: theme.accent_text };
    const product = t('onsite.store.preview.product');
    // El botón fijo aparece cuando el de la ficha quedó arriba: la página se ve más abajo (la descripción).
    const scrolled = kind === 'sticky_buy';

    return (
        <div className="igr:relative igr:h-full igr:overflow-hidden igr:bg-white igr:text-slate-900">
            <FakeProduct mobile={mobile} compact={compact} scrolled={scrolled} name={product} price={sample.price}>
                {kind === 'popularity' ? (
                    <p data-store-popularity className={cn('igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:px-2 igr:py-0.5 igr:font-medium', small)} style={colors}>
                        <Flame className={compact ? 'igr:size-2.5' : 'igr:size-3.5'} style={{ color: theme.accent }} aria-hidden />
                        {fill(content.text)}
                    </p>
                ) : null}
            </FakeProduct>

            {kind === 'store_bar' ? <StoreBarMock content={content} theme={theme} text={fill(content.text)} bottom={design.position === 'bottom'} compact={compact} /> : null}

            {kind === 'sticky_buy' ? (
                <div data-store-sticky className={cn('igr:absolute igr:inset-x-0 igr:bottom-0 igr:flex igr:items-center igr:gap-2 igr:border-t igr:border-black/10 igr:shadow-[0_-4px_16px_rgba(0,0,0,0.08)]', compact ? 'igr:p-1.5' : 'igr:p-2.5')} style={colors}>
                    <span className={cn('igr:shrink-0 igr:rounded igr:bg-slate-200', compact ? 'igr:size-5' : 'igr:size-10')} aria-hidden />
                    <span className={cn('igr:min-w-0 igr:flex-1', small)}>
                        <span className="igr:block igr:truncate igr:font-medium">{product}</span>
                        {content.show_price !== false ? <span className="igr:block igr:opacity-80">{sample.price}</span> : null}
                    </span>
                    <span className={cn('igr:shrink-0 igr:rounded-md igr:font-semibold', compact ? 'igr:px-1.5 igr:py-0.5 igr:text-[9px]' : 'igr:px-3 igr:py-2 igr:text-[13px]')} style={accent}>
                        {content.cta}
                    </span>
                </div>
            ) : null}

            {kind === 'cart_suggest' ? (
                <div
                    data-store-suggest
                    className={cn(
                        'igr:absolute igr:shadow-lg igr:ring-1 igr:ring-black/10',
                        compact ? 'igr:right-2 igr:bottom-2 igr:w-[46%] igr:rounded-md igr:p-1.5' : mobile ? 'igr:inset-x-0 igr:bottom-0 igr:rounded-t-2xl igr:p-3' : 'igr:right-3 igr:bottom-3 igr:w-72 igr:rounded-xl igr:p-3',
                    )}
                    style={colors}
                >
                    <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                        <p className={cn('igr:font-semibold', compact ? 'igr:text-[9px]' : 'igr:text-[14px]')}>{content.title}</p>
                        <X className={compact ? 'igr:size-2.5' : 'igr:size-4'} aria-hidden />
                    </div>
                    <ul className={cn(compact ? 'igr:mt-1 igr:space-y-1' : 'igr:mt-2 igr:space-y-2')}>
                        {sample.related.slice(0, compact ? 2 : suggestLimit(content.limit)).map((p) => (
                            <li key={p.name} className="igr:flex igr:items-center igr:gap-2">
                                <span className={cn('igr:shrink-0 igr:rounded igr:bg-slate-200', compact ? 'igr:size-4' : 'igr:size-10')} aria-hidden />
                                <span className={cn('igr:min-w-0 igr:flex-1', small)}>
                                    <span className="igr:block igr:truncate">{p.name}</span>
                                    {compact ? null : <span className="igr:block igr:font-medium">{p.price}</span>}
                                </span>
                                <span className={cn('igr:shrink-0 igr:rounded-md igr:font-semibold', compact ? 'igr:px-1 igr:text-[8px]' : 'igr:px-2.5 igr:py-1.5 igr:text-[12px]')} style={accent}>
                                    {content.cta}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </div>
    );
}

/** La barra de la tienda: fija arriba o abajo, con el progreso del envío gratis, el botón opcional y la ×. */
function StoreBarMock({ content, theme, text, bottom, compact }: { content: WidgetContent; theme: WidgetTheme; text: string; bottom: boolean; compact: boolean }) {
    const button = storeBarButton(content);
    const progress = storeBarMode(content) === 'free_shipping';
    return (
        <div
            data-store-bar
            className={cn('igr:absolute igr:inset-x-0 igr:z-10 igr:flex igr:items-center igr:gap-2 igr:shadow-sm', bottom ? 'igr:bottom-0' : 'igr:top-0', compact ? 'igr:px-2 igr:py-1' : 'igr:px-3 igr:py-2')}
            style={{ background: theme.background, color: theme.text }}
        >
            <div className="igr:min-w-0 igr:flex-1 igr:text-center">
                <p className={cn('igr:font-medium', compact ? 'igr:text-[9px] igr:leading-tight' : 'igr:text-[13px]')}>{text}</p>
                {progress ? (
                    <div className={cn('igr:relative igr:mx-auto igr:overflow-hidden igr:rounded-full', compact ? 'igr:mt-0.5 igr:h-1 igr:w-3/4' : 'igr:mt-1.5 igr:h-1.5 igr:w-full igr:max-w-xs')} aria-hidden>
                        <span className="igr:absolute igr:inset-0" style={{ background: theme.text, opacity: 0.2 }} />
                        <span data-store-progress className="igr:absolute igr:inset-y-0 igr:left-0 igr:rounded-full" style={{ width: `${SAMPLE_CART_SHARE * 100}%`, background: theme.accent }} />
                    </div>
                ) : null}
            </div>
            {button ? (
                <span className={cn('igr:shrink-0 igr:rounded-md igr:font-semibold', compact ? 'igr:px-1.5 igr:text-[8px]' : 'igr:px-2.5 igr:py-1 igr:text-[12px]')} style={{ background: theme.accent, color: theme.accent_text }}>
                    {button}
                </span>
            ) : null}
            <X className={cn('igr:shrink-0 igr:opacity-70', compact ? 'igr:size-2.5' : 'igr:size-3.5')} aria-hidden />
        </div>
    );
}

/** La ficha de ejemplo: foto, nombre, precio (y debajo lo que se inserte ahí), botón de compra y descripción. */
function FakeProduct({ mobile, compact, scrolled, name, price, children }: { mobile: boolean; compact: boolean; scrolled: boolean; name: string; price: string; children?: ReactNode }) {
    const { t } = useTranslation();
    const line = (w: string) => <span className={cn('igr:block igr:rounded igr:bg-slate-200', compact ? 'igr:h-1' : 'igr:h-2', w)} />;
    if (scrolled) {
        // Más abajo en la ficha: la descripción y las reseñas; el botón de compra quedó arriba, fuera de la pantalla.
        return (
            <div className={cn('igr:space-y-3', compact ? 'igr:p-2' : 'igr:p-4')} aria-hidden>
                {['igr:w-1/3', 'igr:w-full', 'igr:w-11/12', 'igr:w-4/5', 'igr:w-full', 'igr:w-2/3'].map((w, i) => (
                    <span key={i}>{line(w)}</span>
                ))}
                <span className={cn('igr:block igr:rounded-lg igr:bg-slate-100', compact ? 'igr:h-8' : 'igr:h-28')} />
                {['igr:w-1/4', 'igr:w-full', 'igr:w-5/6'].map((w, i) => (
                    <span key={i}>{line(w)}</span>
                ))}
            </div>
        );
    }
    return (
        <div className={cn(compact ? 'igr:px-2 igr:pt-6' : 'igr:px-4 igr:pt-14 igr:pb-24')}>
            <div className={cn('igr:grid', mobile ? 'igr:gap-3' : compact ? 'igr:grid-cols-2 igr:gap-2' : 'igr:grid-cols-2 igr:gap-5')}>
                <span className={cn('igr:block igr:rounded-lg igr:bg-slate-100', compact ? 'igr:h-16' : mobile ? 'igr:aspect-[4/3]' : 'igr:aspect-square')} aria-hidden />
                <div className={cn(compact ? 'igr:space-y-1' : 'igr:space-y-2')}>
                    <p className={cn('igr:font-semibold', compact ? 'igr:text-[10px]' : 'igr:text-[16px]')}>{name}</p>
                    <p className={cn('igr:font-semibold igr:text-slate-700', compact ? 'igr:text-[9px]' : 'igr:text-[15px]')}>{price}</p>
                    {children}
                    <div className="igr:space-y-1" aria-hidden>
                        {line('igr:w-full')}
                        {line('igr:w-4/5')}
                    </div>
                    <span
                        className={cn('igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-md igr:bg-slate-900 igr:font-semibold igr:text-white', compact ? 'igr:px-1.5 igr:py-0.5 igr:text-[8px]' : 'igr:px-3 igr:py-2 igr:text-[13px]')}
                        aria-hidden
                    >
                        <ShoppingCart className={compact ? 'igr:size-2.5' : 'igr:size-3.5'} />
                        {t('onsite.store.preview.addToCart')}
                    </span>
                </div>
            </div>
        </div>
    );
}

/**
 * La vista previa del editor: la ficha de ejemplo en el marco del celular o la laptop y, debajo, lo que no se ve en la
 * imagen (el otro texto de la barra, cuándo aparece el botón fijo o los sugeridos).
 */
export function StorePreview({
    kind,
    design,
    content,
    device,
    options,
    siteId,
    endsAt,
}: {
    kind: WidgetKind;
    design: WidgetDesign;
    content: WidgetContent;
    device: PreviewDevice;
    options: OnsiteOptions | undefined;
    siteId: string | null;
    endsAt: string | null;
}) {
    const { t } = useTranslation();
    const sample = useSample(content, endsAt);
    const height = previewHeight(device);
    const mode = storeBarMode(content);
    const ends = endsAt ? new Date(endsAt).getTime() : NaN;
    const notes: string[] = [];
    if (kind === 'store_bar' && mode === 'free_shipping' && (content.done_text ?? '') !== '') {
        notes.push(t('onsite.store.preview.doneFreeShipping', { text: fillStoreText(content.done_text ?? '', sample.vars) }));
    }
    if (kind === 'store_bar' && mode === 'ships_today' && (content.done_text ?? '') !== '') {
        notes.push(t('onsite.store.preview.doneShipsToday', { cutoff: content.cutoff ?? '14:00', text: fillStoreText(content.done_text ?? '', sample.vars) }));
    }
    if (kind === 'store_bar' && mode === 'countdown' && !Number.isFinite(ends)) notes.push(t('onsite.store.preview.countdownSample'));
    if (kind === 'sticky_buy') notes.push(t('onsite.store.preview.stickyNote'));
    if (kind === 'cart_suggest') notes.push(t('onsite.store.preview.suggestNote'));
    if (kind === 'popularity') notes.push(t('onsite.store.preview.popularityNote'));
    return (
        <div className="igr:space-y-2" data-store-preview={kind}>
            <DeviceFrame device={device} label={t('onsite.preview.aria', { kind: t(`onsite.kinds.${kind}.name`) })} url={previewAddress(options, siteId)} height={height}>
                <StoreScene kind={kind} design={design} content={content} endsAt={endsAt} mobile={device === 'mobile'} />
            </DeviceFrame>
            {notes.map((n) => (
                <p key={n} className="igr:text-xs igr:text-foreground">
                    {n}
                </p>
            ))}
            <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.store.preview.note')}</p>
        </div>
    );
}
