import * as TabsPrimitive from '@radix-ui/react-tabs';
import type { ComponentProps, ReactNode } from 'react';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { cn } from '@/lib/cn';
import { ScrollArrows } from './hscroll';

export const Tabs = TabsPrimitive.Root;

/*
 * Pestañas en una sola línea que se desplaza de lado cuando no caben, sin barra de desplazamiento visible y con la
 * pestaña activa a la vista al llegar y al elegir otra. Con mouse, también con la rueda, arrastrando o con las flechas de los
 * lados (0.11.0, `useHorizontalScroll`); con el dedo, el borde que sigue se desvanece (0.84.0). La línea de abajo es una
 * sombra interior: un borde se recortaría al desplazar.
 */
const LIST = 'igr:flex igr:w-full igr:items-center igr:gap-1 igr:overflow-x-auto igr:shadow-[inset_0_-1px_0_var(--border)] igr:scrollbar-none';

/*
 * Una pestaña. El anillo de foco va por dentro (0.59.0): la lista se desplaza de lado y recortaba el anillo de siempre
 * (2 px por fuera) arriba y abajo; ahora se ve entero, con las esquinas de arriba redondeadas como la pestaña.
 */
const TAB =
    'igr:shrink-0 igr:rounded-t-md igr:border-b-2 igr:border-transparent igr:px-3 igr:py-2 igr:text-support igr:font-medium igr:whitespace-nowrap igr:text-muted-foreground igr:transition-colors igr:hover:text-foreground igr:focus-visible:-outline-offset-2 igr:pointer-coarse:min-h-10';

export function TabsList({ className, ...props }: ComponentProps<typeof TabsPrimitive.List>) {
    const { ref, start, end, scrollByPage, fade } = useHorizontalScroll<HTMLDivElement>('[role="tab"][data-state="active"]');
    return (
        <div className="igr:relative igr:min-w-0">
            <TabsPrimitive.List ref={ref} className={cn(LIST, fade, className)} {...props} />
            <ScrollArrows start={start} end={end} onScroll={scrollByPage} />
        </div>
    );
}

export function TabsTrigger({ className, ...props }: ComponentProps<typeof TabsPrimitive.Trigger>) {
    return <TabsPrimitive.Trigger className={cn(TAB, 'igr:data-[state=active]:border-primary igr:data-[state=active]:text-foreground', className)} {...props} />;
}

export function TabsContent({ className, ...props }: ComponentProps<typeof TabsPrimitive.Content>) {
    return <TabsPrimitive.Content className={cn('igr:rounded-md igr:pt-5 igr:focus-visible:outline-offset-6', className)} {...props} />;
}

export interface FilterTab<T extends string> {
    value: T;
    label: ReactNode;
    /** Cuántas hay, en gris al lado del nombre. */
    count?: ReactNode;
}

/**
 * La misma fila cuando filtra una lista en vez de cambiar de panel (0.84.0): son botones que se marcan (`aria-pressed`), no
 * pestañas. Unas pestañas sin su `TabsContent` le prometen a un lector de pantalla un panel que no existe.
 */
export function FilterTabs<T extends string>({
    value,
    onChange,
    options,
    label,
    className,
}: {
    value: T;
    onChange: (value: T) => void;
    options: readonly FilterTab<T>[];
    /** Qué filtra, para el lector de pantalla («Estado»). */
    label: string;
    className?: string;
}) {
    const { ref, start, end, scrollByPage, fade } = useHorizontalScroll<HTMLDivElement>('[aria-pressed="true"]');
    return (
        <div className={cn('igr:relative igr:min-w-0', className)}>
            <div ref={ref} role="group" aria-label={label} className={cn(LIST, fade)}>
                {options.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        aria-pressed={option.value === value}
                        onClick={() => onChange(option.value)}
                        className={cn(TAB, 'igr:aria-pressed:border-primary igr:aria-pressed:text-foreground')}
                    >
                        {option.label}
                        {option.count != null ? <span className="igr:ml-1.5 igr:text-muted-foreground igr:tabular-nums">{option.count}</span> : null}
                    </button>
                ))}
            </div>
            <ScrollArrows start={start} end={end} onScroll={scrollByPage} />
        </div>
    );
}
