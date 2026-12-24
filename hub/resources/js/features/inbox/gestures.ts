import { type MouseEvent as ReactMouseEvent, type PointerEvent as ReactPointerEvent, useEffect, useRef, useState } from 'react';

/*
 * Gestos del celular en la bandeja (0.19.0, competencia-experiencia.md §3 #24): deslizar una fila de la lista a la
 * derecha la cierra y a la izquierda te la asigna (las dos con «Deshacer»), y mantenerla presionada la elige para hacer algo con
 * varias (0.88.0, `bulk/`); en el chat, los de un mensaje (abajo). Solo con el dedo: con mouse no pasa nada (los clics siguen como siempre).
 */

/** Lo que hay que mover el dedo de lado para que cuente. */
export const SWIPE_COMMIT_PX = 88;
/** Lo que hay que mover de lado antes de empezar a mostrar el gesto (para no estorbar el desplazamiento vertical). */
export const SWIPE_START_PX = 12;
/** Lo que se mantiene presionado un mensaje para abrir sus opciones, o una fila de la lista para elegirla. */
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

/**
 * Deslizar una fila con el dedo. `onSwipe` recibe la acción al soltar pasado el umbral. `onHold` (0.88.0): mantenerla presionada sin
 * moverla, para elegir varios chats; el toque que sigue al soltar no abre el chat.
 */
