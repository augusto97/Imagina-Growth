import type { ComponentProps, HTMLAttributes, ReactNode } from 'react';
import { cn } from '@/lib/cn';

/**
 * Tarjeta del sistema v5: `rounded-xl` (14 px), línea de pelo y sombra corta sobre el gris lavanda de la página; 16 px de
 * aire en el celular y 20 px desde `sm`. Una tarjeta que se puede abrir (un enlace) lleva `CARD_LINK`: se levanta al pasar
 * el mouse y muestra el foco. Dentro de una tarjeta, agrupa con separadores de borde a borde (`CARD_ROWS`) o con un fondo
 * tenue (`igr:rounded-lg igr:bg-muted/60`), no con otra caja con borde.
 */
/** Para la tarjeta que es un enlace o un botón: se levanta un poco al pasar el mouse. */
export const CARD_LINK = 'igr:transition-[box-shadow,border-color,transform] igr:duration-200 igr:hover:-translate-y-px igr:hover:border-border-strong igr:hover:shadow-md igr:active:translate-y-0';

/** Una lista dentro de la tarjeta, de borde a borde y separada por la línea de pelo. La tarjeta lleva `overflow-hidden`. */
export const CARD_ROWS = 'igr:divide-y igr:border-t';
/** Cada fila de esa lista. */
export const CARD_ROW = 'igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:sm:px-5';
/** Una fila que se abre: el fondo cambia al pasar el mouse y el foco queda adentro, sin cortarse. */
export const CARD_ROW_LINK =
    'igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset';

export function Card({ className, ...props }: ComponentProps<'div'>) {
    return <div className={cn('igr:rounded-xl igr:border igr:bg-card igr:text-card-foreground igr:shadow-xs', className)} {...props} />;
}

/**
 * El encabezado de una tarjeta en una pieza: título, una línea de apoyo, la ayuda «?» al lado del título y la acción a la
 * derecha. Trae su aire (16 px, 20 desde `sm`); lo que sigue abajo empieza con su propio margen o con `CARD_ROWS`.
 */
export function CardHeading({
    title,
    description,
    help,
    action,
    as: Tag = 'h2',
    id,
    className,
}: {
    title: ReactNode;
    description?: ReactNode;
    help?: ReactNode;
    action?: ReactNode;
    as?: 'h2' | 'h3';
    id?: string;
    className?: string;
}) {
    return (
        <div className={cn('igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-start igr:gap-x-3 igr:p-4 igr:sm:p-5', className)}>
            <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                <Tag id={id} className="igr:text-heading igr:font-semibold igr:text-foreground">
                    {title}
                </Tag>
                {help}
            </div>
            {action ? <div className="igr:flex igr:items-center igr:gap-2 igr:justify-self-end igr:sm:row-span-2">{action}</div> : null}
            {/* En el celular la línea de apoyo va debajo, a todo el ancho: al lado de un botón quedaba en cuatro renglones. */}
            {description ? <div className="igr:col-start-1 igr:mt-0.5 igr:min-w-0 igr:text-support igr:text-muted-foreground igr:max-sm:col-span-2">{description}</div> : null}
        </div>
    );
}

export function CardHeader({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('igr:flex igr:flex-col igr:gap-1 igr:p-4 igr:pb-2 igr:sm:p-5 igr:sm:pb-2', className)} {...props} />;
}

/** El título de la tarjeta va un nivel por debajo del de la página; dentro de una sección que ya tiene su `h2`, `as="h3"`. */
export function CardTitle({ as: Tag = 'h2', className, ...props }: HTMLAttributes<HTMLHeadingElement> & { as?: 'h1' | 'h2' | 'h3' }) {
    return <Tag className={cn('igr:text-heading igr:font-semibold igr:leading-snug igr:text-balance', className)} {...props} />;
}

export function CardDescription({ className, ...props }: HTMLAttributes<HTMLParagraphElement>) {
    return <p className={cn('igr:text-support igr:text-muted-foreground', className)} {...props} />;
}

export function CardContent({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('igr:p-4 igr:pt-2 igr:sm:p-5 igr:sm:pt-2', className)} {...props} />;
}

export function CardFooter({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:bg-muted/40 igr:px-4 igr:py-3 igr:sm:px-5', className)} {...props} />;
}
