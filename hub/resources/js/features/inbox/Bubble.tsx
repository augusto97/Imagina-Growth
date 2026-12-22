import { CreditCard, ExternalLink, Package, Reply, ShoppingBag, ShoppingCart, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { chatPieces } from '@/features/agent/chatText';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { attachmentUrl } from './api';
import { quoteAuthor, quoteKind, quotePreview, safeHref, toComposerQuote, visibleCards } from './bubble';
import { type ComposerQuote, sendQuoteToComposer, useComposerQuoteListener } from './chatBus';
import type { CatalogOrder, ChatCard, ChatMessage, ChatQuoted } from './types';

/*
 * El chat como lo ve el cliente (0.27.0, revisión de módulos C2): el texto con el formato de WhatsApp, los enlaces que
 * se tocan, las tarjetas de producto, carrito o pago y la cita arriba de la burbuja, y «Responder a este mensaje».
 */

/** El texto con el formato de WhatsApp (*negrita*, _cursiva_, ~tachado~, ```mono```) y enlaces http(s), sin HTML. */
export function BubbleText({ text }: { text: string }) {
    return (
        <p className="igr:whitespace-pre-wrap igr:break-words">
            {chatPieces(text).map((p, i) => {
                switch (p.kind) {
                    case 'bold':
                        return <strong key={i}>{p.text}</strong>;
                    case 'italic':
                        return <em key={i}>{p.text}</em>;
                    case 'strike':
                        return <s key={i}>{p.text}</s>;
                    case 'mono':
                        return (
                            <code key={i} className="igr:rounded igr:bg-black/5 igr:px-1 igr:font-mono igr:text-[0.92em] igr:dark:bg-white/10">
                                {p.text}
                            </code>
                        );
                    case 'link': {
                        const href = safeHref(p.text);
                        return href ? (
                            <a key={i} href={href} target="_blank" rel="noopener noreferrer nofollow" className="igr:break-all igr:underline igr:underline-offset-2">
                                {p.text}
                            </a>
                        ) : (
                            <span key={i}>{p.text}</span>
                        );
                    }
                    default:
                        return <span key={i}>{p.text}</span>;
                }
            })}
        </p>
    );
}

/**
 * El mensaje citado arriba de la burbuja: de quién es y qué decía, con la miniatura si es una foto (0.79.0). Tocarlo lleva a
 * ese mensaje (`onOpen` carga los anteriores si hace falta). Si no está en la bandeja (un estado de WhatsApp, algo de antes de
 * conectar el número) lo dice.
 */
export function QuotedBlock({ quoted, onOpen }: { quoted: ChatQuoted; onOpen: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const who = quoteAuthor(quoted);
    const id = quoted.id;
    const kind = quoteKind(quoted);
    // Sin `id` puede venir igual lo que decía: el proveedor lo tiene aunque no haya pasado por la bandeja.
    const known = quotePreview(quoted) ?? (kind !== null ? t(`inbox.attachment.${kind}`) : null);
    const gone = id === null && known === null;
    const preview = gone
        ? t(who === 'customer' ? 'inbox.bubble.quotedGoneCustomer' : 'inbox.bubble.quotedGone')
        : quoted.type === 'revoked'
          ? t('inbox.chat.revoked')
          : (known ?? t('inbox.bubble.quotedEmpty'));
    const body = (
        <>
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:text-[11px] igr:font-semibold">
                    {t(who === 'unknown' ? 'inbox.bubble.quotedUnknown' : who === 'customer' ? 'inbox.bubble.quotedCustomer' : 'inbox.bubble.quotedYou')}
                </span>
                <span className={cn('igr:text-[12px] igr:break-words igr:opacity-80', gone ? 'igr:block igr:italic' : 'igr:line-clamp-2')}>{preview}</span>
            </span>
            {quoted.image ? (
                <img src={attachmentUrl(workspace.id, quoted.image)} alt="" loading="lazy" className="igr:size-10 igr:shrink-0 igr:rounded-md igr:object-cover" />
            ) : null}
        </>
    );
    const className =
        'igr:mb-1 igr:flex igr:w-full igr:items-start igr:gap-2 igr:rounded-lg igr:border-l-[3px] igr:border-black/20 igr:bg-black/5 igr:px-2 igr:py-1 igr:text-left igr:dark:border-white/30 igr:dark:bg-white/10';
    if (id === null) return <div className={className}>{body}</div>;
    return (
        <button
            type="button"
            className={cn(className, 'igr:outline-none igr:hover:bg-black/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:hover:bg-white/15')}
            aria-label={`${t('inbox.bubble.goToQuoted')}: ${preview}`}
            onClick={() => onOpen(id)}
        >
            {body}
        </button>
    );
}

/** Las tarjetas que vio el cliente: el producto con su foto, precio y si está agotado, o el enlace de compra o pago. */
export function BubbleCards({ cards }: { cards: ChatCard[] | undefined }) {
    const list = visibleCards(cards);
    if (list.length === 0) return null;
    return (
        <div className="igr:mb-1 igr:flex igr:flex-col igr:gap-1.5">
            {list.map((card, i) => (card.kind === 'product' ? <ProductCard key={i} card={card} /> : <LinkCard key={i} card={card} />))}
        </div>
    );
}

function ProductCard({ card }: { card: Extract<ChatCard, { kind: 'product' }> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [broken, setBroken] = useState(false);
    const currency = card.currency ?? workspace.currency;
    return (
        <a
            href={safeHref(card.url) ?? undefined}
            target="_blank"
            rel="noopener noreferrer nofollow"
            className="igr:flex igr:min-w-56 igr:items-center igr:gap-2.5 igr:rounded-xl igr:bg-black/5 igr:p-2 igr:outline-none igr:transition-colors igr:hover:bg-black/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:bg-white/5 igr:dark:hover:bg-white/10"
        >
            {card.image && !broken ? (
                <img
                    src={card.image}
                    alt=""
                    loading="lazy"
                    referrerPolicy="no-referrer"
                    onError={() => setBroken(true)}
                    className="igr:size-14 igr:shrink-0 igr:rounded-lg igr:bg-card igr:object-cover"
                />
            ) : (
                <span className="igr:flex igr:size-14 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-black/10 igr:dark:bg-white/10" aria-hidden>
                    <Package className="igr:size-5" />
                </span>
            )}
            <span className="igr:min-w-0">
                <span className="igr:line-clamp-2 igr:font-medium igr:break-words">{card.title}</span>
                <span className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-1.5 igr:text-[12px] igr:tabular-nums">
                    <span className="igr:font-semibold">{formatMoney(card.price, currency, workspace.locale)}</span>
                    {card.regular_price ? <s className="igr:opacity-60">{formatMoney(card.regular_price, currency, workspace.locale)}</s> : null}
                    {card.out_of_stock ? <span className="igr:font-medium igr:text-destructive">{t('inbox.bubble.outOfStock')}</span> : null}
                </span>
            </span>
        </a>
    );
}

/** El pedido que el cliente armó en el catálogo de WhatsApp (0.80.0): qué pidió, cuánto y el total. */
export function OrderCard({ order }: { order: CatalogOrder }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const count = order.items.reduce((sum, i) => sum + i.qty, 0);
    return (
        <div className="igr:mb-1 igr:min-w-60 igr:rounded-xl igr:bg-black/5 igr:p-2.5 igr:dark:bg-white/5" role="group" aria-label={t('inbox.order.title')}>
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-[12px] igr:font-semibold">
                <ShoppingBag className="igr:size-3.5" aria-hidden />
                {t('inbox.order.title')}
                {order.more ? null : <span className="igr:font-normal igr:opacity-75">· {t('inbox.order.units', { count })}</span>}
            </p>
            <ul className="igr:mt-1.5 igr:space-y-1.5">
                {order.items.map((item, i) => (
                    <OrderItem key={`${item.id}-${i}`} item={item} locale={workspace.locale} />
                ))}
            </ul>
            {order.more ? <p className="igr:mt-1.5 igr:text-[12px] igr:opacity-75">{t('inbox.order.more', { count: order.more })}</p> : null}
            {order.total && order.currency ? (
                <p className="igr:mt-2 igr:flex igr:justify-between igr:gap-3 igr:border-t igr:border-black/10 igr:pt-1.5 igr:font-semibold igr:tabular-nums igr:dark:border-white/15">
                    <span>{t('inbox.order.total')}</span>
                    <span>{formatMoney(order.total, order.currency, workspace.locale)}</span>
                </p>
            ) : null}
        </div>
    );
}

function OrderItem({ item, locale }: { item: CatalogOrder['items'][number]; locale: string }) {
    const { t } = useTranslation();
    const [broken, setBroken] = useState(false);
    return (
        <li className="igr:flex igr:items-center igr:gap-2">
            {item.image && !broken ? (
                <img src={item.image} alt="" loading="lazy" referrerPolicy="no-referrer" onError={() => setBroken(true)} className="igr:size-9 igr:shrink-0 igr:rounded-md igr:bg-card igr:object-cover" />
            ) : null}
            <span className="igr:min-w-0 igr:flex-1 igr:text-[13px]">
                <span className="igr:line-clamp-2 igr:break-words">
                    <span className="igr:font-medium igr:tabular-nums">{item.qty} ×</span> {item.name ?? t('inbox.order.code', { code: item.id })}
                </span>
                {item.price && item.currency ? (
                    <span className="igr:block igr:text-[12px] igr:tabular-nums igr:opacity-75">
                        {formatMoney(item.price, item.currency, locale)}
                        {item.qty > 1 ? ` ${t('inbox.order.each')}` : ''}
                    </span>
                ) : null}
            </span>
        </li>
    );
}

function LinkCard({ card }: { card: Extract<ChatCard, { kind: 'cart' | 'payment' }> }) {
    const { t } = useTranslation();
    const Icon = card.kind === 'cart' ? ShoppingCart : CreditCard;
    return (
        <a
            href={safeHref(card.url) ?? undefined}
            target="_blank"
            rel="noopener noreferrer nofollow"
            className="igr:flex igr:min-w-48 igr:items-center igr:gap-2 igr:rounded-xl igr:bg-black/5 igr:px-2.5 igr:py-2 igr:outline-none igr:transition-colors igr:hover:bg-black/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:bg-white/5 igr:dark:hover:bg-white/10"
        >
            <Icon className="igr:size-4 igr:shrink-0" aria-hidden />
            <span className="igr:flex-1 igr:font-medium">{t(card.kind === 'cart' ? 'inbox.bubble.cartCard' : 'inbox.bubble.paymentCard')}</span>
            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-[12px] igr:underline igr:underline-offset-2">
                {t('inbox.bubble.openLink')}
                <ExternalLink className="igr:size-3" aria-hidden />
            </span>
        </a>
    );
}

/** «Responder a este mensaje» junto a la burbuja: cita el mensaje en el editor (si el editor está a la vista). */
export function ReplyButton({ m, conversationId }: { m: ChatMessage; conversationId: string }) {
    const { t } = useTranslation();
    const quote = toComposerQuote(m);
    if (quote === null) return null;
    return (
        <button
            type="button"
            onClick={() => sendQuoteToComposer(conversationId, quote)}
            className="igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:border igr:bg-card igr:text-muted-foreground igr:opacity-0 igr:shadow-xs igr:outline-none igr:transition-opacity igr:group-hover:opacity-100 igr:hover:text-foreground igr:focus-visible:opacity-100 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:opacity-70"
            aria-label={t('inbox.bubble.reply')}
            title={t('inbox.bubble.reply')}
        >
            <Reply className="igr:size-3.5" aria-hidden />
        </button>
    );
}

/** La cita del editor: la recibe de la burbuja, se quita con la X y sale como `reply_to` con el siguiente envío. */
export function useComposerQuote(conversationId: string, onQuote?: () => void) {
    const [quote, setQuote] = useState<ComposerQuote | null>(null);
    useComposerQuoteListener(conversationId, (q) => {
        setQuote(q);
        onQuote?.();
    });
    return {
        quote,
        set: setQuote,
        clear: () => setQuote(null),
        /** Lo que se suma al envío. */
        body: (): { reply_to?: string } => (quote ? { reply_to: quote.id } : {}),
    };
}

/** Arriba del texto del editor: a qué se responde, con la X para quitarlo y el aviso si el canal no muestra la cita. */
export function QuoteBar({ quote, replies, onCancel }: { quote: ComposerQuote; replies: boolean; onCancel: () => void }) {
    const { t } = useTranslation();
    const preview = quotePreview(quote, 120);
    return (
        <div className="igr:mx-2 igr:mt-2 igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:border-l-[3px] igr:border-primary igr:bg-muted/60 igr:px-2.5 igr:py-1.5">
            <Reply className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:text-xs">
                <p className="igr:font-medium">
                    {t('inbox.bubble.replyingTo')} · {t(quote.direction === 'in' ? 'inbox.bubble.quotedCustomer' : 'inbox.bubble.quotedYou')}
                </p>
                <p className="igr:truncate igr:text-muted-foreground">{preview ?? t('inbox.bubble.quotedEmpty')}</p>
                {!replies ? <p className="igr:mt-0.5 igr:text-muted-foreground">{t('inbox.bubble.noQuoteHere')}</p> : null}
            </div>
            <button
                type="button"
                onClick={onCancel}
                className="igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:text-muted-foreground igr:outline-none igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                aria-label={t('inbox.bubble.cancelReply')}
                title={t('inbox.bubble.cancelReply')}
            >
                <X className="igr:size-3.5" aria-hidden />
            </button>
        </div>
    );
}
