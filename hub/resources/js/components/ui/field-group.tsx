import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/**
 * Un grupo de campos en su recuadro, con el título adentro (0.84.0). El `<legend>` de un `<fieldset>` con borde se pinta montado sobre la
 * línea, y al lado de una tarjeta se ve como un error. El grupo sigue teniendo nombre para el lector de pantalla.
 */
export function FieldGroup({
    title,
    disabled,
    className,
    contentClassName,
    children,
}: {
    title: ReactNode;
    disabled?: boolean;
    className?: string;
    contentClassName?: string;
    children: ReactNode;
}) {
    return (
        <fieldset disabled={disabled} className={cn('igr:min-w-0 igr:rounded-xl igr:border igr:p-4', className)}>
            <legend className="igr:float-left igr:mb-2.5 igr:w-full igr:text-support igr:font-medium">{title}</legend>
            <div className={cn('igr:clear-both igr:space-y-3', contentClassName)}>{children}</div>
        </fieldset>
    );
}
