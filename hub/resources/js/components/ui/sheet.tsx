import * as DialogPrimitive from '@radix-ui/react-dialog';
import type { ComponentProps, HTMLAttributes } from 'react';
import { cn } from '@/lib/cn';
import { DialogFrame, DialogRoot, OVERLAY, type FrameProps } from './dialog-frame';

/**
 * Cajón lateral (Sheet) sobre el diálogo de Radix: foco atrapado, Escape y clic afuera cierran, y el foco vuelve a lo
 * que lo abrió. `side="right"` (detalle o filtros en el escritorio), `left` (menús) o `bottom` (acciones en el
 * celular, al alcance del pulgar). Mide `100dvh` para que la barra del navegador del celular no tape nada.
 *
 * Con algo escrito sin guardar no se cierra al tocar afuera, y la X y Escape preguntan (`dirty`, ver dialog-frame.tsx). El
 * cajón de abajo es de opciones y filtros que se aplican al momento: solo cuenta lo que esté en un formulario.
 */
export const Sheet = DialogRoot;
export const SheetTrigger = DialogPrimitive.Trigger;
export const SheetClose = DialogPrimitive.Close;

const SIDES = {
    right: 'igr-sheet-right igr:inset-y-0 igr:right-0 igr:h-dvh igr:w-full igr:max-w-md igr:border-l igr:pt-[env(safe-area-inset-top)] igr:sm:rounded-l-2xl',
    left: 'igr-sheet-left igr:inset-y-0 igr:left-0 igr:h-dvh igr:w-full igr:max-w-sm igr:border-r igr:pt-[env(safe-area-inset-top)] igr:sm:rounded-r-2xl',
    bottom: 'igr-sheet-bottom igr:inset-x-0 igr:bottom-0 igr:max-h-[85dvh] igr:w-full igr:rounded-t-2xl igr:border-t',
} as const;

export function SheetContent({ side = 'right', className, children, ...props }: FrameProps & { side?: keyof typeof SIDES }) {
    return (
        <DialogPrimitive.Portal>
            <DialogPrimitive.Overlay className={OVERLAY} />
            <DialogFrame
                // La zona segura de abajo (la barra de gestos del celular) no tapa los botones del pie.
                boxClassName={cn('igr:fixed igr:z-50 igr:pb-[env(safe-area-inset-bottom)]', SIDES[side])}
                innerClassName="igr:flex igr:flex-col"
                // A los lados el cajón llega detrás de la barra de estado: la X baja con la zona segura.
                closeClassName={side === 'bottom' ? undefined : 'igr:top-[calc(0.875rem+env(safe-area-inset-top))] igr:pointer-coarse:top-[calc(0.5rem+env(safe-area-inset-top))]'}
                footerCounts={side !== 'bottom'}
                className={className}
                {...props}
            >
                {children}
            </DialogFrame>
        </DialogPrimitive.Portal>
    );
}

export function SheetHeader({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div data-igr-header className={cn('igr:flex igr:shrink-0 igr:flex-col igr:gap-1 igr:border-b igr:px-5 igr:py-4 igr:pr-14', className)} {...props} />;
}

/** El cuerpo se desplaza solo, con la cabecera y el pie quietos; en una pantalla muy baja se desplaza todo junto. */
export function SheetBody({ className, ...props }: ComponentProps<'div'>) {
    return (
        <div
            className={cn(
                'igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:overscroll-contain igr:px-5 igr:py-4 igr:[@media(max-height:26rem)]:flex-none igr:[@media(max-height:26rem)]:overflow-visible',
                className,
            )}
            {...props}
        />
    );
}

export function SheetFooter({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div data-igr-footer className={cn('igr:flex igr:shrink-0 igr:flex-wrap igr:justify-end igr:gap-2 igr:border-t igr:bg-card igr:px-5 igr:py-3', className)} {...props} />;
}

export function SheetTitle({ className, ...props }: ComponentProps<typeof DialogPrimitive.Title>) {
    return <DialogPrimitive.Title className={cn('igr:text-section igr:font-semibold', className)} {...props} />;
}

export function SheetDescription({ className, ...props }: ComponentProps<typeof DialogPrimitive.Description>) {
    return <DialogPrimitive.Description className={cn('igr:text-support igr:text-muted-foreground', className)} {...props} />;
}
