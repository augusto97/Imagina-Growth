import { createContext, type ReactNode, useContext, useMemo } from 'react';
import { marksAcross, marksIn } from './fold';

/*
 * Lo que se busca, resaltado dentro de un mensaje (0.88.0). Cada burbuja dice sus palabras con `MarkArea`, solo si es un resultado: las demás
 * no se vuelven a pintar. El color sale de `mark` (`.igr-mark` en app.css), que se lee sobre cualquier burbuja, en claro y en oscuro.
 */

const NONE: readonly string[] = [];
const Words = createContext<readonly string[]>(NONE);

export function MarkArea({ words, children }: { words: readonly string[] | undefined; children: ReactNode }) {
    return <Words.Provider value={words ?? NONE}>{children}</Words.Provider>;
}

function pieces(text: string, marks: readonly [number, number][]): ReactNode {
    if (marks.length === 0) return text;
    const out: ReactNode[] = [];
    let last = 0;
    for (const [from, to] of marks) {
        if (from > last) out.push(text.slice(last, from));
        out.push(
            <mark key={from} className="igr-mark">
                {text.slice(from, to)}
            </mark>,
        );
        last = to;
    }
    if (last < text.length) out.push(text.slice(last));
    return out;
}

/** Un texto con lo que se busca resaltado. */
export function Marked({ text }: { text: string }) {
    const words = useContext(Words);
    return useMemo(() => pieces(text, marksIn(text, words)), [text, words]);
}

/** Un texto que va en pedazos (con negrita, con enlaces): cada pedazo, con lo suyo resaltado. */
export function useMarkedPieces(texts: readonly string[]): readonly ReactNode[] {
    const words = useContext(Words);
    if (words.length === 0) return texts;
    const marks = marksAcross(texts, words);
    return texts.map((text, i) => pieces(text, marks[i] ?? []));
}

/** ¿Tiene algo de lo que se busca? Para mostrar lo que normalmente va escondido. */
export function useHasMark(text: string | null | undefined): boolean {
    const words = useContext(Words);
    return useMemo(() => Boolean(text) && marksIn(text ?? '', words).length > 0, [text, words]);
}
