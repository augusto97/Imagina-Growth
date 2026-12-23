import { useCallback, useEffect, useState, type RefObject } from 'react';
import { openerNow, rememberOpener, returnFocus } from '@/lib/focus';

/**
 * El `onCloseAutoFocus` de un diálogo, un cajón o la paleta: al cerrar, el foco vuelve a quien lo abrió (aunque lo haya
 * abierto la opción de un menú o ya no esté). Va en una pieza que solo existe mientras está abierto: al nacer mira quién
 * tenía el foco. Si la pantalla ya decidió a dónde va (`preventDefault`), manda la pantalla.
 */
export function useReturnFocus(box: RefObject<HTMLElement | null>, own?: (event: Event) => void): (event: Event) => void {
    const [opener] = useState(openerNow);
    useEffect(() => {
        if (box.current) rememberOpener(box.current, opener);
    }, [box, opener]);
    return useCallback(
        (event: Event) => {
            own?.(event);
            if (event.defaultPrevented) return;
            event.preventDefault();
            returnFocus(opener);
        },
        [own, opener],
    );
}
