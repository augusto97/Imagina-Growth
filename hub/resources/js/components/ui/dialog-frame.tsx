import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { createContext, memo, use, useCallback, useEffect, useRef, useState, type ComponentProps, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useFieldChanges } from '@/hooks/useFieldChanges';
import { useReturnFocus } from '@/hooks/useReturnFocus';
import { cn } from '@/lib/cn';
import { Button } from './button';

/*
 * Lo que comparten los diálogos y los cajones (0.84.0), para que cada pantalla solo ponga su contenido:
 *
 * 1. La caja no se desplaza: se desplaza lo de adentro, con la cabecera, el pie y la X siempre a la vista.
 * 2. No bota lo que se escribió: con algo sin guardar, tocar afuera no cierra, y la X y Escape preguntan. «Cancelar» cierra sin
 *    preguntar: ya es una respuesta. Tocar un aviso (`Toaster`) nunca cierra.
 * 3. Al cerrar, el foco vuelve a quien lo abrió, y mientras se va conserva lo que decía («¿Borrar «Make»?», no «¿Borrar «»?»).
 */

const OpenContext = createContext<boolean | undefined>(undefined);

/** La raíz de un diálogo o de un cajón: la de Radix, que además le dice al marco si está abierto. */
export function DialogRoot({ children, ...props }: ComponentProps<typeof DialogPrimitive.Root>) {
    return (
        <DialogPrimitive.Root {...props}>
            <OpenContext value={props.open}>{children}</OpenContext>
        </DialogPrimitive.Root>
    );
}

/** Mientras se cierra, lo de adentro se queda como estaba: la pantalla ya soltó lo que mostraba. */
const Held = memo(
    ({ children }: { held: boolean; children: ReactNode }) => children,
    (_, next) => next.held,
);

export type FrameProps = ComponentProps<typeof DialogPrimitive.Content> & {
    /**
     * ¿Hay algo sin guardar? Casi nunca hace falta decirlo: sin esta propiedad se miran los campos (`useFieldChanges`). La pasa la
     * pantalla que sabe más: `dirty={hora !== '' || undefined}` si algo se elige con botones (con `undefined` se siguen mirando los
     * campos) y `dirty={false}` si todo se aplica al momento, como un filtro.
     */
    dirty?: boolean;
};

export const OVERLAY = 'igr-overlay igr:fixed igr:inset-0 igr:z-50 igr:bg-[oklch(0.16_0.02_285/0.45)] igr:backdrop-blur-[2px]';

/** La X de cerrar: el ícono queda en el mismo lugar y en una pantalla táctil la zona de toque es de 40 px. */
export const CLOSE_BUTTON =
    'igr:absolute igr:top-3.5 igr:right-3.5 igr:z-20 igr:flex igr:size-7 igr:items-center igr:justify-center igr:rounded-md igr:text-muted-foreground igr:transition-colors igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:top-2 igr:pointer-coarse:right-2 igr:pointer-coarse:size-10';

// Lo que dice cómo se acomoda lo de adentro va en la parte que se desplaza; el ancho, el alto y el lugar, en la caja.
const INNER = /^igr:(?:[^\s[\]:]+:)*(?:p[xytrbl]?-|flex$|flex-(?:row|col|wrap)$|grid$|grid-cols-|gap-|space-[xy]-|overflow-)/;

/** El relleno que pide una pantalla, dicho también a la cabecera y al pie (que llegan hasta los bordes). */
const PADDING: Record<string, string> = {
    'igr:p-0': 'igr:[--igr-pad:0rem]',
    'igr:p-2': 'igr:[--igr-pad:0.5rem]',
    'igr:max-sm:p-4': 'igr:max-sm:[--igr-pad:1rem]',
};

/** Reparte las clases de una pantalla entre la caja y lo que se desplaza. */
export function splitClasses(className: string | undefined): { box: string; inner: string } {
    const box: string[] = [];
    const inner: string[] = [];
    for (const name of (className ?? '').split(/\s+/).filter(Boolean)) {
        if (!INNER.test(name)) box.push(name);
        else inner.push(name, PADDING[name] ?? '');
    }
    return { box: box.join(' '), inner: inner.filter(Boolean).join(' ') };
}

/** Un aviso está encima del diálogo, pero no es «afuera»: tocarlo (cerrar, «Deshacer») no cierra nada. */
function inToaster(event: { detail: { originalEvent: Event } }): boolean {
    const target = event.detail.originalEvent.target;
    return target instanceof Element && target.closest('[data-igr-toaster]') !== null;
}

/**
 * Marca si queda algo por ver arriba o abajo (`data-more-above`, `data-more-below`): la línea de la cabecera y del pie solo sale
 * cuando algo pasa por debajo. También deja espacio para que un campo no reciba el foco tapado por ellos.
 */
function watchEdges(node: HTMLElement): () => void {
    const update = () => {
        node.toggleAttribute('data-more-above', node.scrollTop > 1);
        node.toggleAttribute('data-more-below', node.scrollHeight - node.clientHeight - node.scrollTop > 1);
        node.style.scrollPaddingTop = `${(node.querySelector<HTMLElement>('[data-igr-header]')?.offsetHeight ?? 0) + 8}px`;
        node.style.scrollPaddingBottom = `${(node.querySelector<HTMLElement>('[data-igr-footer]')?.offsetHeight ?? 0) + 8}px`;
    };
    update();
    node.addEventListener('scroll', update, { passive: true });
    if (typeof ResizeObserver === 'undefined') return () => node.removeEventListener('scroll', update);
    const size = new ResizeObserver(update);
    const watch = () => {
        size.disconnect();
        size.observe(node);
        for (const child of node.children) size.observe(child);
    };
    watch();
    const list = new MutationObserver(watch);
    list.observe(node, { childList: true });
    return () => {
        node.removeEventListener('scroll', update);
        size.disconnect();
        list.disconnect();
    };
}

