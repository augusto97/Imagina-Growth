import * as TooltipPrimitive from '@radix-ui/react-tooltip';
import { useRef, useState, type ReactNode } from 'react';

export const TooltipProvider = TooltipPrimitive.Provider;

/** ¿El texto no cabe? Mide el descendiente marcado con `data-truncate` (o el elemento mismo). */
export function isTruncated(el: Element | null): boolean {
    const target = el?.querySelector('[data-truncate]') ?? el;
    return target !== null && target.scrollWidth > target.clientWidth;
}

/**
 * Tooltip de la app. `onlyIfTruncated` (0.59.0): solo se abre si el texto no cabe (el que lleva `data-truncate` dentro
 * del disparador, cortado con `truncate`), para nombres de un renglón que se cortan con «…» sin repetir los que se leen
 * completos. Sin esa opción, se abre siempre, como antes.
 */
export function Tooltip({
    content,
    children,
    side = 'top',
    onlyIfTruncated = false,
}: {
    content: ReactNode;
    children: ReactNode;
    side?: 'top' | 'bottom' | 'left' | 'right';
    onlyIfTruncated?: boolean;
}) {
    const ref = useRef<HTMLButtonElement>(null);
    const [open, setOpen] = useState(false);
    const controlled = onlyIfTruncated ? { open, onOpenChange: (next: boolean) => setOpen(next && isTruncated(ref.current)) } : {};
    return (
        <TooltipPrimitive.Root delayDuration={200} {...controlled}>
            <TooltipPrimitive.Trigger asChild ref={onlyIfTruncated ? ref : undefined}>
                {children}
            </TooltipPrimitive.Trigger>
            <TooltipPrimitive.Portal>
                <TooltipPrimitive.Content
                    side={side}
                    sideOffset={6}
                    className="igr:z-50 igr:max-w-xs igr:rounded-lg igr:bg-foreground igr:px-2.5 igr:py-1.5 igr:text-xs igr:leading-relaxed igr:text-background igr:shadow-md"
                >
                    {content}
                    <TooltipPrimitive.Arrow className="igr:fill-foreground" />
                </TooltipPrimitive.Content>
            </TooltipPrimitive.Portal>
        </TooltipPrimitive.Root>
    );
}
