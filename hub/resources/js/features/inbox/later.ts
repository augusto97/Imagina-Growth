import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';
import { inboxKeys } from './api';
import type { InboxUpload, MailAddress, SendBody, SendResult } from './types';

/**
 * «Recuérdame» y «Enviar más tarde» (0.32.0, revisión de módulos C7): tipos, consultas y la lógica pura. El hub decide
 * todo lo importante: las horas sugeridas en la zona del negocio, si a esa hora la ventana de 24 h sigue abierta y, al
 * enviarlo, la política de envío y el horario legal del contacto (como un mensaje escrito en ese momento). El
 * recordatorio es solo de quien lo pide; los mensajes programados los ve todo el que ve el chat.
 */

/** «Esta tarde» (0.88.0) solo se ofrece si el hub la manda: a las 4 ya no queda tarde. */
export const LATER_PRESETS = ['in_1h', 'this_afternoon', 'tomorrow_9', 'monday_9'] as const;
export type LaterPresetKey = (typeof LATER_PRESETS)[number];

/** Las horas que se ofrecen: las que mandó el hub y, mientras llegan, las que siempre están. */
export function offeredPresets(data: Pick<LaterData, 'presets'> | undefined): LaterPresetKey[] {
    return LATER_PRESETS.filter((key) => (data ? data.presets.some((p) => p.key === key) : key !== 'this_afternoon'));
}

/** El mismo tope de `ChatReminders::NOTE_MAX`. */
export const REMINDER_NOTE_MAX = 200;

export interface LaterPreset {
    key: LaterPresetKey;
    at: string;
    /** `YYYY-MM-DDTHH:mm` en la hora del negocio. */
    local: string;
}

export interface LaterReminder {
    id: string;
    at: string;
    local: string;
    cancel_on_reply: boolean;
    note: string | null;
}

export interface LaterScheduled {
    id: string;
    type: 'text' | 'media' | 'template';
    at: string;
    local: string;
    status: 'scheduled' | 'sending';
    /** Por qué se corrió la hora, en palabras («Los domingos no salen mensajes comerciales»), o null. */
    waiting: string | null;
    text: string;
    file: { name: string; kind: InboxUpload['kind'] } | null;
    /** Un correo (0.96.0): cuántos archivos más lleva y a quién va en copia. */
    more_files?: number;
    cc?: string[];
    template: string | null;
    keep_ai: boolean;
    /** No sale si el cliente escribe antes (0.84.0). */
    cancel_on_reply: boolean;
    /** Lo que se hace con el chat cuando salga (0.88.0), en palabras. */
    does?: string[];
    by: { id: string; name: string };
    mine: boolean;
}

export interface LaterData {
    presets: LaterPreset[];
    max_days: number;
    timezone: string;
    window: { none: boolean; state: string; expires_at: string | null; templates: boolean };
    reminders: LaterReminder[];
    scheduled: LaterScheduled[];
}

/** La hora elegida y, en un mensaje programado, si no sale cuando el cliente escribe antes (0.84.0). */
export type LaterWhen = ({ preset: LaterPresetKey } | { at: string }) & { cancel_on_reply?: boolean };

/** `when` (hora pasada o lejana), `window` (a esa hora la ventana estará cerrada), `limit`, `invalid` o `gone`. */
export interface LaterRefusal {
    message: string;
    reason: string;
    offer_template: boolean;
}

export type ScheduleBody = LaterWhen &
    ({ type: 'text'; text: string } | { type: 'media'; upload_id: string; text?: string } | { type: 'template'; template_id: string; variables: Record<string, string> }) & {
        keep_ai?: boolean;
        quick_reply_id?: string;
        files?: string[];
        cc?: MailAddress[];
    };

const LOCAL_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/;

export function isLocalDateTime(value: string): boolean {
    return LOCAL_RE.test(value);
}

/** La hora elegida: una sugerida o, con «Otra fecha y hora», la del campo (si está completa). */
export function whenBody(choice: LaterPresetKey | 'custom', custom: string): LaterWhen | null {
    if (choice !== 'custom') return { preset: choice };
    return isLocalDateTime(custom) ? { at: custom } : null;
}

