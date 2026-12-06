import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { inboxKeys } from './api';
import type { ConversationDetail } from './types';

/*
 * Bandeja premium (0.19.0, inteligencia.md §6.15): «Mejorar» en el editor, el resumen al abrir un chat largo, los datos
 * del contacto que se proponen desde el chat y «Deshacer». Los destacados del contacto están en
 * `features/contacts/highlightsApi.ts` (los comparte el perfil).
 */

export type ImproveMode = 'closer' | 'shorter' | 'fix';
export const IMPROVE_MODES: readonly ImproveMode[] = ['closer', 'shorter', 'fix'];

export interface ChatRecapData {
    eligible: boolean;
    reason: 'long' | 'resumed' | null;
    messages: number;
    quiet_hours: number | null;
    recap: { wants: string; status: string } | null;
    generated_at: string | null;
}

export type SuggestionField = 'name' | 'email' | 'city' | 'birthday' | 'company';

export interface ContactSuggestion {
    field: SuggestionField;
    value: string;
    /** La frase del cliente de donde sale. */
    quote: string;
    source: 'chat' | 'voice';
    message_id: string | null;
}

export type UndoKind = 'status' | 'assignee' | 'ai_mode';

export interface UndoBody {
    kind: UndoKind;
    expect: string | null;
    restore: string | null;
}

const premiumKeys = {
    recap: (ws: string, id: string) => [...inboxKeys.all(ws), 'recap', id] as const,
    suggestions: (ws: string, id: string) => [...inboxKeys.all(ws), 'contact-suggestions', id] as const,
};

function base(ws: string, id: string): string {
    return `${wsPath(ws)}/inbox/conversations/${id}`;
}

/** «Mejorar»: más cercano, más corto o corregido, sin cambiar precios, fechas ni enlaces. */
export function useImprove(ws: string, id: string) {
    return useMutation({
        mutationFn: (body: { text: string; mode: ImproveMode }) => api.post<{ text: string; mode: ImproveMode }>(`${base(ws, id)}/improve`, body),
    });
}

/** El resumen de dos líneas de un chat largo o que se retoma (el hub decide si aplica; una vez por chat y momento). */
export function useChatRecap(ws: string, id: string, enabled: boolean) {
    return useQuery({
        queryKey: premiumKeys.recap(ws, id),
        queryFn: ({ signal }) => api.get<ChatRecapData>(`${base(ws, id)}/recap`, signal),
        enabled,
        staleTime: 10 * 60_000,
        retry: false,
    });
}

/** Datos que el cliente dijo en el chat (o en una nota de voz) y el perfil no tiene. */
export function useContactSuggestions(ws: string, id: string) {
    return useQuery({
        queryKey: premiumKeys.suggestions(ws, id),
        queryFn: ({ signal }) => api.get<{ data: ContactSuggestion[] }>(`${base(ws, id)}/contact-suggestions`, signal),
        staleTime: 60_000,
    });
}

/** «Guardar» o «Descartar» un dato propuesto: nada se guarda sin el clic. */
export function useSuggestionActions(ws: string, id: string) {
    const qc = useQueryClient();
    const done = (data: { data: ContactSuggestion[] }) => {
        qc.setQueryData(premiumKeys.suggestions(ws, id), data);
        void qc.invalidateQueries({ queryKey: inboxKeys.panel(ws, id) });
        void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'highlights'] });
    };
    return {
        save: useMutation({
            mutationFn: (s: Pick<ContactSuggestion, 'field' | 'value'>) => api.post<{ data: ContactSuggestion[] }>(`${base(ws, id)}/contact-suggestions`, s),
            onSuccess: done,
        }),
        dismiss: useMutation({
            mutationFn: (s: Pick<ContactSuggestion, 'field' | 'value'>) => api.post<{ data: ContactSuggestion[] }>(`${base(ws, id)}/contact-suggestions/dismiss`, s),
            onSuccess: (data) => qc.setQueryData(premiumKeys.suggestions(ws, id), data),
        }),
    };
}

/** «Deshacer» (5 s): vuelve al valor de antes solo si nadie más cambió el chat (si no, 409 y se deja su cambio). */
export function useUndoInbox(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, body }: { id: string; body: UndoBody }) => api.post<ConversationDetail>(`${base(ws, id)}/undo`, body),
        onSuccess: (data, { id }) => {
            qc.setQueryData(inboxKeys.detail(ws, id), data);
            void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
        },
    });
}

/** Deja en la caché el chat de al lado para que abrirlo sea instantáneo (al pasar el puntero o con J/K). */
export function prefetchConversation(qc: ReturnType<typeof useQueryClient>, ws: string, id: string): void {
    qc.query({
        queryKey: inboxKeys.detail(ws, id),
        queryFn: ({ signal }) => api.get<ConversationDetail>(base(ws, id), signal),
        staleTime: 15_000,
    }).catch(() => undefined);
}
