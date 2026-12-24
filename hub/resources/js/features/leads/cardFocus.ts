/*
 * Mover una tarjeta con el teclado (0.92.0): al cambiar de columna se pinta de nuevo y el botón que se tocó ya no existe. El foco se va con ella
 * (`useFollowFocus` en el tablero, `backToCard` al cerrar lo que se preguntó).
 */

/** El botón «Mover a» de la tarjeta de un lead, si el tablero la muestra. */
export const cardButton = (lead: string): HTMLElement | null => document.querySelector<HTMLElement>(`[data-lead="${lead}"] [data-move]`);

/** Para el `onCloseAutoFocus` de lo que pregunta algo al mover: vuelve a la tarjeta, esté donde esté. */
export function backToCard(lead: string): (e: Event) => void {
    return (e) => {
        const button = cardButton(lead);
        if (button === null) return;
        e.preventDefault();
        button.focus({ preventScroll: true });
        // Quien usa el teclado la ve; con el mouse el tablero no se mueve solo. (jsdom no trae `scrollIntoView`.)
        if (button.matches(':focus-visible')) (button as Partial<HTMLElement>).scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
    };
}
