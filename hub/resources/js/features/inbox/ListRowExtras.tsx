import { CheckCircle2, UserCheck } from 'lucide-react';
import { type ReactNode, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/api/queries';
import { cn } from '@/lib/cn';
import { useListViewers } from './chatPresence';
import { type SwipeAction, useSwipe } from './gestures';
import { ViewersStack } from './Premium';
import type { ConversationSummary } from './types';

/*
 * Lo que la 0.19.0 suma a cada fila de la lista sin tocar cómo se pinta: deslizar con el dedo (derecha cierra, izquierda
 * te lo asigna, con «Deshacer»), precargar el chat al pasar el puntero o enfocarlo y quién más lo está viendo.
 */

export interface RowExtras {
    onSwipe?: (c: ConversationSummary, action: SwipeAction) => void;
    onPrefetch?: (id: string) => void;
}

export function SwipeRow({ c, extras, children }: { c: ConversationSummary; extras: RowExtras; children: ReactNode }) {
    const { t } = useTranslation();
    const me = useMe().data?.user.id;
    const allowed = { close: Boolean(extras.onSwipe) && c.status !== 'closed', assignMe: Boolean(extras.onSwipe) && Boolean(me) && c.assignee?.id !== me };
    const swipe = useSwipe(allowed, (action) => extras.onSwipe?.(c, action));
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
            className="igr:relative igr:overflow-hidden igr:touch-pan-y"
            onPointerEnter={(e) => (e.pointerType === 'mouse' ? prefetch() : undefined)}
            onPointerLeave={cancel}
            onFocus={() => extras.onPrefetch?.(c.id)}
            {...swipe.handlers}
        >
            {swipe.offset !== 0 ? (
                <div
                    aria-hidden
                    className={cn(
                        'igr:absolute igr:inset-0 igr:flex igr:items-center igr:px-5 igr:text-xs igr:font-medium igr:text-white igr:transition-colors',
                        swipe.direction === 'close' ? 'igr:justify-start' : 'igr:justify-end',
                        swipe.direction === 'close' ? (swipe.armed ? 'igr:bg-success' : 'igr:bg-success/70') : swipe.armed ? 'igr:bg-primary' : 'igr:bg-primary/70',
                    )}
                >
                    <span className="igr:flex igr:items-center igr:gap-1.5">
                        {swipe.direction === 'close' ? <CheckCircle2 className="igr:size-4" /> : <UserCheck className="igr:size-4" />}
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
    const viewersOf = useListViewers(me);
    return <ViewersStack members={viewersOf(id)} />;
}
