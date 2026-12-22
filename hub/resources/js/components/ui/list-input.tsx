import { type ComponentProps, useState } from 'react';
import { Input } from './input';

const parse = (text: string): string[] =>
    text
        .split(',')
        .map((x) => x.trim())
        .filter((x) => x !== '');

type Props = Omit<ComponentProps<typeof Input>, 'value' | 'onChange' | 'type'> & {
    value: string[];
    onValueChange: (value: string[]) => void;
};

/**
 * Una lista escrita con comas (etiquetas, correos). Lo escrito se conserva mientras se escribe y solo se ordena al salir
 * del campo (0.78.0): limpiarlo en cada tecla borraba la coma y el espacio, y no se podían poner dos.
 */
export function ListInput({ value, onValueChange, onBlur, ...props }: Props) {
    const [text, setText] = useState(() => value.join(', '));
    // Si la lista cambió por fuera (deshacer), manda la lista.
    const [seen, setSeen] = useState(value);
    if (seen !== value) {
        setSeen(value);
        if (parse(text).join('\n') !== value.join('\n')) setText(value.join(', '));
    }
    return (
        <Input
            {...props}
            value={text}
            onChange={(e) => {
                setText(e.target.value);
                onValueChange(parse(e.target.value));
            }}
            onBlur={(e) => {
                setText(parse(text).join(', '));
                onBlur?.(e);
            }}
        />
    );
}
