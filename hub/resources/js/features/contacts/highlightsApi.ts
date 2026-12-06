import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { ContactHighlightsData, ContactRecapData } from './highlights';

/**
 * De dónde salen los destacados: del contacto (perfil) o del contacto de un chat (bandeja, con los permisos del chat).
 * Las dos rutas devuelven lo mismo.
 */
export type HighlightsSource = { kind: 'contact'; id: string } | { kind: 'chat'; id: string };

function base(ws: string, source: HighlightsSource): string {
    return source.kind === 'contact' ? `${wsPath(ws)}/contacts/${encodeURIComponent(source.id)}` : `${wsPath(ws)}/inbox/conversations/${source.id}`;
}

export const highlightKeys = {
    highlights: (ws: string, s: HighlightsSource) => ['ws', ws, 'highlights', s.kind, s.id] as const,
    recap: (ws: string, s: HighlightsSource) => ['ws', ws, 'highlights', s.kind, s.id, 'recap'] as const,
};

export function useHighlights(ws: string, source: HighlightsSource) {
    return useQuery({
        queryKey: highlightKeys.highlights(ws, source),
        queryFn: ({ signal }) => api.get<ContactHighlightsData>(`${base(ws, source)}/highlights`, signal),
        staleTime: 60_000,
    });
}

export function useContactRecap(ws: string, source: HighlightsSource) {
    return useQuery({
        queryKey: highlightKeys.recap(ws, source),
        queryFn: ({ signal }) => api.get<ContactRecapData>(`${base(ws, source)}/${source.kind === 'contact' ? 'recap' : 'contact-recap'}`, signal),
        staleTime: 5 * 60_000,
    });
}

/** «Regenerar» el resumen (una versión nueva; el hub limita cuántas por hora). */
export function useRegenerateRecap(ws: string, source: HighlightsSource) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<ContactRecapData>(`${base(ws, source)}/${source.kind === 'contact' ? 'recap' : 'contact-recap'}`),
        onSuccess: (data) => qc.setQueryData(highlightKeys.recap(ws, source), data),
    });
}
