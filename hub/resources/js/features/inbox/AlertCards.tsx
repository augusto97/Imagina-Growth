import { Hand, MessageCircleQuestion, X } from 'lucide-react';
import type { TFunction } from 'i18next';
import { useEffect, useEffectEvent, useLayoutEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { DESKTOP_QUERY, useMedia } from '@/hooks/useMedia';
import { usePageVisible } from '@/hooks/usePageVisible';
import { modalOpen } from '@/hooks/useShortcuts';
import { cn } from '@/lib/cn';
import { returnFocus } from '@/lib/focus';
import { liftToClear } from '@/lib/keepClear';
import { useToasts } from '@/stores/toast';
import { ChannelBadge } from './ChannelIcon';
import type { AlertKind } from './lib';
import type { InboxPeek } from './types';

export interface AlertCard {
    key: number;
    kind: AlertKind;
    /** Null sin tiempo real: subieron los números, no se sabe de qué chat. */
    peek: InboxPeek | null;
}

/** Quién y qué, para la tarjeta y para el aviso del sistema. Sin saber de qué chat es (sin tiempo real), lo dice sin inventar un nombre. */
export function alertText(t: TFunction, kind: AlertCard['kind'], peek: InboxPeek | null): { title: string; body: string } {
    if (peek === null) {
        if (kind === 'question') return { title: t('inbox.alerts.questionAny'), body: t('inbox.alerts.questionAnyBody') };
        return kind === 'handoff' ? { title: t('inbox.alerts.handoffAny'), body: t('inbox.alerts.handoffAnyBody') } : { title: t('inbox.alerts.newMessage'), body: t('inbox.alerts.openInbox') };
    }
    // Lo que pregunta la IA (0.87.0) o lo que pide permiso para hacer (0.90.0). Si ya lo resolvieron, `question` viene vacía.
    if (kind === 'question') return { title: t(peek.question_kind === 'approval' ? 'inbox.alerts.approvalTitle' : 'inbox.alerts.questionTitle', { name: peek.name }), body: peek.question ?? t('inbox.alerts.questionAnyBody') };
    const file = peek.type && peek.type !== 'text' ? t(`inbox.attachment.${peek.type}`, { defaultValue: '' }) : '';
    return { title: kind === 'handoff' ? t('inbox.alerts.handoffTitle', { name: peek.name }) : peek.name, body: peek.preview ?? (file || t('inbox.alerts.newMessage')) };
}

/** Cuánto se queda cada aviso; un chat que la IA le pasa a una persona o algo que pregunta, más. */
const LIFE_MS: Record<AlertKind, number> = { message: 8_000, handoff: 15_000, question: 15_000 };
/** Lo menos que se queda después de quitar el puntero o volver a la pestaña. */
const LEAST_MS = 3_000;
/** Los que se ven a la vez en el computador, sin un chat abierto. */
const STACK = 3;
/** La misma tecla que lleva a los demás avisos (`components/ui/toaster.tsx`), cuando no hay ninguno de esos. */
const REACH_KEY = 'F8';

/** El que se muestra cuando va uno solo: lo que espera a una persona (un chat o una pregunta) antes que un mensaje; si no, el último. */
function lead(cards: AlertCard[]): AlertCard[] {
    const one = cards.findLast((c) => c.kind !== 'message') ?? cards.at(-1);
    return one === undefined ? [] : [one];
}

/**
 * En el celular, cuánto bajar desde la cabecera: con un chat abierto, hasta donde empiezan los mensajes (encima están «Tomar el chat» y
 * los botones del chat), y siempre debajo de los avisos cortos («Guardado»), que salen en el mismo lugar.
 */
function dropBelow(node: Element): number {
    const messages = document.querySelector('[data-igr-messages]')?.getBoundingClientRect().top ?? 0;
    const toast = document.querySelector('[data-igr-toaster]')?.lastElementChild?.getBoundingClientRect().bottom ?? 0;
    return Math.max(0, Math.max(messages, toast) + 8 - node.getBoundingClientRect().top);
}

/**
 * Las tarjetas de «te escribieron» (0.9.0). Desde la 0.84.0 no tapan lo que la persona está haciendo: con un chat abierto —y siempre
 * en el celular— es una sola, con cuántos chats más esperan; en el celular sale arriba, sobre los mensajes de antes, y en el
 * computador, encima de «Enviar» o de lo que se toque en esa esquina. Antes tres tarjetas cubrían la caja, «Enviar» y el último mensaje hasta 15 segundos.
 *
 * El reloj para mientras el puntero o el foco están ahí, o la pestaña no está a la vista.
 */
export function AlertCards({ cards, chatOpen, onOpen, onDismiss }: { cards: AlertCard[]; chatOpen: boolean; onOpen: (card: AlertCard) => void; onDismiss: (key: number) => void }) {
    const { t } = useTranslation();
    const box = useRef<HTMLDivElement>(null);
    const before = useRef<HTMLElement | null>(null);
    const desktop = useMedia(DESKTOP_QUERY);
    const visible = usePageVisible();
    const toasts = useToasts((s) => s.toasts);
    const [over, setOver] = useState(false);
    const [inside, setInside] = useState(false);
    // Si el último desaparece con el puntero o el foco encima, no hay quien diga que salieron.
    if (cards.length === 0 && (over || inside)) {
        setOver(false);
        setInside(false);
    }
    const shown = chatOpen || !desktop ? lead(cards) : cards.slice(-STACK);
    const rest = cards.length - shown.length;

    useLayoutEffect(() => {
        const place = () => {
            const node = box.current;
            node?.style.setProperty('--igr-move', '0px');
            if (node && cards.length > 0) node.style.setProperty('--igr-move', `${desktop ? liftToClear(node) : dropBelow(node)}px`);
        };
        place();
        window.addEventListener('resize', place);
        return () => window.removeEventListener('resize', place);
    }, [cards, chatOpen, desktop, toasts]);

    const giveBack = () => {
        const active = document.activeElement;
        if (!(active instanceof HTMLElement) || !box.current?.contains(active)) return;
        active.blur();
        returnFocus({ node: before.current, menuButton: null, dialog: null });
    };
    const close = (key: number) => {
        giveBack();
        onDismiss(key);
    };
    const reach = useEffectEvent((e: KeyboardEvent) => {
        if (e.key !== REACH_KEY || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || toasts.length > 0 || cards.length === 0 || modalOpen()) return;
        e.preventDefault();
        if (box.current?.contains(document.activeElement)) giveBack();
        else box.current?.querySelector<HTMLElement>('[data-igr-alert]:last-child button')?.focus();
    });
    useEffect(() => {
        const listener = (e: KeyboardEvent) => reach(e);
        window.addEventListener('keydown', listener);
        return () => window.removeEventListener('keydown', listener);
    }, []);

    return (
        <>
            {cards.map((card) => (
                <Life key={card.key} ms={LIFE_MS[card.kind]} paused={over || inside || !visible} onEnd={() => onDismiss(card.key)} />
            ))}
            <div
                ref={box}
                // Siempre está, aunque no haya avisos: el lector de pantalla solo dice lo que cambia en algo que ya conocía.
                role="log"
                aria-label={t('inbox.alerts.region', { key: REACH_KEY })}
                onPointerEnter={() => setOver(true)}
                onPointerLeave={() => setOver(false)}
                onFocus={(e) => {
                    if (e.relatedTarget instanceof HTMLElement && !e.currentTarget.contains(e.relatedTarget)) before.current = e.relatedTarget;
                    setInside(true);
                }}
                onBlur={(e) => {
                    if (!e.currentTarget.contains(e.relatedTarget)) setInside(false);
                }}
                className="igr:pointer-events-none igr:fixed igr:top-[calc(4.25rem+env(safe-area-inset-top)+var(--igr-top-bar,0px)+var(--igr-move,0px))] igr:right-3 igr:z-50 igr:flex igr:w-[min(22rem,calc(100vw-1.5rem))] igr:flex-col igr:gap-2 igr:max-sm:w-[calc(100vw-1.5rem)] igr:lg:top-auto igr:lg:right-5 igr:lg:bottom-[calc(1.25rem+env(safe-area-inset-bottom)+var(--igr-move,0px))]"
            >
                {shown.map((card, i) => (
                    <Card key={card.key} card={card} rest={i === shown.length - 1 ? rest : 0} onOpen={() => onOpen(card)} onClose={() => close(card.key)} />
                ))}
            </div>
        </>
    );
}

/** El tiempo que le queda a un aviso, se vea o no (los que van en «y 2 chats más» también se acaban). */
function Life({ ms, paused, onEnd }: { ms: number; paused: boolean; onEnd: () => void }) {
    const left = useRef<number>(ms);
    const end = useEffectEvent(onEnd);
    useEffect(() => {
        if (paused) return undefined;
        const from = Date.now();
        const timer = window.setTimeout(() => end(), left.current);
        return () => {
            window.clearTimeout(timer);
            left.current = Math.max(LEAST_MS, left.current - (Date.now() - from));
        };
    }, [paused]);
    return null;
}

function Card({ card, rest, onOpen, onClose }: { card: AlertCard; rest: number; onOpen: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { peek, kind } = card;
    const { title, body } = alertText(t, kind, peek);
    const Waits = kind === 'question' ? MessageCircleQuestion : Hand;
    return (
        <div
            data-igr-alert
            onKeyDown={(e) => {
                if (e.key !== 'Escape') return;
                e.stopPropagation();
                onClose();
            }}
            className={cn(
                'igr-enter igr:pointer-events-auto igr:flex igr:items-start igr:overflow-hidden igr:rounded-2xl igr:border igr:bg-popover igr:text-popover-foreground igr:shadow-lg',
                kind !== 'message' && 'igr:border-warning-line',
            )}
        >
            <button
                type="button"
                onClick={onOpen}
                className="igr:flex igr:min-w-0 igr:flex-1 igr:cursor-pointer igr:items-center igr:gap-3 igr:rounded-2xl igr:p-3 igr:pr-1 igr:text-left igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset"
            >
                <span className="igr:relative igr:shrink-0">
                    {kind !== 'message' ? (
                        <span className="igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-full igr:bg-warning-soft igr:text-warning-icon">
                            <Waits className="igr:size-4" aria-hidden />
                        </span>
                    ) : (
                        <Avatar name={peek?.name ?? '?'} seed={peek?.id} />
                    )}
                    {peek ? <ChannelBadge channel={peek.channel} /> : null}
                </span>
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:block igr:truncate igr:text-support igr:font-semibold">
                        {title}
                    </span>
                    <span className={cn('igr:line-clamp-1 igr:text-caption igr:text-muted-foreground', kind === 'question' && 'igr:line-clamp-2')}>
                        {body}
                    </span>
                    {rest > 0 ? <span className="igr:block igr:text-caption igr:font-medium">{t('inbox.alerts.more', { count: rest })}</span> : null}
                </span>
            </button>
            <Button size="icon" variant="ghost" className="igr:m-1.5 igr:size-7 igr:shrink-0 igr:text-muted-foreground" onClick={onClose} aria-label={t('inbox.alerts.dismiss')}>
                <X aria-hidden />
            </Button>
        </div>
    );
}
