import type { HTMLAttributes } from 'react';
import { cn } from '@/lib/cn';

/** Una tecla («⌘K», «F8»). */
export function Kbd({ className, ...props }: HTMLAttributes<HTMLElement>) {
    return (
        <kbd
            className={cn(
                'igr:inline-flex igr:h-5 igr:min-w-5 igr:items-center igr:justify-center igr:rounded-[5px] igr:bg-muted igr:px-1.5 igr:font-sans igr:text-caption igr:font-medium igr:text-muted-foreground igr:shadow-[inset_0_0_0_1px_var(--border)]',
                className,
            )}
            {...props}
        />
    );
}
