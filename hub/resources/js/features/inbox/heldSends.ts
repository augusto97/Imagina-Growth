import { type QueryClient, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { useEffect, useMemo, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { wsPath } from '@/api/queries';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { inboxKeys } from './api';
import { afterBody, type AfterSend, afterSendOf, useReplySteps, withWaits } from './bulk/afterSend';
import type { ComposerQuote } from './chatBus';
import { composerFree, returnToComposer } from './composerBack';
import type { ComposerFile } from './ComposerFiles';
import { dropHeld, freePreviews, type Held, heldFile, heldIn, heldOf, inOrder, patchHeld, putHeld, sameItems, uploadsOf } from './held';
import { newClientId } from './lib';
import { useChatPrefs } from './prefs';
import { arrivedIds } from './sending';
import type { ChatMessage, ConversationDetail, HeldData, HeldItem, QuickReply } from './types';
import { tellUnsentElsewhere, unsentReason } from './unsent';

/*
 * El recorrido de un envío que se puede deshacer (0.88.0): se guarda en el hub, a los 5 o 10 segundos esta pantalla lo suelta y, si se
 * deshace antes, vuelve al editor. Todo se repite hasta saber qué pasó: guardarlo, soltarlo y deshacerlo llevan el mismo `client_id` y el
 * hub no los hace dos veces. Con el hub no se adivina: el texto vuelve al editor solo cuando el hub dijo que no salió, y si esta pantalla
 * se cierra o se queda sin señal, el hub lo manda por su cuenta unos segundos después.
 */

/** Lo que el hub recibe junto como mucho (`HeldSends::MAX_ITEMS`). */
const MAX_ITEMS = 12;
/** Lo mínimo que espera el hub; la pantalla lo puede soltar antes. */
const MIN_SECONDS = 5;
/** Un navegador solo sigue mandando lo de una página que se cierra si pesa menos de 64 KB. */
const KEEPALIVE_BYTES = 60_000;
/** Una petición colgada por mala señal se suelta para poder repetirla. */
const TRY_MS = 15_000;
/** Lo que se insiste en guardarlo después de la espera, antes de decir que no salió. */
const SAVE_MORE_MS = 4_000;
/** Lo que se insiste en saber cómo terminó uno que el hub ya tiene (`HeldSends::GIVE_UP_MINUTES`). */
const GIVE_UP_MS = 15 * 60_000;

/** De qué chat es y cómo contarle a la persona lo que pasa, aunque ya esté en otro. */
interface HeldHub {
    ws: string;
    chat: string;
    qc: QueryClient;
    t: TFunction;
    name: string;
    /** Lo que además hizo la respuesta rápida, con «Deshacer». */
    tell: ReturnType<typeof useReplySteps>['tell'];
    open: () => void;
}

/** Lo que no se ve de cada envío. */
interface Trip {
    hub: HeldHub;
    /** Hasta cuándo se puede deshacer. */
    due: number;
    seconds: number;
    timer?: number;
    /** ¿Le llegó al hub? Termina en false si lo rechazó, no se supo o se deshizo antes. */
    saved: Promise<boolean>;
    /** Ya se le mandó al hub al menos una vez: solo él sabe si salió. */
    asked: boolean;
    /** Se volvió a enviar uno que no se supo cómo terminó. */
    again?: boolean;
    /** Deja de guardarlo. */
    stop: AbortController;
}

const trips = new Map<string, Trip>();
/** Los que ya terminaron: el chat puede traer todavía una copia de antes. */
const finished = new Set<string>();

const pause = (ms: number) => new Promise<void>((resolve) => window.setTimeout(resolve, ms));
const retryIn = (n: number) => Math.min(1000 * 2 ** n, 5000);

/** El hub dijo que no, y repetirlo igual no cambia nada (no lo es un «espera un momento»: 429). */
const refused = (e: unknown): boolean => isApiError(e) && e.status >= 400 && e.status < 500 && ![408, 419, 429].includes(e.status);

async function ask(trip: Trip, path: string, body: object, stop?: AbortSignal): Promise<HeldData> {
    const limit = new AbortController();
    const cut = () => limit.abort(new DOMException('', 'TimeoutError'));
    const timer = window.setTimeout(cut, TRY_MS);
    stop?.addEventListener('abort', cut);
    try {
        const { data } = await api.post<{ data: HeldData }>(`${wsPath(trip.hub.ws)}/inbox/conversations/${trip.hub.chat}/held${path}`, body, {
            signal: limit.signal,
            keepalive: new TextEncoder().encode(JSON.stringify(body)).length < KEEPALIVE_BYTES,
        });
        return data;
    } finally {
        window.clearTimeout(timer);
        stop?.removeEventListener('abort', cut);
    }
}

function refresh({ qc, ws, chat }: HeldHub): void {
    void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, chat) });
    void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
}

