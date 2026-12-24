import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useEffectEvent, useMemo, useReducer, useRef, useState } from 'react';
import { useUnsaved } from '@/hooks/useUnsaved';
import { ApiError, apiRequest, isApiError } from '@/lib/api';
import { recall, remember } from '@/lib/tabMemory';
import { createQuote, quoteKeys, quotesPath, refreshAround } from './api';
import { filled, type FormAction, formReducer, fromData, newDraftId, problems, type QuoteForm, signature, toData } from './form';
import { NEW_PARAM, OPEN_PARAM } from './open';
import type { QuoteDetail, QuoteFor } from './types';

/*
 * Que no se pierda lo que se escribe en una cotización (0.92.0). Un borrador se guarda solo, casi un segundo después del último cambio, de a una
 * petición: lo que se escriba mientras tanto va en la siguiente. Una que el cliente ya tiene se guarda con su botón. En los dos casos:
 *
 * - Lo que falte por guardar queda en la pestaña (`tabMemory`): una recarga o una sesión vencida no lo borran.
 * - Sin conexión se reintenta solo. Repetir no hace dos: la nueva lleva siempre el mismo `client_id`, y si el hub ya tenía lo que mandamos (se
 *   perdió la respuesta), no es un conflicto.
 * - Si otra persona la cambió, no se guarda encima: `conflict` trae cómo quedó y qué cambiaría.
 *
 * Lo que se propone al empezar no cuenta como escrito: cerrar sin tocar nada no deja un borrador.
 */

export type SaveState = { kind: 'idle' | 'saving' | 'saved' | 'blocked' | 'offline' } | { kind: 'failed'; message: string; reason: string | null };

export interface Conflict {
    quote: QuoteDetail;
    changes: string[];
}

/** Lo que dijo el hub de un campo: `lines` por renglón. */
export interface ServerProblems {
    lines: Record<string, Record<string, string>>;
    fields: Record<string, string>;
}

const TYPING_MS = 900;
const COPY_MS = 400;
const RETRY_MS = [4_000, 10_000, 30_000] as const;
const NONE: ServerProblems = { lines: {}, fields: {} };

/** Lo que queda en la pestaña. */
interface Kept {
    form: QuoteForm;
    client: string;
    quote: { id: string; revision: number } | null;
}

/** Lo que se estaba escribiendo en esa misma cotización y no se alcanzó a guardar. */
export function keptDraft(memo: string): Kept | null {
    const kept = recall(memo) as Partial<Kept> | null;
    return kept !== null && typeof kept === 'object' && kept.form !== undefined && Array.isArray(kept.form.lines) && typeof kept.client === 'string' ? (kept as Kept) : null;
}

export interface DraftOptions {
    ws: string;
    /** Para quién es, si todavía no existe. */
    target: QuoteFor | null;
    quote: QuoteDetail | null;
    initial: QuoteForm;
    /** El cliente ya la tiene: se guarda con un botón. */
    explicit: boolean;
    /** Dónde queda la copia en la pestaña. */
    memo: string;
    /** Se guardó al cerrar la hoja. */
    onLeft?: (saved: QuoteDetail | null) => void;
}

