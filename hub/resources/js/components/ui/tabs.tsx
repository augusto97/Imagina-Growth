import * as TabsPrimitive from '@radix-ui/react-tabs';
import { useLayoutEffect, type ComponentProps } from 'react';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { cn } from '@/lib/cn';
import { ScrollArrows } from './hscroll';

export const Tabs = TabsPrimitive.Root;

/**
 * Pestañas en una sola línea que se desplaza de lado cuando no caben, sin barra de desplazamiento visible y con la
 * pestaña activa siempre a la vista. Con mouse, también con la rueda, arrastrando o con las flechas de los lados
 * (0.11.0, `useHorizontalScroll`). La línea de abajo es una sombra interior: un borde se recortaría al desplazar.
 */
export function TabsList({ className, ...props }: ComponentProps<typeof TabsPrimitive.List>) {
    const { ref, start, end, scrollByPage, reveal } = useHorizontalScroll<HTMLDivElement>();
    useLayoutEffect(() => reveal('[role="tab"][data-state="active"]'));
    return (
        <div className="igr:relative igr:min-w-0">
            <TabsPrimitive.List
                ref={ref}
                className={cn('igr:flex igr:w-full igr:items-center igr:gap-1 igr:overflow-x-auto igr:shadow-[inset_0_-1px_0_var(--border)] igr:scrollbar-none', className)}
                {...props}
            />
            <ScrollArrows start={start} end={end} onScroll={scrollByPage} />
        </div>
    );
}

/**
 * Una pestaña. El anillo de foco va por dentro (0.59.0): la lista se desplaza de lado y recortaba el anillo de siempre
 * (2 px por fuera) arriba y abajo; ahora se ve entero, con las esquinas de arriba redondeadas como la pestaña.
 */
export function TabsTrigger({ className, ...props }: ComponentProps<typeof TabsPrimitive.Trigger>) {
    return (
        <TabsPrimitive.Trigger
            className={cn(
                'igr:-mb-px igr:shrink-0 igr:whitespace-nowrap igr:rounded-t-md igr:border-b-2 igr:border-transparent igr:px-3 igr:py-2 igr:text-[13px] igr:font-medium igr:text-muted-foreground igr:transition-colors igr:hover:text-foreground igr:focus-visible:-outline-offset-2 igr:data-[state=active]:border-primary igr:data-[state=active]:text-foreground',
                className,
            )}
            {...props}
        />
    );
}

export function TabsContent({ className, ...props }: ComponentProps<typeof TabsPrimitive.Content>) {
    return <TabsPrimitive.Content className={cn('igr:pt-5 igr:focus-visible:outline-none', className)} {...props} />;
}