function end(id: string): void {
    window.clearTimeout(trips.get(id)?.timer);
    trips.delete(id);
    finished.add(id);
}

/** Lo que hace con el chat la respuesta rápida que se usó, según la lista. Sin la lista a mano, solo cuál es. */
function afterOf({ qc, ws }: HeldHub, id: string | null | undefined): AfterSend | null {
    if (!id) return null;
    const reply = qc.getQueryData<{ data: QuickReply[] }>(inboxKeys.replies(ws))?.data.find((r) => r.id === id);
    return reply ? afterSendOf(reply) : { id, does: [], user: null };
}

/** Lo mismo como un envío nuevo: el de antes quedó deshecho en el hub y ese ya no sale nunca. */
function renewed(h: Held): Held {
    const items = h.items.map((i) => ({ ...i, client_id: newClientId() }));
    return { ...h, clientId: items[0]?.client_id ?? newClientId(), items };
}

function fail(id: string, trip: Trip, why: string, kept: boolean | null, left: HeldItem[] = []): void {
    const { hub } = trip;
    const reason = withWaits(why, heldOf(hub.chat, id)?.after, hub.t);
    window.clearTimeout(trip.timer);
    patchHeld(hub.chat, id, { state: 'failed', reason, kept, at: new Date().toISOString(), ...(left.length > 0 ? { items: left } : {}) });
    tellUnsentElsewhere(hub.chat, { t: hub.t, name: hub.name, reason, open: hub.open });
}

/** Anota lo que dijo el hub. True: ya terminó. */
function settle(id: string, trip: Trip, data: HeldData): boolean {
    const { hub } = trip;
    switch (data.status) {
        case 'sent':
            if (data.steps || heldOf(hub.chat, id)?.after) hub.tell(data.steps ?? null, true);
            patchHeld(hub.chat, id, { state: 'sent', reason: null, seen: hub.qc.getQueryData<ConversationDetail>(inboxKeys.detail(hub.ws, hub.chat))?.messages ?? [] });
            end(id);
            refresh(hub);
            return true;
        case 'undone': // en otra pestaña
            dropHeld(hub.chat, id);
            end(id);
            return true;
        case 'failed':
            fail(id, trip, data.problem?.message || hub.t('inbox.unsent.server'), true, data.items);
            refresh(hub);
            return true;
        default:
            return false;
    }
}