export function useQuoteDraft({ ws, target, quote: opened, initial, explicit, memo, onLeft }: DraftOptions) {
    const qc = useQueryClient();
    const [kept] = useState(() => keptDraft(memo));
    const [form, dispatch] = useReducer(formReducer, kept?.form ?? initial, (first) => formReducer(first, { type: 'set', patch: {} }));
    const [touched, setTouched] = useState(kept !== null);
    const [quote, setQuote] = useState(opened);
    const [state, setState] = useState<SaveState>({ kind: 'idle' });
    const [conflict, setConflict] = useState<Conflict | null>(null);
    const [server, setServer] = useState(NONE);
    const [saved, setSaved] = useState(() => signature(initial));

    const now = useMemo(() => signature(form), [form]);
    const wrong = useMemo(() => problems(form), [form]);
    const dirty = touched && now !== saved;

    /** Lo último, para lo que corre después de que se pintó: guardar, los relojes y el cierre. Para quién es no cambia mientras está abierta. */
    const at = useRef({ target, form, quote, saved, dirty, client: kept?.client ?? newDraftId(), ids: new Map<string, string>(), sent: new Map<string, string[]>(), left: false });
    useEffect(() => {
        Object.assign(at.current, { form, dirty });
    }, [form, dirty]);
    // La revisión de la copia: si alguien la cambió mientras tanto, el hub lo dice al guardar.
    useEffect(() => {
        const a = at.current;
        if (kept?.quote && a.quote?.id === kept.quote.id) a.quote = { ...a.quote, revision: kept.quote.revision };
    }, [kept]);

    const put = useCallback((next: QuoteDetail) => {
        at.current.quote = next;
        setQuote(next);
        qc.setQueryData(quoteKeys.detail(ws, next.id), next);
    }, [qc, ws]);
    const settled = useCallback((sig: string) => {
        at.current.saved = sig;
        setSaved(sig);
    }, []);

    /** Una ida al hub. `again`: quedó guardado algo de antes y falta mandar lo de ahora. */
    const attempt = useCallback(
        async (keepalive: boolean): Promise<QuoteDetail | null | 'again'> => {
            const a = at.current;
            const lines = filled(a.form);
            const sig = signature(a.form);
            if (a.quote !== null && sig === a.saved) {
                remember(memo, null);
                setState((s) => (s.kind === 'saving' ? { kind: 'saved' } : s));
                return a.quote;
            }
            if (problems(a.form).count > 0) {
                setState({ kind: 'blocked' });
                return null;
            }
            const data = toData(a.form);
            // Los que ya tienen identificador aunque todavía no se haya pintado.
            const body = { ...data, lines: data.lines.map((l, i) => ({ ...l, id: l.id ?? a.ids.get(lines[i]?.key ?? '') ?? null })) };
            setState({ kind: 'saving' });
            setServer(NONE);
            const keys = lines.map((l) => l.key);
            a.sent.set(sig, keys);
            const was = a.quote;
            /** Lo que quedó guardado: cada renglón se queda con el identificador que le dio el hub. */
            const took = (next: QuoteDetail, of: string[]) => {
                next.input.lines.forEach((l, i) => {
                    const key = of[i];
                    if (key !== undefined && l.id !== null) a.ids.set(key, l.id);
                });
                put(next);
                dispatch({ type: 'saved', keys: of, ids: next.input.lines.map((l) => l.id), catalog: next.lines });
            };
            try {
                const next = was !== null ? (await apiRequest<{ quote: QuoteDetail }>(`${quotesPath(ws)}/${was.id}`, { method: 'PUT', body: { ...body, revision: was.revision }, keepalive })).quote
                    : a.target !== null ? await createQuote(ws, { ...a.target, ...body, client_id: a.client }, keepalive)
                    : null;
                if (next === null) return null;
                took(next, keys);
                // La primera pudo haber llegado antes con otra cosa escrita (se perdió la respuesta): lo de ahora se manda enseguida.
                const other = was === null && signature(fromData(next.input)) !== sig;
                settled(other ? '' : sig);
                if (other) return 'again';
                if (signature(at.current.form) === sig) remember(memo, null);
                setState({ kind: 'saved' });
                return next;
            } catch (error) {
                if (!(error instanceof ApiError)) throw error;
                const reply = (error.body ?? {}) as { reason?: string; quote?: QuoteDetail; changes?: string[] };
                if (error.status === 409 && reply.quote) {
                    const theirs = signature(fromData(reply.quote.input));
                    const ours = a.sent.get(theirs);
                    if (ours !== undefined) {
                        // Era nuestro: se guardó y la respuesta no llegó.
                        took(reply.quote, ours);
                        settled(theirs);
                        return 'again';
                    }
                    setConflict({ quote: reply.quote, changes: reply.changes ?? [] });
                    setState({ kind: 'blocked' });
                } else if (error.status === 0 || error.status >= 500 || error.status === 429 || error.status === 419) {
                    setState({ kind: 'offline' });
                } else if (Object.keys(error.fieldErrors).length > 0) {
                    setServer(byLine(error.fieldErrors, keys));
                    setState({ kind: 'blocked' });
                } else {
                    setState({ kind: 'failed', message: error.message, reason: reply.reason ?? null });
                }
                return null;
            }
        },
        [memo, put, settled, ws],
    );

    const running = useRef<Promise<QuoteDetail | null> | null>(null);
    /** Guarda lo que haya escrito y devuelve cómo quedó; null si no se pudo (`state`, `wrong` y `conflict` dicen por qué). */
    const save = useCallback(
        async (keepalive = false): Promise<QuoteDetail | null> => {
            while (running.current !== null) await running.current;
            const all = async () => {
                let done = await attempt(keepalive);
                while (done === 'again') done = await attempt(keepalive);
                return done;
            };
            const mine = all();
            running.current = mine;
            try {
                return await mine;
            } finally {
                running.current = null;
            }
        },
        [attempt],
    );

    const waiting = state.kind === 'offline';
    const retries = useRef(0);
    useEffect(() => {
        if (state.kind === 'saved') retries.current = 0;
    }, [state.kind]);
    const auto = !explicit && dirty && conflict === null && wrong.count === 0 && state.kind !== 'saving' && state.kind !== 'failed' && Object.keys(server.fields).length + Object.keys(server.lines).length === 0;
    useEffect(() => {
        if (!auto) return undefined;
        const wait = waiting ? (RETRY_MS[Math.min(retries.current, RETRY_MS.length - 1)] ?? 30_000) : TYPING_MS;
        const timer = setTimeout(() => {
            if (waiting) retries.current += 1;
            void save();
        }, wait);
        const back = () => void save();
        if (waiting) window.addEventListener('online', back);
        return () => {
            clearTimeout(timer);
            window.removeEventListener('online', back);
        };
    }, [auto, now, save, waiting]);

    // La copia de la pestaña: lo escrito que todavía no está en el hub.
    useEffect(() => {
        if (!dirty) return undefined;
        const timer = setTimeout(() => {
            const a = at.current;
            remember(memo, { form: a.form, client: a.client, quote: a.quote ? { id: a.quote.id, revision: a.quote.revision } : null } satisfies Kept);
        }, COPY_MS);
        return () => clearTimeout(timer);
    }, [dirty, form, memo, quote]);

    const edit = useCallback((action: FormAction) => {
        setTouched(true);
        setServer((s) => (s === NONE ? s : without(s, action)));
        setState((s) => (s.kind === 'failed' ? { kind: 'idle' } : s));
        dispatch(action);
    }, []);

    /** Se cierra: un borrador a medias se guarda solo, sin hacer esperar a nadie. */
    const leave = useEffectEvent(() => {
        const a = at.current;
        if (a.left || explicit || !a.dirty || conflict !== null || problems(a.form).count > 0) return;
        a.left = true;
        void save(true).then((done) => {
            a.left = false;
            refreshAround(qc, ws);
            onLeft?.(done);
        });
    });
    useEffect(() => () => leave(), []);
    useEffect(() => {
        const hide = () => {
            if (at.current.dirty && !explicit) void save(true);
        };
        window.addEventListener('pagehide', hide);
        return () => window.removeEventListener('pagehide', hide);
    }, [explicit, save]);

    const stuck = !explicit && dirty && (wrong.count > 0 || conflict !== null);
    const letGo = useUnsaved((explicit && dirty) || stuck, explicit ? () => save().then((q) => q !== null) : undefined, { within: [OPEN_PARAM, NEW_PARAM] });

    return {
        form,
        quote,
        /** Lo que hace la persona. */
        edit,
        /** Lo que se propone solo: no cuenta como escrito. */
        offer: dispatch,
        save,
        state,
        touched,
        dirty,
        /** Cerrar ahora perdería algo: la hoja pregunta. */
        atRisk: (explicit && dirty) || stuck,
        wrong,
        server,
        /** Se recuperó lo que quedó en la pestaña. */
        restored: kept !== null,
        conflict,
        resolve: useCallback(
            (choice: 'mine' | 'theirs') => {
                if (conflict === null) return;
                const mine = at.current.form;
                put(conflict.quote);
                setConflict(null);
                if (choice === 'mine') {
                    settled(signature(fromData(conflict.quote.input)));
                    setState({ kind: 'idle' });
                    void save();
                    return;
                }
                const theirs = fromData(conflict.quote.input, conflict.quote.lines);
                dispatch({ type: 'replace', form: theirs });
                settled(signature(theirs));
                remember(memo, null);
                setState({ kind: 'saved' });
                return () => edit({ type: 'replace', form: mine });
            },
            [conflict, edit, memo, put, save, settled],
        ),
        /** Lo que no se guardó se bota porque la persona lo dijo. */
        discard: useCallback(() => {
            at.current.dirty = false;
            remember(memo, null);
            letGo();
        }, [letGo, memo]),
        /** El hub la dejó de otra forma (se mandó, se copió el enlace). */
        adopt: put,
    };
}

export type QuoteDraft = ReturnType<typeof useQuoteDraft>;

/** «lines.2.price» → el renglón que se mandó en ese lugar. */
function byLine(errors: Record<string, string>, keys: string[]): ServerProblems {
    const out: ServerProblems = { lines: {}, fields: {} };
    for (const [field, message] of Object.entries(errors)) {
        const [, index, name] = /^lines\.(\d+)\.(\w+)$/.exec(field) ?? [];
        const key = index !== undefined ? keys[Number(index)] : undefined;
        if (key !== undefined && name !== undefined) out.lines[key] = { ...out.lines[key], [name]: message };
        else out.fields[field] = message;
    }
    return out;
}

/** Lo que se está corrigiendo deja de estar en rojo. */
function without(s: ServerProblems, action: FormAction): ServerProblems {
    if (action.type === 'line') {
        const lines = Object.fromEntries(Object.entries(s.lines).filter(([key]) => key !== action.key));
        return { ...s, lines };
    }
    if (action.type !== 'set') return s;
    return { ...s, fields: Object.fromEntries(Object.entries(s.fields).filter(([field]) => !(field in action.patch))) };
}

export const isGone = (error: unknown): boolean => isApiError(error) && (error.status === 404 || error.status === 410);
