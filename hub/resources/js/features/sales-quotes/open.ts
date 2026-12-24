import { useCallback } from 'react';
import { type Location, useLocation, useNavigate } from 'react-router';
import type { QuoteFor } from './types';

/*
 * Abrir una cotización desde cualquier pantalla (0.92.0): la hoja vive en `WorkspaceLayout` (`QuoteHost`) y lo que muestra lo dice la dirección,
 * así «Atrás» la cierra en el celular y un aviso puede llevar a ella. `?cotizacion=sqt_…` abre una; `?cotizar=` seguido del chat, el lead o la
 * persona empieza otra, y `?cotizar=nueva` pregunta antes para quién.
 */

export const OPEN_PARAM = 'cotizacion';
export const NEW_PARAM = 'cotizar';
/** Todavía no se sabe para quién: desde la lista o con ⌘K. */
export const ANYONE = 'nueva';
/** Con qué se abre: el cobro, el recordatorio o la fecha que se tocó en la franja. */
export const DO_PARAM = 'hacer';

export type QuoteTask = 'enviar' | 'recordar' | 'cobrar' | 'pago' | 'renovar';

export function targetOf(value: string | null): QuoteFor | null {
    if (value === null) return null;
    if (value.startsWith('cnv_')) return { chat: value };
    if (value.startsWith('ld_')) return { lead: value };
    return value.startsWith('ct_') ? { contact: value } : null;
}

export const targetId = (target: QuoteFor): string => Object.values(target)[0] as string;

/** La dirección de ahora con la hoja abierta en otra cosa, o cerrada. */
function withSheet({ pathname, search }: Pick<Location, 'pathname' | 'search'>, params: Record<string, string>): { pathname: string; search: string } {
    const next = new URLSearchParams(search);
    for (const key of [OPEN_PARAM, NEW_PARAM, DO_PARAM]) next.delete(key);
    for (const [key, value] of Object.entries(params)) next.set(key, value);
    return { pathname, search: next.toString() };
}

/** Se abrió desde aquí: cerrarla es volver atrás y no queda una hoja escondida en el historial. */
export const FROM_HERE = { quoteSheet: true } as const;
const fromHere = (state: unknown): boolean => typeof state === 'object' && state !== null && 'quoteSheet' in state;

export function useQuoteSheet() {
    const navigate = useNavigate();
    const at = useLocation();
    const go = useCallback(
        (params: Record<string, string>, replace = false) => void navigate(withSheet(at, params), { replace, state: replace ? (at.state as unknown) : FROM_HERE, preventScrollReset: true }),
        [navigate, at],
    );
    return {
        /** Una nueva para el chat, el lead o la persona. */
        start: useCallback((target: QuoteFor) => go({ [NEW_PARAM]: targetId(target) }), [go]),
        /** Una nueva sin saber para quién. */
        pick: useCallback(() => go({ [NEW_PARAM]: ANYONE }), [go]),
        /** Ya se eligió para quién. */
        picked: useCallback((contact: string) => go({ [NEW_PARAM]: contact }, true), [go]),
        open: useCallback((id: string, task?: QuoteTask) => go({ [OPEN_PARAM]: id, ...(task ? { [DO_PARAM]: task } : {}) }), [go]),
        /** La misma hoja pasa a mostrar otra cosa: no suma un paso al historial. */
        swap: useCallback((id: string, task?: QuoteTask) => go({ [OPEN_PARAM]: id, ...(task ? { [DO_PARAM]: task } : {}) }, true), [go]),
        close: useCallback(() => {
            if (fromHere(at.state)) return void navigate(-1);
            void navigate(withSheet(at, {}), { replace: true, preventScrollReset: true });
        }, [navigate, at]),
    };
}

/** Para un enlace: la misma pantalla con la hoja abierta. */
export const quoteLink = (at: Pick<Location, 'pathname' | 'search'>, id: string) => withSheet(at, { [OPEN_PARAM]: id });
