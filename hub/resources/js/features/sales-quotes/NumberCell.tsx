import { type ComponentProps, useState } from 'react';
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
    return (
        <Input
            {...props}
            type="text"
            inputMode="decimal"
            autoComplete="off"
            enterKeyHint={props.enterKeyHint ?? 'next'}
            className={cn('igr:text-right igr:tabular-nums', className)}
            value={text ?? (isNumber(value) ? show(value) : value)}
            onFocus={(e) => {
                const field = e.currentTarget;
                const now = isNumber(value) ? edit(value) : value;
                setText(now);
                // Si ya se alcanzó a escribir algo, no se elige: la tecla que sigue lo borraría.
                requestAnimationFrame(() => (document.activeElement === field && field.value === now ? field.select() : undefined));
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