/** Lo guarda en el hub. Con mala señal insiste mientras dura la espera y un poco más: es el mismo envío y no se repite. */
async function save(id: string, trip: Trip): Promise<boolean> {
    const { hub } = trip;
    for (let n = 0; ; n += 1) {
        const h = heldOf(hub.chat, id);
        if (trips.get(id) !== trip || !h || (h.state !== 'waiting' && h.state !== 'going')) return false;
        trip.asked = true;
        try {
            const items = h.items.map(({ upload, uploads = [], cc = [], ...item }) => ({
                type: item.type,
                client_id: item.client_id,
                ...(item.text ? { text: item.text } : {}),
                ...(item.reply_to ? { reply_to: item.reply_to } : {}),
                ...(item.location ? { location: item.location } : {}),
                ...(upload ? { upload_id: upload.id } : {}),
                ...(uploads.length > 0 ? { files: uploads.map((u) => u.id) } : {}),
                ...(cc.length > 0 ? { cc } : {}),
            }));
            const data = await ask(trip, '', { client_id: id, seconds: trip.seconds, items, ...(h.keepAi ? { keep_ai: true } : {}), ...afterBody(h.after) }, trip.stop.signal);
            if (data.status === 'undone' && trip.again) {
                // Se había deshecho y no se alcanzó a saber: lo que se vuelve a enviar es otro.
                dropHeld(hub.chat, id, false);
                end(id);
                start(hub, renewed(h), Math.max(0, trip.due - Date.now()) / 1000);
                return false;
            }
            patchHeld(hub.chat, id, { kept: true });
            // Uno repetido puede ir más adelante: ya salió, o no pudo. Si se está deshaciendo, lo dice esa respuesta.
            if (heldOf(hub.chat, id)?.state !== 'undoing') settle(id, trip, data);
            return true;
        } catch (e) {
            if (heldOf(hub.chat, id)?.state === 'undoing') return false;
            if (refused(e) || Date.now() > trip.due + SAVE_MORE_MS) {
                fail(id, trip, unsentReason(e, hub.t), refused(e) ? false : null);
                return false;
            }
        }
        await pause(retryIn(n));
    }
}

/** Se acabó la espera: sale. */
async function letGo(id: string, trip: Trip): Promise<void> {
    if (trips.get(id) !== trip || heldOf(trip.hub.chat, id)?.state !== 'waiting') return;
    patchHeld(trip.hub.chat, id, { state: 'going' });
    if (await trip.saved) await carry(id, trip);
}

/** Lo suelta y pregunta hasta saber cómo terminó. `again`: «Volver a enviar» uno que el hub no pudo mandar. */
async function carry(id: string, trip: Trip, again = false): Promise<void> {
    const { hub } = trip;
    for (let n = 0; trips.get(id) === trip && heldOf(hub.chat, id)?.state === 'going'; n += 1) {
        try {
            const data = await ask(trip, `/${id}/release`, again ? { again: true } : {});
            again = false;
            if (settle(id, trip, data)) return;
        } catch (e) {
            if (isApiError(e, 'not_found') || Date.now() > trip.due + GIVE_UP_MS) {
                fail(id, trip, unsentReason(e, hub.t), null);
                return;
            }
            if (refused(e)) {
                // Esta pantalla ya no puede preguntar (se cerró la sesión, cambió su permiso): el hub lo manda igual y el chat lo dirá.
                dropHeld(hub.chat, id);
                end(id);
                refresh(hub);
                return;
            }
        }
        await pause(retryIn(n));
    }
}

/** Le pide al hub que no salga, hasta saber qué pasó. Null si no se pudo (ya quedó dicho en el chat). */
async function askBack(id: string, trip: Trip): Promise<HeldData | null> {
    const until = Date.now() + GIVE_UP_MS;
    for (let n = 0; ; n += 1) {
        try {
            return await ask(trip, `/${id}/undo`, {});
        } catch (e) {
            if (refused(e) || Date.now() > until) {
                fail(id, trip, unsentReason(e, trip.hub.t), null);
                return null;
            }
        }
        await pause(retryIn(n));
    }
}

/** Lo que vuelve: al editor o, si ahora no lo puede recibir (hay una nota a medias), se queda en el chat sin salir. */
function giveBack(trip: Trip, h: Held): void {
    const { hub } = trip;
    const files = h.items.flatMap((i) => uploadsOf(i).map((u) => heldFile(u, h.files)));
    const after = h.after?.does.length === 0 ? afterOf(hub, h.after.id) : h.after;
    const placed = returnToComposer(hub.chat, {
        text: h.items.flatMap((i) => i.text || []).join('\n'),
        files,
        place: h.items.find((i) => i.location !== null)?.location ?? null,
        quote: h.items.some((i) => i.reply_to !== null) ? h.quote : null,
        cc: h.items.flatMap((i) => i.cc ?? []),
        after: after?.does.length === 0 ? null : after, // no se puede decir qué haría: mejor que la vuelva a elegir
    });
    dropHeld(hub.chat, h.clientId, false);
    if (placed) return;
    const next = renewed(h);
    putHeld(hub.chat, { ...next, files, after, state: 'failed', reason: withWaits(hub.t('inboxSend.undone'), after, hub.t), kept: false, at: new Date().toISOString(), seen: null });
    trips.set(next.clientId, { ...trip, asked: false, again: false, saved: Promise.resolve(false) });
}

