import { Slot } from '@radix-ui/react-slot';
import { cva, type VariantProps } from 'class-variance-authority';
import { LoaderCircle } from 'lucide-react';
import type { ComponentProps, MouseEvent } from 'react';
import { cn } from '@/lib/cn';
import { TOUCH_ICON, TOUCH_LINE, TOUCH_TALL } from './touch';

/**
 * Botones del sistema v5 (docs/diseno/rediseno-v5.md §4). Una sola acción principal por bloque (`default`); las demás en
 * `outline` o `ghost`. Los llenos (`default`, `brand`, `destructive`) llevan relieve (`raised`: un filo de luz arriba, un
 * brillo que baja y una sombra corta); `outline` es blanco con línea de pelo. `brand` es el degradado de marca para la
 * llamada a la acción de un bloqueo. Alto de 36 px (`md`), 32 px (`sm`) y 40 px (`lg`); en una pantalla táctil, 40 px todos
 * (0.84.0, `touch.ts`). Al presionar baja un píxel. `soft` (tinte de la marca, sin borde) es para la acción que se repite
 * en cada fila de una lista («Atender»): se distingue sin gritar como un botón lleno por fila.
 *
 * `loading` muestra que está trabajando: un círculo que gira toma el lugar del ícono (o va antes del texto) y el botón no
 * se puede tocar dos veces, ni con el mouse ni con Enter. No se desactiva (`disabled`): un botón desactivado suelta el foco y quien
 * guarda con el teclado volvía al comienzo de la página (0.84.0); lo dice con `aria-disabled`. Con `asChild` (un enlace) no hay
 * círculo: solo queda sin poder tocarse.
 */
export const buttonVariants = cva(
    'igr:inline-flex igr:items-center igr:justify-center igr:gap-1.5 igr:whitespace-nowrap igr:rounded-md igr:text-support igr:font-medium igr:transition-[color,background-color,border-color,box-shadow,opacity,transform] igr:duration-150 igr:select-none igr:active:translate-y-px igr:disabled:pointer-events-none igr:disabled:opacity-50 igr:aria-busy:cursor-default igr:aria-busy:opacity-80 igr:aria-busy:active:translate-y-0 igr:[&_svg]:size-4 igr:[&_svg]:shrink-0 igr:aria-busy:[&>svg:not([data-spinner])]:hidden',
    {
        variants: {
            variant: {
                default: 'igr:bg-primary igr:text-primary-foreground igr:raised igr:hover:bg-[color-mix(in_oklch,var(--primary)_90%,black)] igr:active:bg-[color-mix(in_oklch,var(--primary)_84%,black)] igr:dark:hover:bg-[color-mix(in_oklch,var(--primary)_90%,white)]',
                brand: 'igr:brand-gradient igr:text-primary-foreground igr:raised igr:hover:opacity-95 igr:active:opacity-90',
                secondary: 'igr:bg-secondary igr:text-secondary-foreground igr:hover:bg-accent',
                soft: 'igr:bg-brand-soft igr:text-brand-soft-foreground igr:hover:bg-[color-mix(in_oklch,var(--primary)_14%,var(--brand-soft))]',
                outline:
                    'igr:border igr:border-border-strong igr:bg-card igr:text-foreground igr:shadow-xs igr:hover:border-input igr:hover:bg-accent/50 igr:hover:text-accent-foreground igr:active:bg-accent',
                ghost: 'igr:text-foreground/90 igr:hover:bg-accent igr:hover:text-accent-foreground',
                destructive: 'igr:bg-destructive igr:text-destructive-foreground igr:raised igr:hover:bg-destructive/90',
                link: 'igr:text-primary igr:underline-offset-4 igr:hover:underline igr:px-0 igr:active:translate-y-0',
            },
            size: {
                sm: 'igr:h-8 igr:px-2.5',
                md: 'igr:h-9 igr:px-3.5',
                lg: 'igr:h-10 igr:px-4 igr:text-body',
                icon: 'igr:size-9',
            },
        },
        defaultVariants: { variant: 'default', size: 'md' },
    },
);

export interface ButtonProps extends ComponentProps<'button'>, VariantProps<typeof buttonVariants> {
    asChild?: boolean;
    loading?: boolean;
}

/**
 * 40 px para el dedo, aunque la pantalla lo haya pedido más chico; uno metido en un renglón (`h-auto` y sin relleno) no lo separa. El
 * ancho mínimo es solo del que lleva un ícono (`size="icon"` o un `igr:size-*`): puesto en uno con texto, al lado de un párrafo
 * largo se encogía a 40 px y su texto se salía.
 */
function touchClass(size: ButtonProps['size'], className = ''): string {
    if (/\bigr:h-auto\b/.test(className) && !/\bigr:min-h-/.test(className)) return TOUCH_LINE;
    return size === 'icon' || /(^|\s)igr:size-/.test(className) ? TOUCH_ICON : TOUCH_TALL;
}

/** Mientras trabaja no hace nada: ni la acción, ni enviar el formulario, ni abrir el enlace, ni lo que escuche más arriba. */
function ignore(e: MouseEvent) {
    e.preventDefault();
    e.stopPropagation();
}

export function Button({ className, variant, size, asChild = false, loading = false, disabled, children, onClick, ...props }: ButtonProps) {
    const Comp = asChild ? Slot : 'button';
    const busy = loading && !disabled;
    return (
        <Comp className={cn(buttonVariants({ variant, size }), touchClass(size, className), className)} disabled={disabled} aria-disabled={busy || undefined} aria-busy={loading || undefined} onClick={busy ? ignore : onClick} {...props}>
            {asChild ? (
                children
            ) : (
                <>
                    {loading ? <LoaderCircle data-spinner className="igr:animate-spin" aria-hidden /> : null}
                    {children}
                </>
            )}
        </Comp>
    );
}