export function useSwipe(allowed: { close: boolean; assignMe: boolean }, onSwipe: (action: SwipeAction) => void, onHold?: () => void) {
    const start = useRef<Start | null>(null);
    // Hubo deslizamiento o se mantuvo presionada: el clic que sigue al soltar no abre el chat.
    const moved = useRef(false);
    const hold = useRef<number | null>(null);
    const [dx, setDx] = useState(0);
    const release = () => {
        if (hold.current !== null) window.clearTimeout(hold.current);
        hold.current = null;
    };
    const reset = () => {
        release();
        start.current = null;
        setDx(0);
    };
    useEffect(
        () => () => {
            if (hold.current !== null) window.clearTimeout(hold.current);
        },
        [],
    );
    return {
        offset: swipeOffset(dx, allowed),
        /** Pasó el umbral (para pintar la acción con más fuerza). */
        armed: Math.abs(dx) >= SWIPE_COMMIT_PX && swipeOffset(dx, allowed) !== 0,
        direction: dx > 0 ? ('close' as const) : dx < 0 ? ('assignMe' as const) : null,
        handlers: {
            onPointerDown: (e: ReactPointerEvent) => {
                moved.current = false;
                if (e.pointerType !== 'touch') return;
                release();
                start.current = { x: e.clientX, y: e.clientY, id: e.pointerId, swiping: false };
                if (!onHold) return;
                hold.current = window.setTimeout(() => {
                    hold.current = null;
                    start.current = null;
                    moved.current = true;
                    if ('vibrate' in navigator) navigator.vibrate(15);
                    onHold();
                }, LONG_PRESS_MS);
            },
            onPointerMove: (e: ReactPointerEvent) => {
                const s = start.current;
                if (!s || s.id !== e.pointerId) return;
                const mx = e.clientX - s.x;
                const my = e.clientY - s.y;
                if (Math.hypot(mx, my) > LONG_PRESS_SLOP_PX) release();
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
            // Mantener presionado abre el menú del sistema en el celular: aquí elige el chat.
            onContextMenu: (e: ReactMouseEvent) => {
                if (onHold && (start.current !== null || moved.current)) e.preventDefault();
            },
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

/*
 * Los gestos de un mensaje (0.84.0), los mismos de WhatsApp: mantenerlo presionado abre sus opciones y deslizarlo a la
 * derecha lo cita para responder. Delegados: los manejadores van en el contenedor del chat y cada fila lleva
 * `data-message="<id>"`, así no hace falta un gancho por mensaje ni volver a pintar el chat mientras se mueve el dedo.
 */

/** El atributo que marca la fila de un mensaje (su valor es el ID que reciben los gestos). */
export const MESSAGE_ATTR = 'data-message';
/** Lo que hay que deslizar un mensaje a la derecha para responderlo. */
export const REPLY_COMMIT_PX = 56;

/** Cuánto se corre el mensaje con el dedo: solo a la derecha y con resistencia pasado el umbral. */
export function replyOffset(dx: number): number {
    if (dx <= 0) return 0;
    if (dx <= REPLY_COMMIT_PX) return dx;
    return Math.min(REPLY_COMMIT_PX + (dx - REPLY_COMMIT_PX) * 0.25, REPLY_COMMIT_PX * 1.4);
}

interface Hold {
    id: string;
    row: HTMLElement;
    pointer: number;
    x: number;
    y: number;
    timer: number | null;
    swiping: boolean;
}

/** La fila sigue al dedo con dos variables de CSS: cuánto se corre y qué tanto se ve la flecha de responder. */
function pull(row: HTMLElement, px: number): void {
    row.style.setProperty('--igr-pull', `${px}px`);
    row.style.setProperty('--igr-pull-mark', String(Math.min(1, px / REPLY_COMMIT_PX)));
}

export function useMessageGestures({ onHold, onReply }: { onHold: (id: string) => void; onReply: (id: string) => void }) {
    const current = useRef<Hold | null>(null);
    // Mantener presionado ya abrió las opciones: el toque que sigue al soltar no abre un enlace ni una foto.
    const held = useRef(false);
    const stopTimer = () => {
        const h = current.current;
        if (h && h.timer !== null) window.clearTimeout(h.timer);
        if (h) h.timer = null;
    };
    const end = () => {
        stopTimer();
        const h = current.current;
        if (h?.swiping) {
            h.row.removeAttribute('data-pulling');
            pull(h.row, 0);
        }
        current.current = null;
    };
    return {
        onPointerDown: (e: ReactPointerEvent) => {
            held.current = false;
            if (e.pointerType !== 'touch' || !(e.target instanceof Element)) return;
            // El control de un audio o un video se arrastra de lado: ahí no hay gestos.
            if (e.target.closest('audio, video')) return;
            const row = e.target.closest<HTMLElement>(`[${MESSAGE_ATTR}]`);
            const id = row?.getAttribute(MESSAGE_ATTR);
            if (!row || !id) return;
            end();
            const timer = window.setTimeout(() => {
                if (current.current) current.current.timer = null;
                held.current = true;
                if ('vibrate' in navigator) navigator.vibrate(15);
                onHold(id);
            }, LONG_PRESS_MS);
            current.current = { id, row, pointer: e.pointerId, x: e.clientX, y: e.clientY, timer, swiping: false };
        },
        onPointerMove: (e: ReactPointerEvent) => {
            const h = current.current;
            if (!h || h.pointer !== e.pointerId || held.current) return;
            const dx = e.clientX - h.x;
            const dy = e.clientY - h.y;
            if (Math.hypot(dx, dy) > LONG_PRESS_SLOP_PX) stopTimer();
            if (!h.swiping) {
                if (Math.abs(dy) > SWIPE_START_PX && !isHorizontal(dx, dy)) {
                    // Se está desplazando el chat: el gesto se suelta.
                    end();
                    return;
                }
                if (dx <= 0 || !isHorizontal(dx, dy)) return;
                h.swiping = true;
                h.row.setAttribute('data-pulling', '');
            }
            pull(h.row, replyOffset(dx));
        },
        onPointerUp: (e: ReactPointerEvent) => {
            const h = current.current;
            if (!h || h.pointer !== e.pointerId) return;
            const reply = h.swiping && e.clientX - h.x >= REPLY_COMMIT_PX;
            end();
            if (reply) {
                if ('vibrate' in navigator) navigator.vibrate(10);
                onReply(h.id);
            }
        },
        onPointerCancel: end,
        onContextMenu: (e: ReactMouseEvent) => {
            // En el celular, mantener presionado abre el menú del sistema: aquí lo reemplazan las opciones del mensaje.
            if (current.current !== null || held.current) e.preventDefault();
        },
        onClickCapture: (e: ReactMouseEvent) => {
            if (!held.current) return;
            held.current = false;
            e.preventDefault();
            e.stopPropagation();
        },
    };
}