/** Lo que sale del editor: el archivo adjunto (con el texto como pie) o el texto. null si no hay nada. */
export function scheduleBody(
    draft: { text: string; uploadId: string | null; keepAi: boolean; after?: { id: string } | null; /** Un correo (0.96.0): los demás archivos y su copia. */ more?: string[]; cc?: MailAddress[] },
    when: LaterWhen,
): ScheduleBody | null {
    const text = draft.text.trim();
    const keep = { ...(draft.keepAi ? { keep_ai: true } : {}), ...(draft.after ? { quick_reply_id: draft.after.id } : {}), ...(draft.more?.length ? { files: draft.more } : {}), ...(draft.cc?.length ? { cc: draft.cc } : {}) };
    if (draft.uploadId) return { ...when, type: 'media', upload_id: draft.uploadId, ...(text !== '' ? { text } : {}), ...keep };
    if (text === '') return null;
    return { ...when, type: 'text', text, ...keep };
}

/** Una plantilla elegida en el diálogo de plantillas, para la misma hora. */
export function templateScheduleBody(body: Omit<SendBody, 'client_id'>, when: LaterWhen): ScheduleBody | null {
    if (body.type !== 'template' || !body.template_id) return null;
    return { ...when, type: 'template', template_id: body.template_id, variables: body.variables ?? {} };
}

/**
 * Lo que cambió al editar uno programado (0.78.0): la hora solo si eligieron otra, el texto solo si es distinto (una
 * plantilla no lleva) y si se cancela cuando el cliente escribe antes. null si no cambió nada o si el mensaje quedaría vacío.
 */
export function editBody(
    s: Pick<LaterScheduled, 'type' | 'text' | 'local' | 'cancel_on_reply'>,
    text: string,
    when: LaterWhen,
): Partial<{ preset: LaterPresetKey; at: string; text: string; cancel_on_reply: boolean }> | null {
    const clean = text.trim();
    if (s.type === 'text' && clean === '') return null;
    const { cancel_on_reply: cancel = false, ...time } = when;
    const body = {
        ...('at' in time && time.at === s.local ? {} : time),
        ...(s.type !== 'template' && clean !== s.text ? { text: clean } : {}),
        ...(cancel !== s.cancel_on_reply ? { cancel_on_reply: cancel } : {}),
    };
    return Object.keys(body).length > 0 ? body : null;
}

export function reminderBody(when: LaterWhen, cancelOnReply: boolean, note: string): LaterWhen & { cancel_on_reply: boolean; note: string | null } {
    const clean = note.trim().slice(0, REMINDER_NOTE_MAX);
    return { ...when, cancel_on_reply: cancelOnReply, note: clean === '' ? null : clean };
}

/** El rechazo del hub con su motivo (y si conviene ofrecer una plantilla), o null si fue otro error. */
export function refusalOf(error: unknown): LaterRefusal | null {
    if (!isApiError(error) || typeof error.body !== 'object' || error.body === null) return null;
    const body = error.body as Partial<LaterRefusal>;
    if (typeof body.reason !== 'string') return null;
    return { message: typeof body.message === 'string' ? body.message : error.message, reason: body.reason, offer_template: body.offer_template === true };
}

/** Una plantilla que todavía no puede salir (0.84.0, C22): por qué y desde cuándo, y esa hora para dejarla programada. */
export interface NotYet {
    template: string;
    message: string;
    at: string;
}

/** Lo que respondió el hub a una plantilla que tiene que esperar; null si no salió por otra razón. */
export function notYetOf(error: unknown, body: Pick<SendBody, 'type' | 'template_id'>): NotYet | null {
    if (body.type !== 'template' || !body.template_id || !isApiError(error) || typeof error.body !== 'object' || error.body === null) return null;
    const { status, until_local: at } = error.body as Partial<SendResult>;
    return status === 'deferred' && typeof at === 'string' && isLocalDateTime(at) ? { template: body.template_id, message: error.message, at } : null;
}

