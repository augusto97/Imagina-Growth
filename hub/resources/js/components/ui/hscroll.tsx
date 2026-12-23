import { ChevronLeft, ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { cn } from '@/lib/cn';

/**
 * Las flechas de una fila que se desplaza de lado (0.11.0): aparecen a la izquierda o a la derecha solo si hay algo
 * escondido de ese lado y solo con mouse (en una pantalla táctil sobra: se desliza con el dedo). Van fuera del orden del
 * teclado (al enfocar un elemento, el navegador lo trae a la vista) y el contenedor debe ser `relative`.
 */
export function ScrollArrows({ start, end, onScroll, className }: { start: boolean; end: boolean; onScroll: (direction: -1 | 1) => void; className?: string }) {
    const { t } = useTranslation();
    const arrow = (direction: -1 | 1, visible: boolean) =>
        visible ? (
            <button
                type="button"
                tabIndex={-1}
                aria-hidden
                title={t(direction < 0 ? 'ui.hscroll.left' : 'ui.hscroll.right')}
                onClick={() => onScroll(direction)}
                className={cn(
                    'igr:absolute igr:top-1/2 igr:z-10 igr:flex igr:size-7 igr:-translate-y-1/2 igr:items-center igr:justify-center igr:rounded-full igr:border igr:bg-card igr:text-foreground igr:shadow-sm igr:transition-colors igr:hover:bg-accent igr:pointer-coarse:hidden',
                    direction < 0 ? 'igr:left-0' : 'igr:right-0',
                    className,
                )}
            >
                {direction < 0 ? <ChevronLeft className="igr:size-4" /> : <ChevronRight className="igr:size-4" />}
            </button>
        ) : null;
    return (
        <>
            {arrow(-1, start)}
            {arrow(1, end)}
        </>
    );
}

/**
 * Una fila que se desplaza de lado y también se mueve con el mouse: rueda, arrastre y flechas (`useHorizontalScroll`). Si hay
 * una sola elegida (la página actual o un filtro marcado), se ve con sus vecinas al llegar y al elegir otra.
 * `className` va a la fila que se desplaza (su `role`, `aria-label` y demás atributos también); `wrapperClassName`, al
 * contenedor.
 */
export function HScroll({
    children,
    className,
    wrapperClassName,
    ...props
}: { children: ReactNode; className?: string; wrapperClassName?: string } & Omit<React.HTMLAttributes<HTMLDivElement>, 'className' | 'children'>) {
    const { ref, start, end, scrollByPage, fade } = useHorizontalScroll<HTMLDivElement>('[aria-current="page"], [aria-pressed="true"]');
    return (
        <div className={cn('igr:relative igr:min-w-0', wrapperClassName)}>
            <div ref={ref} className={cn('igr:overflow-x-auto igr:scrollbar-none', fade, className)} {...props}>
                {children}
            </div>
            <ScrollArrows start={start} end={end} onScroll={scrollByPage} />
        </div>
    );
}
