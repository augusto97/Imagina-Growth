import { useCallback } from 'react';
import { useSearchParams } from 'react-router';
import { LazyCaseSheet } from './lazy';
import type { CaseBrief, CaseRow } from './types';

/**
 * El caso que se mira a un lado va en la dirección (`?caso=case_…`, 0.91.0), en la lista, en el chat y en la ficha: «Atrás» lo cierra y deja la
 * pantalla como estaba, y el enlace se le puede pasar a otra persona del equipo.
 */
export function useCaseDoor(): [string | null, (id: string | null) => void] {
    const [params, setParams] = useSearchParams();
    const look = useCallback(
        (id: string | null) =>
            setParams(
                (was) => {
                    const p = new URLSearchParams(was);
                    if (id === null) p.delete('caso');
                    else p.set('caso', id);
                    return p;
                },
                { replace: id === null },
            ),
        [setParams],
    );
    return [params.get('caso'), look];
}

/** La hoja de ese caso. Va una por pantalla. `rows`: los que ya están a la vista; con eso la cabecera se pinta de una vez. */
export function CaseHost({ rows = [], chat }: { rows?: readonly (CaseRow | CaseBrief)[]; chat?: string }) {
    const [id, look] = useCaseDoor();
    return <LazyCaseSheet open={id !== null} id={id} row={rows.find((r) => r.id === id)} onOpenChange={(next) => (next ? undefined : look(null))} onGo={look} chat={chat} />;
}
