import { keepPreviousData, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { wsPath } from '@/api/queries';
import type { AgentQuestion } from '@/features/agent/types';
import type { Discount } from '@/features/discount/types';
import type { StrategyPreview } from '@/features/strategies/types';
import { api } from '@/lib/api';
import { briefKeys } from './api';
import type { BriefPoint } from './types';

/*
 * El arreglo listo de un punto (0.89.0, App\Domain\Home\Brief\Fixes): prepararlo, aprobarlo y deshacerlo. La hoja llega en palabras y es
 * la misma para cualquier tipo; lo que no aplica, no viene.
 */

export interface FixFigure {
    key: string;
    label: string;
    value: string;
    hint?: string | null;
}

/** El mensaje como lo verá el cliente, o la vista previa de una estrategia. */
export type FixPreviewData =
    | { kind: 'email'; subject: string | null; preheader: string | null; html: string | null }
    | { kind: 'whatsapp'; text: string | null; footer: string | null; buttons: { type: string; text: string; url?: string }[] }
    | StrategyPreview;

export interface FixChoice {
    name: string;
    label: string;
    value: string;
    options: { value: string; label: string }[];
}

/** Lo que frena el arreglo y su salida: `to`, dónde se resuelve; `mode`, algo que se hace ahí mismo. */
export interface FixBlock {
    text: string;
    action?: { label: string; to?: string; mode?: string } | null;
}

export interface FixSheetData {
    title: string;
    summary: string | null;
    figures: FixFigure[];
    preview: FixPreviewData | null;
    steps: string[];
    changes: { label: string; before: string; after: string }[];
    /** La pregunta del agente que se contesta ahí: dónde queda la respuesta y cuánto cabe. */
    question: (AgentQuestion & { save_as: 'faq' | 'lesson' | 'profile'; max: number }) | null;
    discount: (Discount & { chosen: number | null }) | null;
    choices: FixChoice[];
    notes: string[];
    blocked: FixBlock | null;
    /** Los botones que esta persona puede tocar; null, ninguno. `edit` con `to` abre ese lugar. */
    approve: { label: string } | null;
    edit: { label: string; to?: string } | null;
    request: { label: string } | null;
    decline: { label: string } | null;
    /** Falta el texto de la IA: se pide aparte y se escribe una sola vez. */
    writing: boolean;
    /** Lo que se vio: vuelve igual al aprobar y, si ya cambió, el hub la muestra de nuevo en vez de aprobar. */
    seen: Record<string, string | number | null>;
}

export interface FixResult {
    /** `pending`: falta un paso o que Meta lo apruebe, y el punto sigue. */
    status: 'done' | 'pending';
    message: string;
    to: string | null;
    to_label: string | null;
    /** Abrirlo de una vez («Cambiar» lleva al editor). */
    go: boolean;
    undo: boolean;
    /** El botón para seguir ahí mismo («Contestar la siguiente»). */
    more: string | null;
}

interface Gone {
    gone: true;
    done: FixResult | null;
}

interface Opened {
    gone?: undefined;
    point: BriefPoint;
    /** null: se arregla en su propia pantalla (`point.fix.to`). */
    sheet: FixSheetData | null;
    requested: { by: string | null; at: string; mine: boolean } | null;
}

export type Prepared = Opened | Gone;
type Applied = { result: FixResult } | (Opened & { changed: true; result?: undefined }) | (Gone & { result?: undefined });

/** Lo que la persona eligió o escribió en la hoja. */
export type FixInput = Record<string, string | number | boolean | string[]>;

/** La hoja se prepara al abrirla y no se renueva sola: nadie aprueba unas cifras distintas de las que está leyendo. */
const STILL = { staleTime: Infinity, gcTime: 0, retry: false, refetchOnWindowFocus: false, refetchOnReconnect: false } as const;

/** Cada vez que se abre se prepara de nuevo, aunque sea el mismo punto. */
let openings = 0;

const url = (ws: string, key: string) => `${wsPath(ws)}/home/brief/${encodeURIComponent(key)}`;

/**
 * El arreglo de un punto con lo que se eligió (`input`). Se ve al instante con el mensaje de la galería; si lo escribe la IA, se pide aparte
 * (`writing`) y reemplaza lo que se ve. Si la IA no puede, queda el de la galería.
 */
export function useFix(ws: string, key: string, input: FixInput) {
    const qc = useQueryClient();
    const [opening] = useState(() => ++openings);
    const queryKey = briefKeys.fix(ws, key, opening, input);
    const prepare = (more: FixInput = {}) => api.post<Prepared>(`${url(ws, key)}/prepare`, { input: { ...input, ...more } });
    const show = (next: Prepared) => qc.setQueryData<Prepared>(queryKey, next);
    const opened = useQuery({ queryKey, queryFn: () => prepare(), placeholderData: keepPreviousData, ...STILL });
    const unwritten = !opened.isPlaceholderData && opened.data !== undefined && !opened.data.gone && opened.data.sheet?.writing === true;
    const written = useQuery({
        queryKey: [...queryKey, 'write'],
        queryFn: async () => {
            show(await prepare({ write: true }));
            return true;
        },
        enabled: unwritten,
        ...STILL,
    });
    return { opened, show, writing: unwritten && written.isPending };
}

export function useApplyFix(ws: string, key: string) {
    return useMutation({ mutationFn: ({ mode, input, seen }: { mode: string; input: FixInput; seen: FixSheetData['seen'] }) => api.post<Applied>(`${url(ws, key)}/apply`, { mode, input, seen }) });
}

export function useUndoFix(ws: string, key: string) {
    return useMutation({ mutationFn: () => api.post<{ message: string }>(`${url(ws, key)}/undo`) });
}

/** Un arreglo toca cualquier módulo (una campaña, una automatización, lo que sabe el agente): se renueva lo que esté a la vista, menos la hoja. */
export function refreshAfterFix(qc: QueryClient, ws: string): void {
    void qc.invalidateQueries({ queryKey: ['ws', ws], predicate: (q) => q.queryKey[2] !== 'brief-fix' });
}
