import { Fragment } from 'react';
import { cn } from '@/lib/cn';
import { segments } from './logic';

/** Lo que cada texto necesita para mostrarse con los datos del negocio: su valor de ahora y cómo se llama cada uno. */
export interface KitWords {
    values: Record<string, string>;
    labels: Record<string, string>;
}

/** Un texto del oficio con los datos puestos: el dato resaltado o, si falta, su nombre en un recuadro punteado. */
export function Filled({ text, words }: { text: string; words: KitWords }) {
    return segments(text, words.values, words.labels).map((s, i) =>
        s.blank === undefined ? (
            <Fragment key={i}>{s.text}</Fragment>
        ) : (
            <span
                key={i}
                className={cn(
                    'igr:rounded igr:box-decoration-clone igr:px-1',
                    s.filled ? 'igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:border igr:border-dashed igr:border-border-strong igr:text-muted-foreground',
                )}
            >
                {s.text}
            </span>
        ),
    );
}
