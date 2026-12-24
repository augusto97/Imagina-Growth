import { type ComponentProps, useLayoutEffect, useRef, useState } from 'react';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/cn';
import { isNumber } from './numbers';

type Props = Omit<ComponentProps<'input'>, 'value' | 'onChange' | 'type'> & {
    /** El número ya leído («2.5») o, si no se entendió, lo que se escribió. */
    value: string;
    /** Lo que se escribe, tal cual: lo lee quien lo recibe. */
    onText: (raw: string) => void;
    /** Cómo se ve al salir («1.250.000»). */
    show: (value: string) => string;
    /** Y para corregirlo («1250000»). */
    edit?: (value: string) => string;
};

/**
 * Un número de un renglón (0.92.0). Al llegar queda todo elegido y sin puntos de mil, para escribir encima; al salir vuelve su formato. Lo que
 * no se entiende se queda como se escribió, con su error, y nunca se convierte en otra cifra.
 */
export function NumberCell({ value, onText, show, edit = show, className, onFocus, onBlur, ...props }: Props) {
    const [text, setText] = useState<string | null>(null);
    const field = useRef<HTMLInputElement>(null);
    // Llegar con el teclado lo deja elegido en el mismo instante: lo que se escribe enseguida reemplaza el «1», no lo vuelve «112».
    const here = text !== null;
    useLayoutEffect(() => {
        if (here) field.current?.select();
    }, [here]);
    return (
        <Input
            {...props}
            ref={field}
            type="text"
            inputMode="decimal"
            autoComplete="off"
            enterKeyHint={props.enterKeyHint ?? 'next'}
            className={cn('igr:text-right igr:tabular-nums', className)}
            value={text ?? (isNumber(value) ? show(value) : value)}
            onFocus={(e) => {
                const now = isNumber(value) ? edit(value) : value;
                setText(now);
                // Con el mouse o el dedo, el toque pone el cursor después. Si ya se alcanzó a escribir algo no se elige: la tecla que sigue lo borraría.
                requestAnimationFrame(() => (document.activeElement === field.current && field.current?.value === now ? field.current.select() : undefined));
                onFocus?.(e);
            }}
            onChange={(e) => {
                setText(e.target.value);
                onText(e.target.value);
            }}
            onBlur={(e) => {
                setText(null);
                onBlur?.(e);
            }}
        />
    );
}
