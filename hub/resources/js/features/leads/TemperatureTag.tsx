import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';
import type { Temperature } from './types';

const LEVEL: Record<Temperature, number> = { cold: 1, warm: 2, hot: 3 };

/**
 * Qué tan interesado está un lead (v5): tres barras de nivel y su palabra. Va en las tarjetas del embudo, las tablas y los
 * perfiles, donde se repite en cada fila, así que no lleva caja; solo «Caliente» lleva color, porque es a quien hay que
 * atender primero. El rojo queda para lo que falló.
 */
export function TemperatureTag({ value, title, className, children }: { value: Temperature; title?: string; className?: string; children: ReactNode }) {
    const level = LEVEL[value];
    return (
        <span
            data-temperature={value}
            title={title}
            className={cn('igr:inline-flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:whitespace-nowrap', value === 'hot' ? 'igr:text-foreground' : 'igr:text-muted-foreground', className)}
        >
            <svg viewBox="0 0 12 12" fill="currentColor" className={cn('igr:size-3 igr:shrink-0', value === 'hot' ? 'igr:text-warning-icon' : 'igr:text-muted-foreground')} aria-hidden>
                <rect x="0" y="7" width="3" height="5" rx="1" />
                <rect x="4.5" y="3.5" width="3" height="8.5" rx="1" opacity={level >= 2 ? 1 : 0.28} />
                <rect x="9" y="0" width="3" height="12" rx="1" opacity={level >= 3 ? 1 : 0.28} />
            </svg>
            {children}
        </span>
    );
}
