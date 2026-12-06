import { type MouseEvent as ReactMouseEvent, type PointerEvent as ReactPointerEvent, useRef, useState } from 'react';

/*
 * Gestos del celular en la bandeja (0.19.0, competencia-experiencia.md §3 #24): deslizar una fila de la lista a la
 * derecha la cierra y a la izquierda te la asigna (las dos con «Deshacer»), y mantener presionado un mensaje del cliente
 * pide una sugerencia a la IA. Solo con el dedo: con mouse no pasa nada (los clics siguen como siempre).
 */

/** Lo que hay que mover el dedo de lado para que cuente. */
export const SWIPE_COMMIT_PX = 88;
/** Lo que hay que mover de lado antes de empezar a mostrar el gesto (para no estorbar el desplazamiento vertical). */
export const SWIPE_START_PX = 12;
/** Lo que se mantiene presionado para la sugerencia. */
export const LONG_PRESS_MS = 550;
/** Si el dedo se mueve más que esto, no es mantener presionado. */
export const LONG_PRESS_SLOP_PX = 10;

export type SwipeAction = 'close' | 'assignMe';

/** ¿Es un gesto de lado? Solo si el movimiento es más horizontal que vertical. */
export function isHorizontal(dx: number, dy: number): boolean {
    return Math.abs(dx) >= SWIPE_START_PX && Math.abs(dx) > Math.abs(dy) * 1.5;
}

/** La acción al soltar: derecha cierra, izquierda asigna; null si no llegó. */
export function swipeAction(dx: number, dy: number, allowed: { close: boolean; assignMe: boolean }): SwipeAction | null {
    if (!isHorizontal(dx, dy) || Math.abs(dx) < SWIPE_COMMIT_PX) return null;
    if (dx > 0) return allowed.close ? 'close' : null;
    return allowed.assignMe ? 'assignMe' : null;
}

/** Cuánto se mueve la fila con el dedo: con resistencia pasado el umbral y nada hacia un lado sin acción. */
export function swipeOffset(dx: number, allowed: { close: boolean; assignMe: boolean }): number {
    if ((dx > 0 && !allowed.close) || (dx < 0 && !allowed.assignMe)) return 0;
    const abs = Math.abs(dx);
    const eased = abs <= SWIPE_COMMIT_PX ? abs : SWIPE_COMMIT_PX + (abs - SWIPE_COMMIT_PX) * 0.3;
    return Math.sign(dx) * Math.min(eased, SWIPE_COMMIT_PX * 1.6);
}

interface Start {
    x: number;
    y: number;
    id: number;
    swiping: boolean;
}

/** Deslizar una fila con el dedo. `onSwipe` recibe la acción al soltar pasado el umbral. */
export function useSwipe(allowed: { close: boolean; assignMe: boolean }, onSwipe: (action: SwipeAction) => void) {
    const start = useRef<Start | null>(null);
    // Hubo deslizamiento: el clic que sigue al soltar no abre el chat.
    const moved = useRef(false);
    const [dx, setDx] = useState(0);
    const reset = () => {
        start.current = null;
        setDx(0);
    };
    return {
        offset: swipeOffset(dx, allowed),
        /** Pasó el umbral (para pintar la acción con más fuerza). */
        armed: Math.abs(dx) >= SWIPE_COMMIT_PX && swipeOffset(dx, allowed) !== 0,
        direction: dx > 0 ? ('close' as const) : dx < 0 ? ('assignMe' as const) : null,
        handlers: {
            onPointerDown: (e: ReactPointerEvent) => {
                if (e.pointerType !== 'touch') return;
                moved.current = false;
                start.current = { x: e.clientX, y: e.clientY, id: e.pointerId, swiping: false };
            },
            onPointerMove: (e: ReactPointerEvent) => {
                const s = start.current;
                if (!s || s.id !== e.pointerId) return;
                const mx = e.clientX - s.x;
                const my = e.clientY - s.y;
                if (!s.swiping) {
                    if (Math.abs(my) > SWIPE_START_PX && !isHorizontal(mx, my)) {
                        // Se está desplazando la lista: el gesto se suelta.
                        start.current = null;
                        return;
                    }
                    if (!isHorizontal(mx, my)) return;
                    s.swiping = true;
                    moved.current = true;
                }
                setDx(mx);
            },
            onPointerUp: (e: ReactPointerEvent) => {
                const s = start.current;
                if (!s || s.id !== e.pointerId) return;
                const action = s.swiping ? swipeAction(e.clientX - s.x, e.clientY - s.y, allowed) : null;
                reset();
                if (action) onSwipe(action);
            },
            onPointerCancel: reset,
            /** Un deslizamiento no cuenta como toque (no abre el chat). */
            onClickCapture: (e: ReactMouseEvent) => {
                if (moved.current) {
                    moved.current = false;
                    e.preventDefault();
                    e.stopPropagation();
                }
            },
        },
    };
}

/** El atributo que marca lo que se puede mantener presionado (su valor es el ID que recibe `onLongPress`). */
export const LONG_PRESS_ATTR = 'data-long-press';

/**
 * Mantener presionado (solo con el dedo), delegado: los manejadores van en el contenedor y cada elemento lleva
 * `data-long-press="<id>"` (así no hace falta un gancho por mensaje).
 */
export function useLongPress(onLongPress: (id: string) => void, enabled: boolean) {
    const timer = useRef<number | null>(null);
    const origin = useRef<{ x: number; y: number } | null>(null);
    const cancel = () => {
        if (timer.current !== null) window.clearTimeout(timer.current);
        timer.current = null;
        origin.current = null;
    };
    if (!enabled) return {};
    return {
        onPointerDown: (e: ReactPointerEvent) => {
            if (e.pointerType !== 'touch' || !(e.target instanceof Element)) return;
            const id = e.target.closest(`[${LONG_PRESS_ATTR}]`)?.getAttribute(LONG_PRESS_ATTR);
            if (!id) return;
            cancel();
            origin.current = { x: e.clientX, y: e.clientY };
            timer.current = window.setTimeout(() => {
                timer.current = null;
                if ('vibrate' in navigator) navigator.vibrate(15);
                onLongPress(id);
            }, LONG_PRESS_MS);
        },
        onPointerMove: (e: ReactPointerEvent) => {
            const o = origin.current;
            if (o && Math.hypot(e.clientX - o.x, e.clientY - o.y) > LONG_PRESS_SLOP_PX) cancel();
        },
        onPointerUp: cancel,
        onPointerCancel: cancel,
        onContextMenu: (e: ReactMouseEvent) => {
            // En el celular, mantener presionado abre el menú del sistema: aquí lo reemplaza la sugerencia.
            if (origin.current !== null) e.preventDefault();
        },
    };
}
