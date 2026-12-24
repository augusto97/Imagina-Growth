import { CheckCircle2, UserCheck } from 'lucide-react';
import { type ReactNode, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/api/queries';
import { cn } from '@/lib/cn';
import { useRowViewers } from './chatPresence';
import { type SwipeAction, useSwipe } from './gestures';
import { isGuest } from './mentions/guest';
import { ViewersStack } from './Premium';
import type { ConversationSummary } from './types';

/*
 * Lo que la 0.19.0 suma a cada fila de la lista sin tocar cómo se pinta: deslizar con el dedo (derecha cierra, izquierda
 * te lo asigna, con «Deshacer»), precargar el chat al pasar el puntero o enfocarlo y quién más lo está viendo.
 */

export interface RowExtras {
    onSwipe?: (c: ConversationSummary, action: SwipeAction) => void;
    onPrefetch?: (id: string) => void;
    /** Mantenerla presionada con el dedo (0.88.0): elegirla. */
    onHold?: (id: string) => void;
}

export function SwipeRow({ c, extras, children }: { c: ConversationSummary; extras: RowExtras; children: ReactNode }) {
    const { t } = useTranslation();
    const me = useMe().data?.user.id;
    // A quien solo nombraron en el chat (0.88.0) no se le ofrece: lo cierra y lo asigna quien lo lleva.
    const mine = !isGuest(c);
    const can = Boolean(extras.onSwipe) && mine;
    const allowed = { close: can && c.status !== 'closed', assignMe: can && Boolean(me) && c.assignee?.id !== me };
    const { onHold } = extras;
    const swipe = useSwipe(allowed, (action) => extras.onSwipe?.(c, action), onHold && mine ? () => onHold(c.id) : undefined);
    const hover = useRef<number | null>(null);
    const prefetch = () => {
        if (!extras.onPrefetch || hover.current !== null) return;
        // Un momento de intención (no cada fila que cruza el puntero).
        hover.current = window.setTimeout(() => {
            hover.current = null;
            extras.onPrefetch?.(c.id);
        }, 120);
    };
    const cancel = () => {
        if (hover.current !== null) window.clearTimeout(hover.current);
        hover.current = null;
    };
    return (
        <div
            className="igr:relative igr:touch-pan-y igr:overflow-hidden igr:rounded-lg igr:pointer-coarse:select-none igr:[-webkit-touch-callout:none]"
            onPointerEnter={(e) => (e.pointerType === 'mouse' ? prefetch() : undefined)}
            onPointerLeave={cancel}
            onFocus={() => extras.onPrefetch?.(c.id)}
            {...swipe.handlers}
        >
            {swipe.offset !== 0 ? (
                <div
                    aria-hidden
                    className={cn(
                        'igr:absolute igr:inset-0 igr:flex igr:items-center igr:px-5 igr:text-support igr:font-medium',
                        swipe.direction === 'close' ? 'igr:justify-start igr:bg-emerald-700 igr:text-white' : 'igr:justify-end igr:bg-primary igr:text-primary-foreground',
                    )}
                >
                    {/* Pasado el punto en que ya cuenta, el ícono crece: se sabe sin soltar el dedo. */}
                    <span className="igr:flex igr:items-center igr:gap-2 igr:[&_svg]:size-4.5 igr:[&_svg]:transition-transform igr:motion-reduce:[&_svg]:transition-none">
                        {swipe.direction === 'close' ? <CheckCircle2 className={cn(swipe.armed && 'igr:scale-125')} /> : <UserCheck className={cn(swipe.armed && 'igr:scale-125')} />}
                        {swipe.direction === 'close' ? t('inbox.gestures.close') : t('inbox.gestures.assignMe')}
                    </span>
                </div>
            ) : null}
            <div className={cn('igr:relative', swipe.offset !== 0 && 'igr:bg-card')} style={swipe.offset !== 0 ? { transform: `translateX(${swipe.offset}px)` } : undefined}>
                {children}
            </div>
        </div>
    );
}

/** Quién más tiene abierto este chat (en la fila de la lista). */
export function RowViewers({ id }: { id: string }) {
    const me = useMe().data?.user.id;
    return <ViewersStack members={useRowViewers(id, me)} />;
}
