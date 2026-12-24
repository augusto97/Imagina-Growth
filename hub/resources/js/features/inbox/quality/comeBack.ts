import { useEffect } from 'react';
import { focusOn } from '@/lib/focus';

/*
 * A dónde va el foco en «Calidad» (0.88.0): al abrir a una persona, a su título; al regresar de un chat o de ella, a la fila o a la tarjeta de
 * donde se salió, también con «Atrás». Vive en memoria: es de este rato.
 */

export const TITLE_ID = 'igr-quality-title';
export const placeId = (id: string) => `igr-quality-${id}`;

/** `next`: a dónde va el foco al abrirse la vista; `last`: de dónde se salió; `chat`: se salió hacia un chat, y de ahí se vuelve; `here`: ya hay una vista. */
const place: { next: string | null; last: string | null; chat: boolean; here: boolean } = { next: null, last: null, chat: false, here: false };

/** Se sale de `from` (una fila o una tarjeta) hacia un chat o, con `inside`, hacia otra vista de «Calidad». */
export function leaveFrom(from: string, inside = false): void {
    place.last = placeId(from);
    place.next = inside ? TITLE_ID : null;
    place.chat = !inside;
}

/** Quien se fue a otra parte de la aplicación no «vuelve»: al abrir «Calidad» otra vez, el foco no salta a donde estaba. */
export function useForgetPlace(): void {
    useEffect(
        () => () => {
            place.here = false;
            if (!place.chat) place.next = place.last = null;
        },
        [],
    );
}

/** Al abrirse una vista. `person`: la que se está viendo, para volver a su tarjeta. */
export function useComeBack(person: string | null): void {
    useEffect(() => {
        const id = place.next ?? place.last;
        const moved = place.here;
        Object.assign(place, { next: null, chat: false, here: true, last: person === null ? null : placeId(person) });
        // Si se pasó de una vista a otra y lo que tenía el foco ya no está, va al título: no al comienzo de la página.
        const lost = moved && document.activeElement === document.body ? TITLE_ID : null;
        const node = document.getElementById(id ?? '') ?? document.getElementById(lost ?? '');
        if (node === null) return;
        if (node.id !== TITLE_ID) node.scrollIntoView({ block: 'center' });
        focusOn(node);
    }, [person]);
}
