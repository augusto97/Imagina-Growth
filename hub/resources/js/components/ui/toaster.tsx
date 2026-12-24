import { CircleAlert, CircleCheck, Info, X } from 'lucide-react';
import { useEffect, useEffectEvent, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { useTranslation } from 'react-i18next';
import { useKeyboardUse } from '@/hooks/useKeyboardUse';
import { DESKTOP_QUERY, useMedia } from '@/hooks/useMedia';
import { modalOpen } from '@/hooks/useShortcuts';
import { cn } from '@/lib/cn';
import { returnFocus } from '@/lib/focus';
import { liftToClear } from '@/lib/keepClear';
import { toastLife, useToasts, type Toast } from '@/stores/toast';
import { Kbd } from './kbd';

/** La tecla que lleva a los avisos desde cualquier parte (la misma de otras apps). */
const REACH_KEY = 'F8';

/** Lo que tarda en cerrarse un menú. */
const MENU_CLOSES_MS = 250;

const TONES = {
    success: { icon: CircleCheck, color: 'igr:text-success-icon' },
    error: { icon: CircleAlert, color: 'igr:text-destructive-icon' },
    default: { icon: Info, color: 'igr:text-muted-foreground' },
};

function onVisibility(change: () => void): () => void {
    document.addEventListener('visibilitychange', change);
    return () => document.removeEventListener('visibilitychange', change);
}

/**
 * Los avisos cortos («Guardado», «Deshacer»). En el escritorio, abajo a la derecha y encima de lo que se toca ahí (`liftToClear`).
 * En el celular y la tableta, arriba y debajo de la cabecera: abajo tapaban el menú y, en un chat, el mensaje que se está
 * escribiendo.
 *
 * El reloj para mientras el puntero o el foco están en un aviso, o la pestaña no está a la vista. F8 lleva a su botón y otra vez F8
 * (o cerrarlo) devuelve el foco a donde estaba.
 */
export function Toaster() {
    const { t } = useTranslation();
    const { toasts, dismiss } = useToasts();
    const box = useRef<HTMLDivElement>(null);
    /** Lo que tenía el foco antes de llegar a los avisos. */
    const before = useRef<HTMLElement | null>(null);
    // Se anota en cuál está, no solo «sí»: si ese aviso desaparece, el reloj de los demás sigue.
    const [over, setOver] = useState<number | null>(null);
    const [inside, setInside] = useState<number | null>(null);
    const hidden = useSyncExternalStore(onVisibility, () => document.visibilityState === 'hidden');
    const keyboard = useKeyboardUse();
    const desktop = useMedia(DESKTOP_QUERY);
    const paused = hidden || toasts.some((item) => item.id === over || item.id === inside);

    const giveBack = () => {
        const active = document.activeElement;
        if (!(active instanceof HTMLElement) || !box.current?.contains(active)) return;
        active.blur();
        returnFocus({ node: before.current, menuButton: null, dialog: null });
    };
    const close = (id: number) => {
        giveBack();
        dismiss(id);
    };

    const reach = useEffectEvent((e: KeyboardEvent) => {
        // Con un diálogo abierto el foco es de él.
        if (e.key !== REACH_KEY || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || toasts.length === 0 || modalOpen()) return;
        e.preventDefault();
        if (box.current?.contains(document.activeElement)) giveBack();
        else box.current?.querySelector<HTMLElement>('[data-igr-toast]:last-child button')?.focus();
    });
    useEffect(() => {
        const listener = (e: KeyboardEvent) => reach(e);
        window.addEventListener('keydown', listener);
        return () => window.removeEventListener('keydown', listener);
    }, []);

    // En el escritorio van en la esquina donde también están «Enviar» y «Guardar»: suben lo justo para no taparlos.
    useLayoutEffect(() => {
        const place = () => {
            const node = box.current;
            node?.style.setProperty('--igr-lift', '0px');
            if (node && desktop) node.style.setProperty('--igr-lift', `${liftToClear(node)}px`);
        };
        place();
        // Lo que se elige en un menú avisa antes de que el menú se cierre, y mientras tanto lo de atrás no recibe el puntero ni se deja medir.
        const later = window.setTimeout(place, MENU_CLOSES_MS);
        window.addEventListener('resize', place);
        return () => {
            window.clearTimeout(later);
            window.removeEventListener('resize', place);
        };
    }, [toasts, desktop]);

    return (
        <div
            ref={box}
            // Tocar un aviso no cierra el diálogo que esté abierto (dialog-frame.tsx).
            data-igr-toaster
            role="region"
            aria-live="polite"
            aria-label={t('ui.toast.region', { key: REACH_KEY })}
            className="igr:pointer-events-none igr:fixed igr:top-[calc(4.25rem+env(safe-area-inset-top)+var(--igr-top-bar,0px))] igr:right-4 igr:z-[60] igr:flex igr:w-90 igr:max-w-[calc(100vw-2rem)] igr:flex-col igr:gap-2 igr:max-lg:[&>*:nth-last-child(n+3)]:hidden igr:max-sm:w-full igr:lg:top-auto igr:lg:right-5 igr:lg:bottom-[calc(1.25rem+env(safe-area-inset-bottom)+var(--igr-lift,0px))]"
        >
            {toasts.map((item) => (
                <ToastCard
                    key={item.id}
                    item={item}
                    paused={paused}
                    hint={keyboard && item.action !== undefined && inside === null}
                    onOver={(yes) => setOver((id) => (yes ? item.id : id === item.id ? null : id))}
                    onInside={(yes, from) => {
                        if (yes && from !== undefined && !box.current?.contains(from)) before.current = from;
                        setInside((id) => (yes ? item.id : id === item.id ? null : id));
                    }}
                    onClose={() => close(item.id)}
                    onEnd={() => dismiss(item.id)}
                />
            ))}
        </div>
    );
}

/** Cuenta el tiempo que un aviso lleva a la vista y se detiene con `paused`. */
function useClock(life: number, paused: boolean, onEnd: () => void): void {
    const left = useRef(life);
    const end = useEffectEvent(onEnd);
    useEffect(() => {
        if (paused) return undefined;
        const from = Date.now();
        const timer = window.setTimeout(() => end(), Math.max(left.current, 0));
        return () => {
            window.clearTimeout(timer);
            left.current -= Date.now() - from;
        };
    }, [paused]);
}

function ToastCard({
    item,
    paused,
    hint,
    onOver,
    onInside,
    onClose,
    onEnd,
}: {
    item: Toast;
    paused: boolean;
    /** Decir con qué tecla se llega al botón. */
    hint: boolean;
    onOver: (yes: boolean) => void;
    onInside: (yes: boolean, from?: HTMLElement | null) => void;
    onClose: () => void;
    onEnd: () => void;
}) {
    const { t } = useTranslation();
    const { icon: Icon, color } = TONES[item.tone];
    const life = toastLife(item);
    useClock(life, paused, onEnd);
    return (
        <div
            data-igr-toast
            onPointerEnter={() => onOver(true)}
            onPointerLeave={() => onOver(false)}
            onFocus={(e) => onInside(true, e.relatedTarget instanceof HTMLElement ? e.relatedTarget : null)}
            onBlur={(e) => {
                if (!e.currentTarget.contains(e.relatedTarget)) onInside(false);
            }}
            onKeyDown={(e) => {
                if (e.key !== 'Escape') return;
                e.stopPropagation();
                onClose();
            }}
            // Arriba entra desde su lugar, no desde abajo.
            className="igr-toast igr:pointer-events-auto igr:relative igr:flex igr:items-start igr:gap-2.5 igr:overflow-hidden igr:rounded-xl igr:border igr:bg-popover igr:p-3.5 igr:text-popover-foreground igr:shadow-lg igr:max-lg:[animation-name:igr-pop-in]!"
        >
            <Icon className={cn('igr:mt-px igr:size-[18px] igr:shrink-0', color)} aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-semibold igr:break-words">{item.title}</p>
                {item.description ? <p className="igr:mt-0.5 igr:text-support igr:break-words igr:text-muted-foreground">{item.description}</p> : null}
                {hint ? (
                    <p className="igr:mt-1.5 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        <Kbd>{REACH_KEY}</Kbd>
                        {t('ui.toast.reach')}
                    </p>
                ) : null}
            </div>
            {item.action ? (
                <button
                    type="button"
                    onClick={() => {
                        onClose();
                        item.action?.onClick();
                    }}
                    className="igr:-my-1 igr:min-h-7 igr:shrink-0 igr:rounded-md igr:px-2 igr:text-support igr:font-semibold igr:text-primary igr:hover:bg-accent igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:-my-2.5 igr:pointer-coarse:min-h-10"
                >
                    {item.action.label}
                </button>
            ) : null}
            <button
                type="button"
                onClick={onClose}
                aria-label={t('common.close')}
                className="igr:-my-1 igr:-mr-1.5 igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:-my-2.5 igr:pointer-coarse:-mr-3 igr:pointer-coarse:size-10"
            >
                <X className="igr:size-3.5" aria-hidden />
            </button>
            {item.action && item.duration ? (
                // La cuenta atrás del «Deshacer», a la vista (y quieta con movimiento reducido o mientras espera).
                <span
                    aria-hidden
                    className="igr:absolute igr:inset-x-0 igr:bottom-0 igr:h-0.5 igr:origin-left igr:bg-primary/60 igr:motion-safe:animate-[igr-toast-countdown_linear_forwards]"
                    style={{ animationDuration: `${life}ms`, animationPlayState: paused ? 'paused' : 'running' }}
                />
            ) : null}
        </div>
    );
}