/** `YYYY-MM-DDTHH:mm` de un instante en una zona horaria (el mínimo del campo de fecha, en la hora del negocio). */
export function zonedLocal(date: Date, timeZone: string): string {
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date);
    const get = (type: string) => parts.find((p) => p.type === type)?.value ?? '00';
    return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`;
}

/** Los límites del campo de fecha: desde ahora hasta `maxDays` días en la hora del negocio. */
export function customRange(now: Date, timeZone: string, maxDays: number): { min: string; max: string } {
    return { min: zonedLocal(now, timeZone), max: zonedLocal(new Date(now.getTime() + maxDays * 86_400_000), timeZone) };
}

/** Qué sale, en una línea: la plantilla, el archivo (con su pie) o el texto. */
export function scheduledWhat(s: Pick<LaterScheduled, 'type' | 'text' | 'file' | 'template'>): { key: string; values: Record<string, string> } {
    if (s.type === 'template') return { key: 'inbox.later.whatTemplate', values: { name: s.template ?? '' } };
    if (s.type === 'media') return { key: s.text !== '' ? 'inbox.later.whatFileText' : 'inbox.later.whatFile', values: { name: s.file?.name ?? '', text: s.text } };
    return { key: 'inbox.later.whatText', values: { text: s.text } };
}

/** La barra solo aparece si hay algo programado en el chat o un recordatorio propio. */
export function hasLater(data: Pick<LaterData, 'reminders' | 'scheduled'> | undefined): boolean {
    return (data?.scheduled.length ?? 0) + (data?.reminders.length ?? 0) > 0;
}

/** Cuántas filas tiene la barra de lo programado: mensajes y recordatorios. */
export function laterRows(data: Pick<LaterData, 'reminders' | 'scheduled'> | undefined): number {
    return (data?.scheduled.length ?? 0) + (data?.reminders.length ?? 0);
}

/** «Enviar más tarde» se ofrece en «Responder» cuando se puede escribir y hay algo para enviar. */
export function canScheduleDraft(o: { note: boolean; canType: boolean; text: string; hasFile: boolean }): boolean {
    return !o.note && o.canType && (o.hasFile || o.text.trim() !== '');
}

export function useLater(ws: string, id: string, enabled = true) {
    return useQuery({
        queryKey: inboxKeys.later(ws, id),
        queryFn: ({ signal }) => api.get<{ data: LaterData }>(`${wsPath(ws)}/inbox/conversations/${id}/later`, signal).then((r) => r.data),
        enabled,
        staleTime: 30_000,
        // Mientras haya algo programado, la barra se pone al día sola (sale, se corre de hora o falla).
        refetchInterval: (q) => (hasLater(q.state.data) ? 60_000 : false),
    });
}

export function useLaterActions(ws: string, id: string) {
    const qc = useQueryClient();
    const base = `${wsPath(ws)}/inbox/conversations/${id}`;
    const settle = () => {
        void qc.invalidateQueries({ queryKey: inboxKeys.later(ws, id) });
        void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) });
    };
    return {
        remind: useMutation({
            mutationFn: (body: ReturnType<typeof reminderBody>) => api.post<{ data: LaterReminder }>(`${base}/reminders`, body).then((r) => r.data),
            onSettled: settle,
        }),
        forget: useMutation({ mutationFn: (reminderId: string) => api.delete(`${base}/reminders/${reminderId}`), onSettled: settle }),
        schedule: useMutation({
            mutationFn: (body: ScheduleBody) => api.post<{ data: { id: string; at: string; local: string; message: string } }>(`${base}/scheduled`, body).then((r) => r.data),
            onSettled: settle,
        }),
        edit: useMutation({
            mutationFn: ({ id: scheduledId, ...body }: { id: string } & NonNullable<ReturnType<typeof editBody>>) =>
                api.patch<{ data: { id: string; at: string; local: string; message: string } }>(`${base}/scheduled/${scheduledId}`, body).then((r) => r.data),
            onSettled: settle,
        }),
        cancel: useMutation({ mutationFn: (scheduledId: string) => api.delete(`${base}/scheduled/${scheduledId}`), onSettled: settle }),
        sendNow: useMutation({
            mutationFn: (scheduledId: string) => api.post<{ data: { status: string; message: string | null } }>(`${base}/scheduled/${scheduledId}/send-now`).then((r) => r.data),
            onSettled: settle,
        }),
    };
}
