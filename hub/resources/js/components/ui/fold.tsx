import { ChevronDown, type LucideIcon } from 'lucide-react';
import type { ReactNode, Ref } from 'react';
import { cn } from '@/lib/cn';
import { CARD_ROW, CARD_ROW_LINK } from './card';

/*
 * Lo que casi nunca se necesita, plegado detrás de su nombre (0.84.0). Es un `details`: funciona con el teclado y, al buscar un texto en
 * la página, el navegador lo abre solo; la flecha es la del sistema y no el triángulo del navegador. Tres formas, según dónde va:
 * `Fold` (una fila de borde a borde de su tarjeta), `BoxFold` (su propia caja, dentro de un formulario) e `InlineFold` (un renglón suelto).
 */

const SUMMARY = 'igr:cursor-pointer igr:list-none igr:text-support igr:[&::-webkit-details-marker]:hidden';

/**
 * Una fila que se abre: va de borde a borde de su tarjeta (que lleva `overflow-hidden`). `hint` dice qué hay adentro cuando el nombre no
 * basta, y `onOpen` avisa al abrirla (para leer de nuevo lo que muestra).
 */
export function Fold({ label, hint, defaultOpen = false, onOpen, children, className }: { label: ReactNode; hint?: ReactNode; defaultOpen?: boolean; onOpen?: () => void; children: ReactNode; className?: string }) {
    return (
        <details open={defaultOpen} onToggle={onOpen ? (e) => (e.currentTarget.open ? onOpen() : undefined) : undefined} className={cn('igr:group/fold', className)}>
            <summary className={cn(CARD_ROW, CARD_ROW_LINK, SUMMARY, 'igr:min-h-11 igr:font-medium igr:text-foreground')}>
                <span className="igr:min-w-0 igr:flex-1">
                    {label}
                    {hint ? <span className="igr:block igr:font-normal igr:text-muted-foreground">{hint}</span> : null}
                </span>
                <ChevronDown className="igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform igr:group-open/fold:rotate-180" aria-hidden />
            </summary>
            {children}
        </details>
    );
}

/** Lo opcional de un formulario o una guía, en su propia caja: el nombre con la flecha al final y, al abrirla, su contenido con aire. */
export function BoxFold({
    label,
    hint,
    icon: Icon,
    aside,
    defaultOpen = false,
    ref,
    children,
    className,
    bodyClassName,
}: {
    label: ReactNode;
    hint?: ReactNode;
    icon?: LucideIcon;
    /** Lo que se ve sin abrirla, al lado del nombre (el resultado, cuántas cosas hay). */
    aside?: ReactNode;
    defaultOpen?: boolean;
    ref?: Ref<HTMLDetailsElement>;
    children: ReactNode;
    className?: string;
    bodyClassName?: string;
}) {
    return (
        <details ref={ref} open={defaultOpen} className={cn('igr:group/box igr:min-w-0 igr:rounded-xl igr:border igr:bg-muted/30', className)}>
            <summary
                className={cn(
                    SUMMARY,
                    'igr:flex igr:min-h-11 igr:items-center igr:gap-3 igr:rounded-xl igr:px-3 igr:py-2.5 igr:font-medium igr:text-foreground igr:focus-visible:ring-3 igr:focus-visible:ring-ring/25 igr:focus-visible:outline-none',
                )}
            >
                {Icon ? <Icon className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden /> : null}
                <span className="igr:min-w-0 igr:flex-1 igr:break-words">
                    {label}
                    {hint ? <span className="igr:block igr:text-caption igr:font-normal igr:text-muted-foreground">{hint}</span> : null}
                </span>
                {aside}
                <ChevronDown className="igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform igr:group-open/box:rotate-180" aria-hidden />
            </summary>
            <div className={cn('igr:border-t igr:p-3', bodyClassName)}>{children}</div>
        </details>
    );
}

/** Un detalle corto dentro de un aviso o una tarjeta (el mensaje técnico, lo que hay que revisar): su nombre con la flecha y, al abrirlo, lo demás. */
export function InlineFold({ id, label, defaultOpen = false, onOpen, children, className }: { id?: string; label: ReactNode; defaultOpen?: boolean; onOpen?: () => void; children: ReactNode; className?: string }) {
    return (
        <details id={id} open={defaultOpen} onToggle={onOpen ? (e) => (e.currentTarget.open ? onOpen() : undefined) : undefined} className={cn('igr:group/inline igr:text-support', className)}>
            <summary className="igr:inline-flex igr:min-h-6 igr:cursor-pointer igr:list-none igr:items-center igr:gap-1.5 igr:rounded igr:pointer-coarse:min-h-10 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:[&::-webkit-details-marker]:hidden">
                {label}
                <ChevronDown className="igr:size-3.5 igr:shrink-0 igr:transition-transform igr:group-open/inline:rotate-180" aria-hidden />
            </summary>
            {children}
        </details>
    );
}
