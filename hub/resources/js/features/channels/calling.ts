import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';

/*
 * Llamadas de WhatsApp en un número oficial (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1): lo que muestra y guarda
 * «Llamadas de WhatsApp» del menú del número en Conexiones. Rutas en hub/routes/api/calls.php
 * (`GET|PUT channels/{id}/calling`, `Calls\Http\CallingController`). Las llamadas nunca se graban ni se transcriben y
 * las contesta una persona desde la bandeja: no hay nada que configurar para eso.
 */

export type RequirementKey = 'limit' | 'hours' | 'restricted' | 'sip' | 'webhook';
export type RequirementState = 'ok' | 'missing' | 'unknown';

export interface CallingRequirement {
    key: RequirementKey;
    state: RequirementState;
    /** En palabras, del hub (`CallingRequirements::check`). */
    text: string;
}

export interface CallingData {
    account: { id: string; name: string };
    enabled: boolean;
    callback_permission: boolean;
    show_icon: boolean;
    synced_at: string | null;
    last_error: { message: string; at: string } | null;
    requirements: CallingRequirement[];
    /** Sin ningún requisito que falte (los «sin saber» no frenan). */
    ready: boolean;
    hours: { text: string | null; holidays: number; closed_on_holidays: boolean };
    /** Lo que dice Meta del número: ENABLED, DISABLED o null si no se pudo leer. */
    meta_status: string | null;
    /** Por qué no se pudo leer lo que dice Meta (en palabras). */
    meta_error: string | null;
    ring: { assignee_seconds: number; timeout_seconds: number };
}

export interface CallingForm {
    enabled: boolean;
    callback_permission: boolean;
    show_icon: boolean;
}

export function callingForm(data: CallingData): CallingForm {
    return { enabled: data.enabled, callback_permission: data.callback_permission, show_icon: data.show_icon };
}

/** Lo que falta para encender (solo los que faltan: los «sin saber» se muestran, pero no frenan). */
export function missingRequirements(data: CallingData): CallingRequirement[] {
    return data.requirements.filter((r) => r.state === 'missing');
}

/** Se puede guardar: apagar siempre; encender solo sin requisitos que falten. */
export function canSave(data: CallingData, form: CallingForm): boolean {
    return !form.enabled || data.enabled || missingRequirements(data).length === 0;
}

/** Cambió algo respecto a lo guardado. */
export function changed(data: CallingData, form: CallingForm): boolean {
    return form.enabled !== data.enabled || form.callback_permission !== data.callback_permission || form.show_icon !== data.show_icon;
}

/** El orden en la lista: primero lo que falta, después lo que no se sabe y al final lo que está bien. */
export function sortedRequirements(data: CallingData): CallingRequirement[] {
    const rank: Record<RequirementState, number> = { missing: 0, unknown: 1, ok: 2 };
    return [...data.requirements].sort((a, b) => rank[a.state] - rank[b.state]);
}

/**
 * Por qué no se guardó, en palabras del hub: los requisitos que faltan (`requirements`, una lista), lo que dijo Meta
 * (`meta`) o el número que no sirve (`account`). null si no fue un rechazo del hub.
 */
export function saveProblems(error: unknown): { requirements: string[]; meta: string | null; account: string | null } | null {
    if (!isApiError(error) || error.status !== 422) return null;
    const body = error.body as { errors?: Record<string, unknown> } | null;
    const list = body?.errors?.requirements;
    const requirements = Array.isArray(list) ? list.filter((x): x is string => typeof x === 'string') : error.fieldErrors.requirements ? [error.fieldErrors.requirements] : [];
    return { requirements, meta: error.fieldErrors.meta ?? null, account: error.fieldErrors.account ?? null };
}

const callingKey = (ws: string, id: string) => ['ws', ws, 'channels', id, 'calling'] as const;

export function useCalling(ws: string, id: string | null) {
    return useQuery({
        queryKey: callingKey(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<{ data: CallingData }>(`${wsPath(ws)}/channels/${id}/calling`, signal),
        enabled: id !== null,
        retry: false,
        staleTime: 0,
    });
}

export function useSaveCalling(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: CallingForm) => api.put<{ data: CallingData }>(`${wsPath(ws)}/channels/${id}/calling`, body),
        onSuccess: (res) => {
            qc.setQueryData(callingKey(ws, id), res);
            // La tarjeta del número (`calling.enabled`) y la bandeja (`workspace.calls`) lo leen de aquí.
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'channels'], exact: true });
            void qc.invalidateQueries({ queryKey: keys.me });
        },
    });
}
