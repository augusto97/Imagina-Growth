import type { ComponentProps, InputHTMLAttributes, SelectHTMLAttributes, TextareaHTMLAttributes } from 'react';
import { cn } from '@/lib/cn';
import { TOUCH_TALL } from './touch';

/**
 * Campos del sistema v5: fondo de tarjeta, borde claro (1,7:1), una sombra corta y 10 px de radio; al pasar el mouse el
 * borde se marca (`input-strong`, 3:1) y al enfocarlo toma el color de la marca con un halo. Texto de
 * 14 px (16 px en el celular, para que el iPhone no acerque la pantalla) y 36 px de alto, igual que los botones `md` (40 px en
 * una pantalla táctil, como ellos).
 * En error, `aria-invalid` pinta el borde y el halo de rojo. Exportado para los pocos controles nativos que no pasan
 * por estos componentes (un `<select multiple>`).
 */
export const fieldClass =
    'igr:flex igr:w-full igr:min-w-0 igr:rounded-md igr:border igr:border-input igr:bg-card igr:px-3 igr:text-body igr:text-foreground igr:shadow-xs igr:transition-[border-color,box-shadow,background-color] igr:duration-150 igr:placeholder:text-muted-foreground/85 igr:hover:border-input-strong igr:focus-visible:outline-none igr:focus-visible:border-ring igr:focus-visible:ring-4 igr:focus-visible:ring-ring/18 igr:disabled:cursor-not-allowed igr:disabled:bg-muted igr:disabled:text-muted-foreground igr:disabled:hover:border-input igr:aria-invalid:border-destructive igr:aria-invalid:ring-destructive/15 igr:max-sm:text-base';

export function Input({ className, ...props }: ComponentProps<'input'>) {
    return <input className={cn(fieldClass, 'igr:h-9', TOUCH_TALL, className)} {...props} />;
}

export function Textarea({ className, ...props }: TextareaHTMLAttributes<HTMLTextAreaElement>) {
    return <textarea className={cn(fieldClass, 'igr:min-h-20 igr:py-2 igr:leading-relaxed', className)} {...props} />;
}

/**
 * Casilla de selección (listas con acciones masivas, opciones de un formulario): 16 px, borde redondeado y relleno de la
 * marca con la palomita al marcarla (el estilo vive en app.css para que también lo tengan las casillas nativas sueltas).
 * `indeterminate` marca «algunas» (la casilla de «elegir todas» con una parte elegida). Siempre con un nombre: un
 * `<label>` alrededor o `aria-label`. Con el dedo se toca en 40 px a la redonda, sin verse más grande.
 */
export function Checkbox({ className, indeterminate = false, ...props }: Omit<InputHTMLAttributes<HTMLInputElement>, 'type'> & { indeterminate?: boolean }) {
    return (
        <input
            type="checkbox"
            ref={(el) => {
                if (el) {
                    el.indeterminate = indeterminate;
                }
            }}
            aria-checked={indeterminate ? 'mixed' : undefined}
            className={cn(
                'igr:relative igr:size-4 igr:shrink-0 igr:disabled:cursor-not-allowed igr:disabled:opacity-50 igr:pointer-coarse:after:absolute igr:pointer-coarse:after:-inset-[13px]',
                className,
            )}
            {...props}
        />
    );
}

/**
 * Lista desplegable nativa (accesible y cómoda en el celular) con el aspecto de los campos: sin la flecha del sistema y
 * con un chevrón propio (`select-chevron` en app.css) que cambia con el tema.
 */
export function Select({ className, children, ...props }: SelectHTMLAttributes<HTMLSelectElement>) {
    return (
        <select className={cn(fieldClass, 'igr:select-chevron igr:h-9 igr:cursor-pointer igr:pr-9 igr:disabled:cursor-not-allowed', TOUCH_TALL, className)} {...props}>
            {children}
        </select>
    );
}
