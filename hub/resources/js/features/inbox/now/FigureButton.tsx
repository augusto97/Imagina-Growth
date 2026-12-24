import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** Una cifra de «Ahora»: tocarla abre sus chats en la lista. En cero no hay nada que abrir y queda como texto. `label` dice de quién son. */
export function FigureButton({ children, label, late = false, empty = false, onClick }: { children: ReactNode; label: string; late?: boolean; empty?: boolean; onClick: () => void }) {
    if (empty) return <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums igr:sm:px-2">{children}</span>;
    return (
        <button
            type="button"
            onClick={onClick}
            aria-label={label}
            className={cn(
                // Con el dedo se toca un poco más alto de lo que se ve (40 px).
                'igr:relative igr:inline-flex igr:min-h-7 igr:items-center igr:gap-1 igr:rounded-md igr:px-2 igr:text-left igr:text-caption igr:font-medium igr:tabular-nums igr:transition-colors igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:after:absolute igr:pointer-coarse:after:inset-x-0 igr:pointer-coarse:after:-inset-y-1.5',
                late ? 'igr:bg-warning-soft igr:text-warning igr:hover:brightness-97' : 'igr:bg-secondary igr:text-secondary-foreground igr:hover:bg-accent',
            )}
        >
            {children}
        </button>
    );
}
