import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { KIND_STYLE, dateParts, type MomentKind } from './kinds';

/** La ficha de una fecha: el día grande y el mes, con el color de la clase de fecha (ofertas, celebraciones…). */
export function DateBadge({ ymd, kind, size = 'md', className }: { ymd: string; kind: MomentKind; size?: 'sm' | 'md'; className?: string }) {
    const { workspace } = useWorkspace();
    const p = dateParts(ymd, workspace.locale);
    const style = KIND_STYLE[kind];
    return (
        <span
            aria-hidden
            className={cn(
                'igr:flex igr:shrink-0 igr:flex-col igr:items-center igr:justify-center igr:rounded-lg igr:ring-1 igr:ring-inset',
                style.soft,
                style.ring,
                size === 'sm' ? 'igr:size-10' : 'igr:size-12',
                className,
            )}
        >
            <span className={cn('igr:text-[10px] igr:leading-none igr:font-semibold igr:tracking-wide igr:uppercase', style.text)}>{p.month}</span>
            <span className={cn('igr:font-semibold igr:leading-none igr:tabular-nums igr:text-foreground', size === 'sm' ? 'igr:mt-0.5 igr:text-base' : 'igr:mt-1 igr:text-lg')}>{p.day}</span>
        </span>
    );
}
