import type { HTMLAttributes } from 'react';
import { cn } from '@/lib/cn';

/**
 * Tarjeta del sistema v4: `rounded-xl` (14 px), borde suave y sombra corta sobre el gris lavanda de la página; 16 px de
 * aire en el celular y 20 px desde `sm`. Para una tarjeta que se puede abrir (un enlace), agrega
 * `igr:transition-shadow igr:hover:shadow-md` y el foco visible. Dentro de una tarjeta, agrupa con un fondo tenue
 * (`igr:rounded-lg igr:bg-muted/60`) o con separadores, no con otra caja con borde (rediseño v4 §5).
 */
export function Card({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('igr:rounded-xl igr:border igr:bg-card igr:text-card-foreground igr:shadow-xs', className)} {...props} />;
}

export function CardHeader({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('igr:flex igr:flex-col igr:gap-1 igr:p-4 igr:pb-2 igr:sm:p-5 igr:sm:pb-2', className)} {...props} />;
}

export function CardTitle({ className, ...props }: HTMLAttributes<HTMLHeadingElement>) {
    return <h3 className={cn('igr:text-[15px] igr:font-semibold igr:leading-snug igr:tracking-tight', className)} {...props} />;
}

export function CardDescription({ className, ...props }: HTMLAttributes<HTMLParagraphElement>) {
    return <p className={cn('igr:text-support igr:text-muted-foreground', className)} {...props} />;
}

export function CardContent({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('igr:p-4 igr:pt-2 igr:sm:p-5 igr:sm:pt-2', className)} {...props} />;
}

export function CardFooter({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:bg-muted/30 igr:px-4 igr:py-3 igr:sm:px-5', className)} {...props} />;
}
