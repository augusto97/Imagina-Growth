import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agendaKeys } from './api';

/* Las citas que ya pasaron y nadie dijo si la persona llegó (0.94.0). Rutas `bookings/unmarked` (`UnmarkedVisits`, `MarkVisits`). */

export interface UnmarkedVisit {
    id: string;
    starts_at: string;
    contact: { id: string; name: string | null };
    service: string | null;
    staff: string | null;
    /** La app la puso en «No asistió» porque nadie la marcó: no cuenta como que faltó. */
    by_app: boolean;
    /** De hace más de una semana: al marcarla no se le escribe, salvo que lo pidan. */
    old: boolean;
}

/** Lo que sale solo al marcarla: una automatización, con su nombre, o una encuesta (`nps` o `csat`). */
export interface SendsOnMark {
    kind: 'flow' | 'survey';
    name: string;
}

export interface UnmarkedList {
    data: UnmarkedVisit[];
    total: number;
    old_days: number;
    markable_days: number;
    sends: { arrived: SendsOnMark[]; missed: SendsOnMark[] };
}

export interface MarkResult {
    marked: number;
    skipped: number;
    /** Con qué se deshace, durante cinco minutos; null si no se marcó ninguna. */
    undo: string | null;
}

const path = (ws: string) => `${wsPath(ws)}/bookings/unmarked`;

export const unmarkedKey = (ws: string) => [...agendaKeys.all(ws), 'unmarked'] as const;

export function useUnmarked(ws: string, enabled = true) {
    return useQuery({ queryKey: unmarkedKey(ws), queryFn: ({ signal }) => api.get<UnmarkedList>(path(ws), signal), enabled });
}

export function useMarkVisits(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { marks: { id: string; arrived: boolean }[]; write_old: boolean }) => api.post<MarkResult>(path(ws), body),
        // La agenda, y el informe de anuncios, que cuenta quién llegó.
        onSettled: () => Promise.all([qc.invalidateQueries({ queryKey: agendaKeys.all(ws) }), qc.invalidateQueries({ queryKey: ['measurement', ws, 'ad-visits'] })]),
    });
}

/** Aparte del cajón: el aviso con «Deshacer» sigue ahí cuando el cajón ya se cerró. */
export const undoMarks = (ws: string, undo: string) => api.post<{ undone: number }>(`${path(ws)}/undo`, { undo });