/**
 * «Deshacer», o «Editar» y «Quitar» uno que no salió. Nada vuelve al editor sin que el hub diga que no salió ni va a salir; si nunca se
 * le alcanzó a mandar, no hace falta preguntarle.
 */
async function takeBack(chat: string, id: string, to: 'composer' | 'nowhere'): Promise<void> {
    const trip = trips.get(id);
    const h = heldOf(chat, id);
    if (!trip || !h || (h.state !== 'waiting' && h.state !== 'failed')) return;
    // Para corregir uno que no salió hay tiempo: primero se termina la nota. Deshacer no espera.
    if (h.state === 'failed' && to === 'composer' && !composerFree(chat)) {
        toast.info(trip.hub.t('inbox.unsent.noteFirst'));
        return;
    }
    window.clearTimeout(trip.timer);
    patchHeld(chat, id, { state: 'undoing', reason: null });
    trip.stop.abort();
    let { items } = h;
    if (trip.asked && h.kept !== false) {
        const data = await askBack(id, trip);
        if (data === null) return;
        if (data.status !== 'undone') {
            toast.info(trip.hub.t('inboxSend.tooLate'));
            patchHeld(chat, id, { state: 'going' });
            if (!settle(id, trip, data)) void carry(id, trip);
            return;
        }
        if (data.items.length > 0) items = data.items;
    }
    end(id);
    if (to === 'composer') giveBack(trip, { ...h, items });
    else dropHeld(chat, id);
}

function start(hub: HeldHub, item: Held, seconds: number, again = false): void {
    const id = item.clientId;
    putHeld(hub.chat, { ...item, state: 'waiting', reason: null, at: new Date().toISOString(), seen: null });
    const trip: Trip = { hub, seconds: Math.max(MIN_SECONDS, seconds), due: Date.now() + seconds * 1000, saved: Promise.resolve(false), asked: false, again, stop: new AbortController() };
    trips.set(id, trip);
    finished.delete(id);
    trip.saved = inOrder(hub.chat, () => save(id, trip));
    trip.timer = window.setTimeout(() => void letGo(id, trip), seconds * 1000);
}

function retry(chat: string, id: string, seconds: number): void {
    const trip = trips.get(id);
    const h = heldOf(chat, id);
    if (!trip || h?.state !== 'failed') return;
    if (h.kept !== true) {
        start(trip.hub, h, seconds, h.kept === null);
        return;
    }
    trip.due = Date.now();
    putHeld(chat, { ...h, state: 'going', reason: null, at: new Date().toISOString() });
    void carry(id, trip, true);
}

/** No se supo si llegó: se cortó la conexión. */
const unknown = (h: Held | undefined): boolean => h?.state === 'failed' && h.kept === null;

/** Lo que trae el chat: lo que el hub tiene de uno mismo y esta pantalla no sabía (se recargó o es otra pestaña) o que no pudo salir. */
function adopt(hub: HeldHub, list: readonly HeldData[], messages: readonly ChatMessage[]): void {
    // Parecía que no había salido, y el chat lo trae (también si se volvió a enviar desde otra pestaña).
    const arrived = arrivedIds(messages);
    for (const h of heldIn(hub.chat).filter((x) => x.state === 'failed' && x.items.every((i) => arrived.has(i.client_id)))) {
        dropHeld(hub.chat, h.clientId);
        end(h.clientId);
    }
    for (const data of list) {
        const id = data.client_id;
        const known = heldOf(hub.chat, id);
        const trip = trips.get(id);
        if (finished.has(id)) continue;
        if (known && !unknown(known)) {
            if (trip && data.status === 'failed' && (known.state === 'waiting' || known.state === 'going')) settle(id, trip, data);
            continue;
        }
        const cited = data.items.find((i) => i.reply_to !== null)?.reply_to ?? null;
        const quoted = messages.find((m) => m.id === cited);
        const after = known?.after ?? afterOf(hub, data.quick_reply_id);
        const next: Trip = { hub, seconds: MIN_SECONDS, due: Date.now() + data.release_in, saved: Promise.resolve(true), asked: true, stop: new AbortController() };
        trips.set(id, next);
        putHeld(hub.chat, {
            clientId: id, items: data.items, files: known?.files ?? [], keepAi: data.keep_ai, after, at: data.at, kept: true, seen: null,
            quote: known?.quote ?? (cited === null ? null : { id: cited, direction: quoted?.direction ?? 'in', type: quoted?.type ?? 'text', text: quoted?.text ?? null }),
            state: data.status === 'held' ? 'waiting' : data.status === 'failed' ? 'failed' : 'going',
            reason: data.status === 'failed' ? withWaits(data.problem?.message || hub.t('inbox.unsent.server'), after, hub.t) : null,
        });
        if (data.status === 'held') next.timer = window.setTimeout(() => void letGo(id, next), data.release_in);
        else if (data.status === 'releasing') void carry(id, next);
    }
}

