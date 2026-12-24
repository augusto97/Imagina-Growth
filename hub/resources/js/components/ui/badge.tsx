import { cva, type VariantProps } from 'class-variance-authority';
import type { HTMLAttributes } from 'react';
import { cn } from '@/lib/cn';

/**
 * Insignias de estado (v5): una etiqueta de esquinas cortas, no una pastilla, para que no se confunda con los filtros que
 * sí se tocan (`Chip`). Fondo propio de cada estado (`*-soft`) con su línea; el texto cumple AA sobre él (app.css). Nunca el
 * color solo: lleva texto.
 */
const badgeVariants = cva(
    'igr:inline-flex igr:items-center igr:gap-1 igr:rounded-[calc(var(--radius)/2)] igr:border igr:px-1.5 igr:py-px igr:text-caption igr:leading-[18px] igr:font-medium igr:whitespace-nowrap igr:[&_svg]:shrink-0',
    {
        variants: {
            variant: {
                default: 'igr:border-transparent igr:bg-brand-soft igr:text-brand-soft-foreground',
                brand: 'igr:border-primary/20 igr:bg-brand-soft igr:text-brand-soft-foreground',
                secondary: 'igr:border-transparent igr:bg-secondary igr:text-secondary-foreground',
                outline: 'igr:bg-card igr:text-muted-foreground',
                success: 'igr:border-success-line igr:bg-success-soft igr:text-success',
                warning: 'igr:border-warning-line igr:bg-warning-soft igr:text-warning',
                destructive: 'igr:border-destructive-line igr:bg-destructive-soft igr:text-destructive',
                info: 'igr:border-info-line igr:bg-info-soft igr:text-info',
            },
        },
        defaultVariants: { variant: 'default' },
    },
);

export interface BadgeProps extends HTMLAttributes<HTMLSpanElement>, VariantProps<typeof badgeVariants> {}

export function Badge({ className, variant, ...props }: BadgeProps) {
    return <span className={cn(badgeVariants({ variant }), className)} {...props} />;
}

/** Punto de estado con un halo tenue del mismo color. Decorativo: el texto de al lado dice el estado. */
export function StatusDot({ tone }: { tone: 'success' | 'warning' | 'destructive' | 'muted' | 'info' | 'brand' }) {
    const color = {
        success: 'igr:bg-success-icon igr:ring-success-icon/20',
        warning: 'igr:bg-warning-icon igr:ring-warning-icon/20',
        destructive: 'igr:bg-destructive-icon igr:ring-destructive-icon/20',
        info: 'igr:bg-info-icon igr:ring-info-icon/20',
        brand: 'igr:bg-primary igr:ring-primary/20',
        muted: 'igr:bg-muted-foreground/60 igr:ring-muted-foreground/15',
    }[tone];
    return <span aria-hidden className={cn('igr:inline-block igr:size-1.5 igr:shrink-0 igr:rounded-full igr:ring-3', color)} />;
}
