import * as DialogPrimitive from '@radix-ui/react-dialog';
import type { ComponentProps, HTMLAttributes } from 'react';
import { cn } from '@/lib/cn';
import { DialogFrame, DialogRoot, OVERLAY, type FrameProps } from './dialog-frame';

export const Dialog = DialogRoot;
export const DialogTrigger = DialogPrimitive.Trigger;
export const DialogClose = DialogPrimitive.Close;

/**
 * Un diálogo del panel. La cabecera, el pie y la X quedan fijos y solo se desplaza el cuerpo; con algo escrito sin guardar no se
 * cierra al tocar afuera y la X y Escape preguntan (`dirty`, ver dialog-frame.tsx); al cerrar, el foco vuelve a quien lo abrió.
 */
export function DialogContent({ className, children, ...props }: FrameProps) {
    return (
        <DialogPrimitive.Portal>
            <DialogPrimitive.Overlay className={OVERLAY} />
            <DialogFrame
                boxClassName="igr-dialog igr:fixed igr:top-[3dvh] igr:left-1/2 igr:z-50 igr:max-h-[94dvh] igr:w-[calc(100%-2rem)] igr:max-w-lg igr:-translate-x-1/2 igr:rounded-2xl igr:border igr:sm:top-[12vh] igr:sm:max-h-[84dvh]"
                innerClassName="igr:p-(--igr-pad) igr:[--igr-pad:1.5rem]"
                className={className}
                {...props}
            >
                {children}
            </DialogFrame>
        </DialogPrimitive.Portal>
    );
}

// La cabecera y el pie llegan a los bordes y se quedan pegados mientras se desplaza lo del medio (el navegador cuenta el relleno
// de lo que se desplaza, así que se pegan ese tanto más afuera). En una pantalla muy baja (el celular acostado, o con mucho
// aumento) no se pegan: taparían lo poco que se ve.
const STUCK = 'igr:z-10 igr:-mx-(--igr-pad) igr:bg-popover igr:px-(--igr-pad) igr:transition-shadow igr:duration-150 igr:[@media(min-height:32rem)]:sticky';

export function DialogHeader({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return (
        <div
            data-igr-header
            className={cn(
                STUCK,
                'igr:-top-(--igr-pad) igr:-mt-(--igr-pad) igr:mb-2 igr:flex igr:flex-col igr:gap-1 igr:pt-(--igr-pad) igr:pr-[calc(var(--igr-pad)+1.5rem)] igr:pb-2 igr:group-data-[more-above]/dialog:shadow-[0_1px_0_0_var(--border)]',
                className,
            )}
            {...props}
        />
    );
}

export function DialogFooter({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return (
        <div
            data-igr-footer
            className={cn(
                STUCK,
                'igr:-bottom-(--igr-pad) igr:mt-3 igr:-mb-(--igr-pad) igr:flex igr:flex-wrap igr:justify-end igr:gap-2 igr:pt-3 igr:pb-(--igr-pad) igr:group-data-[more-below]/dialog:shadow-[0_-1px_0_0_var(--border)]',
                className,
            )}
            {...props}
        />
    );
}

export function DialogTitle({ className, ...props }: ComponentProps<typeof DialogPrimitive.Title>) {
    return <DialogPrimitive.Title className={cn('igr:text-section igr:font-semibold igr:tracking-tight', className)} {...props} />;
}

export function DialogDescription({ className, ...props }: ComponentProps<typeof DialogPrimitive.Description>) {
    return <DialogPrimitive.Description className={cn('igr:text-support igr:text-muted-foreground', className)} {...props} />;
}
