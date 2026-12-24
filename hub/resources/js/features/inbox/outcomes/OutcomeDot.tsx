import { COLOR_DOT } from '@/features/boards/logic';
import type { BoardColor } from '@/features/boards/types';
import { cn } from '@/lib/cn';

/** El color de un resultado, siempre al lado de su nombre. `boxed`: ocupa lo mismo que el ícono de las demás opciones de un menú. */
export function OutcomeDot({ color, boxed = false, className }: { color: BoardColor; boxed?: boolean; className?: string }) {
    const dot = <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', COLOR_DOT[color], className)} />;
    return boxed ? <span className="igr:flex igr:size-4 igr:shrink-0 igr:items-center igr:justify-center">{dot}</span> : dot;
}
