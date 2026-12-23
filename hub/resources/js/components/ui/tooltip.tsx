import * as TooltipPrimitive from '@radix-ui/react-tooltip';
import { useRef, useState, type ReactNode, type SyntheticEvent } from 'react';

export const TooltipProvider = TooltipPrimitive.Provider;

/** ¿El texto no cabe? Mide el descendiente marcado con `data-truncate` (o el elemento mismo). */
export function isTruncated(el: Element | null): boolean {
    const target = el?.querySelector('[data-truncate]') ?? el;
    return target !== null && target.scrollWidth > target.clientWidth;
}

/** Lo que hace algo al tocarlo: ahí el toque es de la acción, y la ayuda sale solo con el puntero o el teclado. */
const ACTS =
    'a[href], button, input, select, textarea, summary, [role="button"], [role="menuitem"], [role="option"], [role="tab"], [role="switch"], [role="checkbox"], [role="radio"]';

/**
 * Tooltip de la app. Sale al pasar el puntero o al llegar con el teclado. Lo que solo explica (una etiqueta, una fecha) también se
 * abre con un toque o un clic y se queda hasta tocar otra parte o Escape (0.84.0): con el dedo no hay otra forma de verlo.
 *
 * - `press`: el disparador es un botón que no hace nada más que explicar (`HelpTip`).
 * - `onlyIfTruncated` (0.59.0): solo se abre si el texto no cabe (el que lleva `data-truncate` dentro del disparador, cortado con
 *   `truncate`), para nombres de un renglón que se cortan con «…» sin repetir los que se leen completos.
 */
export function Tooltip({
    content,
    children,
    side = 'top',
    onlyIfTruncated = false,
    press = false,
}: {
    content: ReactNode;
    children: ReactNode;
    side?: 'top' | 'bottom' | 'left' | 'right';
    onlyIfTruncated?: boolean;
    press?: boolean;
}) {
    const trigger = useRef<HTMLButtonElement>(null);
    const [open, setOpen] = useState(false);
    /** Abierto a propósito: no se cierra cuando el puntero se va. */
    const [pinned, setPinned] = useState(false);
    const worth = () => !onlyIfTruncated || isTruncated(trigger.current);
    const explains = (e: SyntheticEvent) => press || !(e.target instanceof Element && e.target.closest(ACTS));

    return (
        <TooltipPrimitive.Root delayDuration={200} open={open || pinned} onOpenChange={(next) => setOpen(next && worth())}>
            <TooltipPrimitive.Trigger
                asChild
                ref={trigger}
                // Al cerrar un diálogo el foco vuelve al botón que lo abrió: sin el teclado de por medio, la ayuda no sale sola.
                onFocus={(e) => {
                    if (!e.currentTarget.matches(':focus-visible')) e.preventDefault();
                }}
                onBlur={() => setPinned(false)}
                onPointerDown={(e) => {
                    if (explains(e)) e.preventDefault();
                }}
                onClick={(e) => {
                    if (!explains(e)) return;
                    e.preventDefault();
                    setPinned(!pinned && worth());
                    if (pinned) setOpen(false);
                }}
            >
                {children}
            </TooltipPrimitive.Trigger>
            <TooltipPrimitive.Portal>
                <TooltipPrimitive.Content
                    side={side}
                    sideOffset={6}
                    collisionPadding={8}
                    onEscapeKeyDown={() => setPinned(false)}
                    onPointerDownOutside={(e) => {
                        // Tocar otra vez el disparador ya lo cierra.
                        if (trigger.current?.contains(e.detail.originalEvent.target as Node | null)) e.preventDefault();
                        else setPinned(false);
                    }}
                    className="igr-pop igr:z-50 igr:max-w-xs igr:rounded-lg igr:bg-foreground igr:px-2.5 igr:py-1.5 igr:text-caption igr:leading-relaxed igr:text-background igr:shadow-md igr:pointer-coarse:text-support"
                >
                    {content}
                    <TooltipPrimitive.Arrow className="igr:fill-foreground" />
                </TooltipPrimitive.Content>
            </TooltipPrimitive.Portal>
        </TooltipPrimitive.Root>
    );
}
