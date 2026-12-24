import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { PreviewResult, TemplateCategory, TemplateDetail, WaCompose } from '../api';

/* El WhatsApp en una sola pantalla (0.28.0, revisión M2, M9 y M5). Rutas en hub/routes/api/templates.php y copilot.php. */

export type WaSubmitStatus = 'submitted' | 'resubmitted' | 'change_submitted' | 'unchanged' | 'text_only' | 'not_connected' | 'failed';

export interface WaSubmitResult {
    status: WaSubmitStatus;
    message: string;
    wa_template_id?: string;
    wa_status?: string;
}

export interface WaWriteResult {
    id: string;
    body: string;
    /** El texto con los datos del selector; null si la IA no supo de dónde sale alguno. */
    text: string | null;
    variables: { index: number; meaning: string; example: string; source?: string | null }[];
    category: 'marketing' | 'utility';
    problems: string[];
}

/** Un número de WhatsApp oficial desde el que puede salir una plantilla (0.77.0). */
export interface WaNumber {
    id: string;
    name: string;
    phone: string | null;
    is_default: boolean;
}

const base = (ws: string) => `${wsPath(ws)}/templates`;

/** En qué va la plantilla en la cuenta de Meta de cada número (0.77.0); `status` null: allá no está. */
export function useWaTemplateNumbers(ws: string, id: string) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'wa-numbers', id],
        queryFn: ({ signal }) => api.get<{ data: (WaNumber & { status: string | null })[] }>(`${base(ws)}/${id}/whatsapp/numbers`, signal),
        staleTime: 30_000,
    });
}

/** «Enviar a Meta» (o dejarla lista con un WhatsApp no oficial); con `account`, a la cuenta de ese número. */
export function useSubmitWhatsApp(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, acknowledge, account }: { id: string; acknowledge?: boolean; account?: string | null }) =>
            api.post<TemplateDetail & { whatsapp_submission: WaSubmitResult }>(`${base(ws)}/${id}/whatsapp/submit`, {
                ...(acknowledge ? { acknowledge_category_warning: true } : {}),
                ...(account ? { account } : {}),
            }),
        onSuccess: (t) => {
            qc.setQueryData(['ws', ws, 'templates', 'one', t.id], t);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates', 'list'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates', 'wa-sources'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates', 'wa-numbers', t.id] });
            // El calendario comercial dice en qué va el WhatsApp de cada fecha (0.85.0).
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'calendar'] });
        },
    });
}

/** «Enviarme una prueba» por WhatsApp. */
export function useTestWhatsApp(ws: string) {
    return useMutation({
        mutationFn: ({ id, to }: { id: string; to: string }) => api.post<{ sent: boolean; to: string; message: string }>(`${base(ws)}/${id}/test-whatsapp`, { to }),
    });
}

/** La IA escribe (o corrige) el texto con los datos del selector. */
export function useWriteWhatsApp(ws: string) {
    return useMutation({
        mutationFn: (v: { goal: string; offer?: string | null; category: 'marketing' | 'utility'; fix_text?: string; fix_reason?: string }) =>
            api.post<WaWriteResult>(`${wsPath(ws)}/copilot/content/whatsapp`, { ...v, with_sources: true }),
    });
}

/** La burbuja con los datos de un cliente real (o de ejemplo si no hay), del texto que hay en el editor. */
export function useWaLivePreview(ws: string, draft: { body_text: string; category: TemplateCategory; wa_compose: WaCompose }, enabled: boolean) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'wa-live', draft],
        queryFn: () =>
            api.post<PreviewResult>(`${base(ws)}/preview`, { channel: 'whatsapp', category: draft.category, body_text: draft.body_text, wa_compose: draft.wa_compose, real: true }),
        enabled: enabled && draft.body_text.trim() !== '',
        staleTime: 60_000,
        retry: false,
        placeholderData: (prev) => prev,
    });
}
