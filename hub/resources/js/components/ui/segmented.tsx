import type { LucideIcon } from 'lucide-react';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { useRadioGroup } from '@/hooks/useRadioGroup';
import { cn } from '@/lib/cn';
import { TOUCH_SEGMENT } from './touch';

export interface SegmentedOption<T extends string> {
    value: T;
    label: string;
    icon?: LucideIcon;
}

/**
 * Control segmentado (rediseño v2 §7): elige una sola opción entre 2 a 4 a la vista, como «Escritorio / Celular» de una
 * vista previa o el periodo de unas métricas. Es un grupo de radio (`useRadioGroup`): Tab entra a la opción elegida y las
 * flechas cambian de opción. `iconOnly` muestra solo el ícono (el nombre queda para el lector de pantalla y el tooltip nativo). En una
 * pantalla táctil la caja mide 40 px, como los botones y los campos de al lado, y si no cabe el borde que sigue se desvanece.
 */
export function SegmentedControl<T extends string>({
    value,
    onChange,
    options,
    label,
    size = 'md',
    iconOnly = false,
    className,
}: {
    value: T;
    onChange: (value: T) => void;
    options: readonly SegmentedOption<T>[];
    /** Nombre del grupo para el lector de pantalla («Vista previa en»). */
    label: string;
    size?: 'sm' | 'md';
    iconOnly?: boolean;
    className?: string;
}) {
    const radios = useRadioGroup({ value, options: options.map((o) => o.value), onChange });
    // Si no cabe, se desplaza también con la rueda del mouse o arrastrando (0.11.0).
    const { ref: scroller, fade } = useHorizontalScroll<HTMLDivElement>('[aria-checked="true"]');
    return (
        <div
            ref={scroller}
            {...radios.group}
            aria-label={label}
            className={cn('igr:inline-flex igr:max-w-full igr:items-center igr:gap-0.5 igr:overflow-x-auto igr:rounded-lg igr:bg-secondary igr:p-0.5 igr:scrollbar-none', fade, className)}
        >
            {options.map((option) => {
                const active = option.value === value;
                const Icon = option.icon;
                return (
                    <button
                        key={option.value}
                        {...radios.option(option.value)}
                        title={iconOnly ? option.label : undefined}
                        className={cn(
                            'igr:inline-flex igr:shrink-0 igr:items-center igr:justify-center igr:gap-1.5 igr:rounded-md igr:font-medium igr:whitespace-nowrap igr:transition-[color,background-color,box-shadow] igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                            TOUCH_SEGMENT,
                            size === 'sm' ? 'igr:h-7 igr:px-2.5 igr:text-caption' : 'igr:h-8 igr:px-3 igr:text-support',
                            iconOnly && (size === 'sm' ? 'igr:w-7 igr:px-0 igr:pointer-coarse:min-w-10' : 'igr:w-8 igr:px-0 igr:pointer-coarse:min-w-10'),
                            active ? 'igr:bg-card igr:text-foreground igr:shadow-sm' : 'igr:text-muted-foreground igr:hover:text-foreground',
                        )}
                    >
                        {Icon ? <Icon className="igr:size-4 igr:shrink-0" aria-hidden /> : null}
                        <span className={iconOnly ? 'igr:sr-only' : undefined}>{option.label}</span>
                    </button>
                );
            })}
        </div>
    );
}
