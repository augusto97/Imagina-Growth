import { useCallback, useEffect, useRef } from 'react';
import { holdUnsaved, letGo, type Unsaved } from '@/lib/unsaved';

/**
 * Una pantalla con algo escrito pregunta antes de botarlo (0.84.0): al ir a otra desde el menú, con «Atrás» o al cerrar la pestaña.
 * Se pone una línea junto a `dirty`; la pregunta («Guardar y salir», «Salir sin guardar», «Seguir editando») la muestra `UnsavedHost`.
 *
 * - `save`: la misma función del botón «Guardar». Puede usar `mutate()`: se espera a que termine y, si falla o falta corregir algo,
 *   la persona se queda. Sin ella (algo impide guardar) la pregunta no la ofrece.
 * - `within`: si el formulario vive en una pestaña de la dirección (`['tab']`), cambiarla también pregunta.
 *
 * Si la pantalla navega por su cuenta después de guardar o de borrar, antes llama a `dropUnsaved()` (`lib/unsaved.ts`). Una hoja que se
 * abre encima de otra pantalla usa lo que devuelve este hook, que suelta solo lo suyo.
 */
export function useUnsaved(dirty: boolean, save?: () => unknown, { within }: { within?: readonly string[] } = {}): () => void {
    const entry = useRef<Unsaved>({});
    useEffect(() => {
        entry.current.save = save;
        entry.current.within = within;
    });
    useEffect(() => (dirty ? holdUnsaved(entry.current) : undefined), [dirty]);
    return useCallback(() => letGo(entry.current), []);
}
