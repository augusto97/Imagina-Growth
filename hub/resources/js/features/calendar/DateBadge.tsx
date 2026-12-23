import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { dateParts } from './kinds';

/** La ficha de una fecha: el día grande y el mes. Neutra (0.84.0): el color se guarda para lo que hay que hacer ahora. */
export function DateBadge({ ymd, className }: { ymd: string; className?: string }) {
    const { workspace } = useWorkspace();
    const p = dateParts(ymd, workspace.locale);
    return (
        <span aria-hidden className={cn('igr:flex igr:size-12 igr:shrink-0 igr:flex-col igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted', className)}>
            <span className="igr:text-caption igr:leading-none igr:font-medium igr:text-muted-foreground igr:uppercase">{p.month}</span>
            <span className="igr:mt-1 igr:text-lg igr:leading-none igr:font-semibold igr:tabular-nums igr:text-foreground">{p.day}</span>
        </span>
    );
}