export function DialogFrame({
    dirty,
    footerCounts = true,
    boxClassName,
    innerClassName,
    closeClassName,
    className,
    children,
    onEscapeKeyDown,
    onPointerDownOutside,
    onCloseAutoFocus,
    ref,
    ...props
}: FrameProps & {
    boxClassName: string;
    innerClassName: string;
    closeClassName?: string;
    /** ¿Los campos de una caja con pie se guardan con un botón? En el cajón de abajo no: son filtros que se aplican al momento. */
    footerCounts?: boolean;
}) {
    const { t } = useTranslation();
    const open = use(OpenContext);
    const box = useRef<HTMLDivElement | null>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const close = useRef<HTMLButtonElement>(null);
    const leaving = useRef(false);
    const [asking, setAsking] = useState(false);
    const changed = useFieldChanges(scroller, { footer: footerCounts, cancelLabel: t('common.cancel') });
    const back = useReturnFocus(box, onCloseAutoFocus);
    useEffect(() => (scroller.current ? watchEdges(scroller.current) : undefined), []);
    const setBox = useCallback(
        (node: HTMLDivElement | null) => {
            box.current = node;
            if (typeof ref === 'function') return ref(node);
            if (ref) ref.current = node;
        },
        [ref],
    );
    // Una confirmación no guarda nada: escribir el nombre de lo que se borra no es algo que se pierda.
    const unsaved = () => dirty ?? (props.role !== 'alertdialog' && changed());
    const classes = splitClasses(className);

    return (
        <DialogPrimitive.Content
            ref={setBox}
            className={cn('igr:flex igr:flex-col igr:overflow-hidden igr:bg-popover igr:text-popover-foreground igr:shadow-lg igr:focus:outline-none', boxClassName, classes.box)}
            onEscapeKeyDown={(e) => {
                onEscapeKeyDown?.(e);
                // Una lista de opciones abierta en un campo se cierra primero (`useSuggestions`).
                if (e.target instanceof Element && e.target.matches('[data-igr-list="open"]')) e.preventDefault();
                if (e.defaultPrevented || !unsaved()) return;
                e.preventDefault();
                setAsking(true);
            }}
            onPointerDownOutside={(e) => {
                onPointerDownOutside?.(e);
                if (inToaster(e) || unsaved()) e.preventDefault();
            }}
            onCloseAutoFocus={back}
            {...props}
        >
            <div ref={scroller} data-igr-scroll className={cn('igr:group/dialog igr:min-h-0 igr:flex-1 igr:overflow-x-hidden igr:overflow-y-auto igr:overscroll-contain', innerClassName, classes.inner)}>
                <Held held={open === false}>{children}</Held>
            </div>
            <DialogPrimitive.Close
                ref={close}
                className={cn(CLOSE_BUTTON, closeClassName)}
                aria-label={t('common.close')}
                onClick={(e) => {
                    if (!leaving.current && unsaved()) {
                        e.preventDefault();
                        setAsking(true);
                    }
                    leaving.current = false;
                }}
            >
                <X className="igr:size-4" aria-hidden />
            </DialogPrimitive.Close>
            <DiscardQuestion
                open={asking}
                onStay={() => setAsking(false)}
                onDiscard={() => {
                    setAsking(false);
                    leaving.current = true;
                    close.current?.click();
                }}
            />
        </DialogPrimitive.Content>
    );
}

/** «¿Cerrar sin guardar?»: la respuesta que no pierde nada tiene el foco. */
function DiscardQuestion({ open, onStay, onDiscard }: { open: boolean; onStay: () => void; onDiscard: () => void }) {
    return (
        <DialogPrimitive.Root open={open} onOpenChange={(next) => !next && onStay()}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className={OVERLAY} />
                <DiscardBox onStay={onStay} onDiscard={onDiscard} />
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

function DiscardBox({ onStay, onDiscard, ref, ...props }: { onStay: () => void; onDiscard: () => void } & ComponentProps<typeof DialogPrimitive.Content>) {
    const { t } = useTranslation();
    const box = useRef<HTMLDivElement | null>(null);
    const stay = useRef<HTMLButtonElement>(null);
    const back = useReturnFocus(box);
    const setBox = useCallback(
        (node: HTMLDivElement | null) => {
            box.current = node;
            if (typeof ref === 'function') return ref(node);
            if (ref) ref.current = node;
        },
        [ref],
    );
    return (
        <DialogPrimitive.Content
            ref={setBox}
            role="alertdialog"
            onOpenAutoFocus={(e) => {
                e.preventDefault();
                stay.current?.focus();
            }}
            onCloseAutoFocus={back}
            className="igr-dialog igr:fixed igr:top-[20vh] igr:left-1/2 igr:z-50 igr:w-[calc(100%-2rem)] igr:max-w-md igr:-translate-x-1/2 igr:rounded-2xl igr:border igr:bg-popover igr:p-6 igr:text-popover-foreground igr:shadow-lg igr:focus:outline-none"
            {...props}
        >
            <DialogPrimitive.Title className="igr:text-section igr:font-semibold igr:tracking-tight">{t('ui.discard.title')}</DialogPrimitive.Title>
            <DialogPrimitive.Description className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('ui.discard.help')}</DialogPrimitive.Description>
            <div className="igr:mt-6 igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                <Button type="button" variant="outline" onClick={onDiscard}>
                    {t('ui.discard.discard')}
                </Button>
                <Button ref={stay} type="button" onClick={onStay}>
                    {t('ui.discard.stay')}
                </Button>
            </div>
        </DialogPrimitive.Content>
    );
}