// Al cerrar la pestaña, lo que esperaba su turno para guardarse se manda ya.
if (typeof window !== 'undefined') {
    window.addEventListener('pagehide', () => trips.forEach((trip, id) => (trip.asked || heldOf(trip.hub.chat, id)?.state !== 'waiting' ? undefined : void save(id, trip))));
}

export interface HeldDraft {
    items: HeldItem[];
    files: ComposerFile[];
    quote: ComposerQuote | null;
    keepAi: boolean;
    /** Lo que se hace con el chat cuando salga todo. */
    after: AfterSend | null;
}

export type HeldAction = 'undo' | 'retry' | 'edit' | 'remove';

/** Mandar con la espera y qué hacer con lo que está esperando. Las funciones son estables: las burbujas van memorizadas. */
export interface HeldSends {
    hold: (draft: HeldDraft) => void;
    act: (clientId: string, action: HeldAction) => void;
    /** Deshace el último que todavía se puede; false si no hay. */
    undoLast: () => boolean;
}

export function useHeldSends(c: ConversationDetail, name: string): HeldSends {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const navigate = useNavigate();
    const chat = c.id;
    const { tell } = useReplySteps(c);
    const now: HeldHub = { ws: workspace.id, chat, qc, t, name, tell, open: () => void navigate(`/w/${workspace.id}/bandeja/${chat}`) };
    const hub = useRef(now);
    useEffect(() => {
        hub.current = now;
    });
    const { held, messages } = c;
    useEffect(() => adopt(hub.current, held ?? [], messages), [held, messages]);
    return useMemo(
        () => ({
            hold: ({ items, files, quote, keepAi, after }) => {
                const seconds = useChatPrefs.getState().undoSeconds;
                for (let from = 0; from < items.length; from += MAX_ITEMS) {
                    const own = items.slice(from, from + MAX_ITEMS);
                    // Lo mismo que no se supo si llegó: es el mismo envío.
                    const again = heldIn(chat).find((h) => unknown(h) && sameItems(h.items, own));
                    const mine = files.filter((f) => own.some((i) => uploadsOf(i).some((u) => u.id === f.upload?.id)));
                    if (again) freePreviews(mine);
                    const fresh: Held = { clientId: own[0]?.client_id ?? newClientId(), items: own, files: mine, quote: from === 0 ? quote : null, keepAi, after: from + MAX_ITEMS < items.length ? null : after, at: '', state: 'waiting', reason: null, kept: null, seen: null };
                    start(hub.current, again ?? fresh, seconds, again !== undefined);
                }
            },
            act: (clientId, action) => {
                if (action === 'retry') retry(chat, clientId, useChatPrefs.getState().undoSeconds);
                else void takeBack(chat, clientId, action === 'remove' ? 'nowhere' : 'composer');
            },
            undoLast: () => {
                const last = heldIn(chat).findLast((h) => h.state === 'waiting');
                if (last) void takeBack(chat, last.clientId, 'composer');
                return last !== undefined;
            },
        }),
        [chat],
    );
}
