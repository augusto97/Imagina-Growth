import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

export type MarkSize = 'sm' | 'md' | 'lg';

/** El tamaño del dibujo dentro del mosaico. */
export const MARK_GLYPH: Record<MarkSize, string> = { sm: 'igr:size-4', md: 'igr:size-5', lg: 'igr:size-6' };

const BOX: Record<MarkSize, string> = { sm: 'igr:size-7 igr:rounded-md', md: 'igr:size-9 igr:rounded-lg', lg: 'igr:size-11 igr:rounded-xl' };

/** El mosaico de un logo (`BrandMark`, `ServiceMark`), del tamaño de `IconTile`: fondo de tarjeta, borde fino y el logo adentro. */
export function MarkTile({ size, className, children }: { size: MarkSize; className?: string; children: ReactNode }) {
    return (
        <span
            aria-hidden
            className={cn('igr:inline-flex igr:shrink-0 igr:items-center igr:justify-center igr:border igr:bg-card igr:shadow-xs igr:dark:bg-muted', BOX[size], className)}
        >
            {children}
        </span>
    );
}
