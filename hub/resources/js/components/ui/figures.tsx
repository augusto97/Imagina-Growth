import type { ReactNode } from 'react';
import { Link } from 'react-router';
import { cn } from '@/lib/cn';
import { HelpTip } from './help-tip';

/**
 * Franja de cifras (v5, docs/diseno/rediseno-v5.md §5): de dos a seis cifras de lo mismo en una sola pieza, separadas por
 * la línea de pelo. Reemplaza las cajitas con borde dentro de una tarjeta. Las celdas se reparten el ancho y la última
 * fila siempre queda llena, sin huecos grises.
 *
 * - Suelta dentro de una tarjeta con su aire: lleva su línea y sus esquinas.
 * - `bleed`: de borde a borde de la tarjeta (que lleva `overflow-hidden`), con la línea solo arriba y las cifras alineadas con su título.
 */
export function FigureStrip({ children, label, bleed = false, className }: { children: ReactNode; label?: string; bleed?: boolean; className?: string }) {
    return (
        <dl aria-label={label} className={cn('igr:flex igr:flex-wrap igr:gap-px igr:bg-border', bleed ? 'igr:border-t igr:sm:[&>div]:px-5' : 'igr:overflow-hidden igr:rounded-lg igr:border', className)}>
            {children}
        </dl>
    );
}

/**
 * Una cifra de la franja: el nombre arriba, la cifra y, si ayuda, una línea de apoyo. `tone` solo cuando la cifra pide algo.
 * Con `to`, toda la celda lleva a la lista de donde sale la cifra; `size="lg"` para la franja que encabeza una pantalla.
 */
export function FigureItem({
    label,
    value,
    hint,
    help,
    tone,
    to,
    size = 'md',
    className,
}: {
    label: ReactNode;
    value: ReactNode;
    hint?: ReactNode;
    help?: ReactNode;
    tone?: 'success' | 'warning' | 'destructive';
    to?: string;
    size?: 'md' | 'lg';
    className?: string;
}) {
    return (
        <div
            className={cn(
                'igr:flex igr:min-w-0 igr:flex-[1_1_8.5rem] igr:flex-col igr:bg-card igr:px-4 igr:py-3',
                size === 'lg' && 'igr:sm:px-5 igr:sm:py-4',
                to && 'igr:relative igr:transition-colors igr:hover:bg-accent/60',
                className,
            )}
        >
            <dt className="igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                <span className="igr:min-w-0">{label}</span>
                {help ? <HelpTip content={help} label={typeof label === 'string' ? label : undefined} className={to ? 'igr:z-10' : undefined} /> : null}
            </dt>
            <dd
                className={cn(
                    'igr:mt-0.5 igr:font-semibold igr:break-words igr:tabular-nums',
                    size === 'lg' ? 'igr:text-[22px]/8 igr:tracking-[-0.02em]' : 'igr:text-section',
                    tone === 'success' && 'igr:text-success',
                    tone === 'warning' && 'igr:text-warning',
                    tone === 'destructive' && 'igr:text-destructive',
                )}
            >
                {to ? (
                    // El enlace es la cifra, pero se toca en toda la celda.
                    <Link
                        to={to}
                        aria-label={typeof label === 'string' && (typeof value === 'string' || typeof value === 'number') ? `${label}: ${value}` : undefined}
                        className="igr:after:absolute igr:after:inset-0 igr:focus-visible:outline-none igr:focus-visible:after:ring-2 igr:focus-visible:after:ring-ring igr:focus-visible:after:ring-inset"
                    >
                        {value}
                    </Link>
                ) : (
                    value
                )}
            </dd>
            {hint ? <dd className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{hint}</dd> : null}
        </div>
    );
}
