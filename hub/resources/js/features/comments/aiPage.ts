import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { type RefObject, useEffect, useRef } from 'react';
import { wsPath } from '@/api/queries';
import { clashes, rebase } from '@/features/agent/draftForm';
import { normalizeText } from '@/features/channels/commentReplies';
import { api, isApiError } from '@/lib/api';
import { aiBodyFrom, aiFormFrom, type AiFormProblem, aiFormProblems, aiHasWork, type CommentAiForm, type CommentAiLimits, type CommentAiSettings } from './ai';
import { commentKeys } from './api';
import type { CommentNetwork } from './logic';

/*
 * «La IA en los comentarios» (0.86.0, docs/diseno/comentarios-ia.md): cómo habla en redes (`CommentStyle` en el hub) y qué hace en cada
 * cuenta (`CommentAi`), en un solo formulario y una sola petición (`inbox/comments/ai`); «Pruébala» y «Usar como ejemplo». La lógica es
 * pura y no pinta nada; los topes llegan del hub.
 */

export type CommentTone = 'warm' | 'professional' | 'cheerful' | 'direct';
/** `auto`: como escriba la persona. */
export type CommentAddress = 'auto' | 'tu' | 'usted';
export type CommentLength = 'one' | 'short' | 'long';
export type CommentEmojis = 'none' | 'few' | 'some';
/** Qué hace en público con una clase de comentario: da el dato (o agradece, o responde), invita a escribir por privado, lo deja al equipo o calla. */
export type PublicAction = 'answer' | 'invite' | 'team' | 'none';
export type PublicIntent = 'price' | 'buy' | 'info' | 'availability' | 'praise' | 'other';

export const TONES: readonly CommentTone[] = ['warm', 'professional', 'cheerful', 'direct'];
export const ADDRESSES: readonly CommentAddress[] = ['auto', 'tu', 'usted'];
export const LENGTHS: readonly CommentLength[] = ['one', 'short', 'long'];
export const EMOJIS: readonly CommentEmojis[] = ['none', 'few', 'some'];

/** Lo que se puede elegir para cada clase, en el orden de la página (`CommentStyle::ACTIONS`). Una queja siempre es del equipo. */
export const PUBLIC_ACTIONS: readonly [PublicIntent, readonly PublicAction[]][] = [
    ['price', ['answer', 'invite', 'team', 'none']],
    ['buy', ['answer', 'invite', 'team', 'none']],
    ['info', ['answer', 'invite', 'team', 'none']],
    ['availability', ['answer', 'invite', 'team', 'none']],
    ['praise', ['answer', 'team', 'none']],
    ['other', ['answer', 'team', 'none']],
];

/** Las cajas de texto crecen con lo que se escribe: con dos líneas fijas, una respuesta larga quedaba cortada. Su `scroll-mb` deja sitio a lo que flota abajo. */
export const GROWS = 'igr:min-h-16 igr:max-h-60 igr:scroll-mb-32 igr:[field-sizing:content]';

/** Trae algo a la vista si no se ve entero (jsdom no desplaza). */
export const reveal = (el: Element | null) => (el as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'nearest' });

/** Lo que se abre para escribir se ve entero, con su botón. */
export function useShown<T extends HTMLElement>(open: boolean): RefObject<T | null> {
    const box = useRef<T>(null);
    useEffect(() => {
        if (open) reveal(box.current);
    }, [open]);
    return box;
}

/** La barra de guardar sale con la primera letra: si tapa la caja donde se escribe, la sube (como en el estudio del agente). `box`: lo que flota va adentro. */
export function useClearOfBar(box: RefObject<HTMLElement | null>, dirty: boolean): void {
    useEffect(() => {
        const bar = box.current?.firstElementChild;
        const field = document.activeElement;
        if (dirty && bar && field instanceof HTMLTextAreaElement && field.getBoundingClientRect().bottom > bar.getBoundingClientRect().top) reveal(field);
    }, [box, dirty]);
}

/** Lo que muchos negocios prefieren no tocar en público (`comments.ai.avoid.suggestions`). */
export const TOPIC_SUGGESTIONS = ['politics', 'rivals', 'advice', 'orders'] as const;

export interface CommentExample {
    id: string;
    comment: string;
    reply: string;
}

export interface CommentStyle {
    tone: CommentTone;
    linkedin_formal: boolean;
    address: CommentAddress;
    length: CommentLength;
    emojis: CommentEmojis;
    signature: string;
    actions: Record<PublicIntent, PublicAction>;
    topics: string[];
    topic_action: 'team' | 'invite';
    banned: string[];
    examples: CommentExample[];
    use_knowledge: boolean;
}

export interface PageAccount {
    id: string;
    name: string;
    network: CommentNetwork;
    active: boolean;
    /** Desde cuándo llegan sus comentarios (null: falta activarlos). */
    comments_since: string | null;
    settings: CommentAiSettings;
    /** Lo que deja la red: LinkedIn no tiene mensaje privado a quien comentó ni deja ocultar un comentario ajeno. */
    supports: { private: boolean; hide: boolean };
    stats: { days: number; public: number; private: number; review: number; team: number; hidden: number };
}

export interface CommentAiPageLimits extends CommentAiLimits {
    signature: number;
    topics: number;
    topic: number;
    banned: number;
    banned_word: number;
    examples: number;
    example_comment: number;
    example_reply: number;
}

export interface CommentAiPageData {
    /** La huella de lo que se puede cambiar: al guardar tiene que ser la de ahora. */
    version: string;
    style: CommentStyle;
    defaults: CommentStyle;
    accounts: PageAccount[];
    knowledge: { profile: number; faqs: number; documents: number; products: number };
    /** Las cifras y enlaces de cada ejemplo que no están en lo que sabe la IA. */
    examples_unknown: Record<string, string[]>;
    limits: CommentAiPageLimits;
    /** Por qué la IA no está disponible (`AiAvailability`); null = disponible. */
    ai_unavailable: string | null;
    can_edit: boolean;
}

/** Lo que devuelve guardar: lo de ahora y, si Meta no dejó recibir los comentarios de una página, por qué. */
export type SavedPage = CommentAiPageData & { subscription_errors?: Record<string, string> };

export interface TryResult {
    intent: string;
    topic: string | null;
    public: string | null;
    private: string | null;
    outcome: 'answered' | 'review' | 'team' | 'hidden' | 'skipped';
    reason: string | null;
    /** Lo que saldría solo, sin que nadie lo apruebe. */
    sends: { public: boolean; private: boolean };
    sources: { kind: 'post' | 'instructions' | 'profile' | 'library' | 'product' | 'moment'; name: string | null }[];
    /** La IA está apagada en esa cuenta: se probó como si la encendieran. */
    assumed: boolean;
}

/* ---- El formulario ---- */

/** Todo lo que se cambia en la página: la voz a la vista y lo de cada cuenta por su ID. */
export interface PageForm extends CommentStyle {
    accounts: Record<string, CommentAiForm>;
}

/** Las partes que se comparan una por una cuando dos personas guardan a la vez. */
export const PAGE_PARTS: readonly string[] = ['actions', 'accounts'];

export function pageForm(data: Pick<CommentAiPageData, 'style' | 'accounts'>): PageForm {
    return { ...data.style, accounts: Object.fromEntries(data.accounts.map((a) => [a.id, aiFormFrom(a.settings)])) };
}

/** La voz como se guarda: textos sin espacios de más y sin ejemplos en blanco (con `complete`, tampoco los que están a medias). */
function styleBody(form: PageForm, complete = false): CommentStyle {
    const { tone, linkedin_formal, address, length, emojis, actions, topics, topic_action, banned, use_knowledge } = form;
    const examples = form.examples
        .map((e) => ({ id: e.id, comment: e.comment.trim(), reply: e.reply.trim() }))
        .filter((e) => (complete ? e.comment !== '' && e.reply !== '' : e.comment !== '' || e.reply !== ''));
    return { tone, linkedin_formal, address, length, emojis, signature: form.signature.trim(), actions, topics, topic_action, banned, examples, use_knowledge };
}

/** El formulario con la forma en que se guarda: lo que solo cambia de forma no es un cambio. */
export function savedForm(form: PageForm): object {
    return { ...styleBody(form), accounts: Object.fromEntries(Object.entries(form.accounts).map(([id, a]) => [id, aiBodyFrom(a)])) };
}

export interface PageBody {
    version: string;
    style: CommentStyle;
    accounts: ({ id: string } & CommentAiSettings)[];
}

/** Lo que se guarda: la voz y las cuentas que siguen conectadas, con la huella de lo que se está viendo. */
export function saveBody(form: PageForm, data: Pick<CommentAiPageData, 'version' | 'accounts'>): PageBody {
    return {
        version: data.version,
        style: styleBody(form),
        accounts: data.accounts.map((a) => ({ id: a.id, ...aiBodyFrom(form.accounts[a.id] ?? aiFormFrom(a.settings)) })),
    };
}

/** En qué chocan lo que cambié y lo que otra persona guardó entre tanto (`tone`, `actions.price`, `accounts.cha_…`). */
export function overlaps(base: PageForm, form: PageForm, server: PageForm): string[] {
    return clashes(base, form, server, savedForm, PAGE_PARTS);
}

/** Encender la IA en una cuenta. Si todavía no hacía nada, empieza dejando la respuesta para aprobar: nada sale solo sin elegirlo. */
export function turnOn(form: CommentAiForm, enabled: boolean): CommentAiForm {
    return enabled && !aiHasWork(form) ? { ...form, enabled, public: 'review' } : { ...form, enabled };
}

export interface PageProblems {
    accounts: Record<string, AiFormProblem[]>;
    /** Los ejemplos a medias: la parte que les falta. */
    examples: Record<string, 'comment' | 'reply'>;
    any: boolean;
}

export function pageProblems(form: PageForm, data: Pick<CommentAiPageData, 'accounts' | 'limits'>): PageProblems {
    const accounts: PageProblems['accounts'] = {};
    for (const { id } of data.accounts) {
        const account = form.accounts[id];
        const found = account ? aiFormProblems(account, data.limits) : [];
        if (found.length > 0) accounts[id] = found;
    }
    const examples: PageProblems['examples'] = {};
    for (const e of form.examples) {
        const [comment, reply] = [e.comment.trim() !== '', e.reply.trim() !== ''];
        if (comment !== reply) examples[e.id] = comment ? 'reply' : 'comment';
    }
    return { accounts, examples, any: Object.keys(accounts).length + Object.keys(examples).length > 0 };
}

/* ---- Listas y ejemplos ---- */

/** Suma un tema o una palabra: en un renglón, sin repetir (tampoco por una tilde o una mayúscula) y sin pasarse del tope. */
export function addWord(list: string[], text: string, max: number): string[] {
    const word = text.trim().replace(/\s+/g, ' ');
    const key = (w: string) => normalizeText(w) || w;
    return word === '' || list.length >= max || list.some((w) => key(w) === key(word)) ? list : [...list, word];
}

/** Un ejemplo nuevo con su clave, para reconocerlo antes de guardarlo. */
export function newExample(comment = '', reply = ''): CommentExample {
    return { id: Array.from({ length: 10 }, () => 'abcdefghijklmnopqrstuvwxyz0123456789'.charAt(Math.floor(Math.random() * 36))).join(''), comment, reply };
}

/** Las cifras del ejemplo que la IA no sabe (no las va a repetir). El hub las busca al guardar: si el texto cambió, ya no cuentan. */
export function unknownFigures(data: Pick<CommentAiPageData, 'style' | 'examples_unknown'>, example: CommentExample): string[] {
    const saved = data.style.examples.find((e) => e.id === example.id);
    return saved?.comment === example.comment && saved.reply === example.reply ? (data.examples_unknown[example.id] ?? []) : [];
}

/** La firma la pone la app en cada respuesta: dentro de un ejemplo saldría dos veces. */
export function withoutSignature(text: string, signature: string): string {
    const sign = signature.trim();
    return sign !== '' && text.trimEnd().endsWith(sign) ? text.trimEnd().slice(0, -sign.length).trimEnd() : text;
}

/* ---- Así suena ---- */

/** Una respuesta de muestra con lo elegido: el texto es fijo, no gasta IA. */
export function voiceSample(t: TFunction, style: Pick<CommentStyle, 'tone' | 'address' | 'length' | 'emojis' | 'signature'>): string {
    const part = (n: 'one' | 'two' | 'three') => t(`comments.ai.sample.${style.tone}.${style.address === 'usted' ? 'usted' : 'tu'}.${n}`);
    const first = `${part('one')}${style.emojis === 'none' ? '' : ' 😊'}`;
    const text = style.length === 'one' ? first : style.length === 'short' ? `${first} ${part('two')}` : `${first} ${part('two')} ${part('three')}`;
    return `${text}${style.emojis === 'some' ? ' 🙌' : ''}${style.signature.trim() === '' ? '' : `\n${style.signature.trim()}`}`;
}

/** La forma de hablar en una línea: «Cercano, de tú, una o dos frases, un emoji como mucho». */
export function voiceLine(t: TFunction, { tone, address, length, emojis }: Pick<CommentStyle, 'tone' | 'address' | 'length' | 'emojis'>): string {
    return [t(`comments.ai.voice.tones.${tone}`), address === 'auto' ? null : t(`comments.ai.line.address.${address}`), t(`comments.ai.line.length.${length}`), t(`comments.ai.line.emojis.${emojis}`)].filter(Boolean).join(', ');
}

/* ---- Pruébala ---- */

export interface TryInput {
    /** La cuenta donde comentan, o null si todavía no hay ninguna conectada. */
    account: string | null;
    network: CommentNetwork;
    comment: string;
    post: string;
}

/** Lo que se prueba: los ajustes de la pantalla aunque no se hayan guardado. */
export function tryBody(form: PageForm, data: Pick<CommentAiPageData, 'accounts'>, input: TryInput) {
    const found = data.accounts.find((a) => a.id === input.account);
    return {
        style: styleBody(form, true),
        network: found?.network ?? input.network,
        ...(found ? { account: aiBodyFrom(form.accounts[found.id] ?? aiFormFrom(found.settings)) } : {}),
        comment: input.comment.trim(),
        post: input.post.trim() || null,
    };
}

const TEAM_REASONS = ['complaint', 'topic', 'chosen', 'numbers', 'words', 'long', 'refused'];

/** Qué pasaría de verdad con ese comentario: la clave de `comments.ai.try.verdict` y su color. */
export function tryVerdict(result: Pick<TryResult, 'outcome' | 'reason' | 'sends'>): { key: string; tone: 'success' | 'ai' | 'warning' | 'neutral' } {
    const { outcome, sends } = result;
    if (outcome === 'answered') return { key: `answered.${sends.public && sends.private ? 'both' : sends.private ? 'private' : 'public'}`, tone: 'success' };
    if (outcome === 'review') return { key: `review.${sends.private ? 'public' : 'all'}`, tone: 'ai' };
    if (outcome === 'team') return { key: `team.${TEAM_REASONS.includes(result.reason ?? '') ? result.reason : 'other'}`, tone: 'warning' };
    if (outcome === 'hidden') return { key: 'hidden', tone: 'neutral' };
    return { key: `skipped.${result.reason === 'spam' ? 'spam' : 'nothing'}`, tone: 'neutral' };
}

/* ---- La API ---- */

export const commentAiKeys = {
    page: (ws: string) => ['ws', ws, 'comment-ai'] as const,
};

const path = (ws: string) => `${wsPath(ws)}/inbox/comments/ai`;

export function useCommentAiPage(ws: string, enabled = true) {
    return useQuery({ queryKey: commentAiKeys.page(ws), enabled, queryFn: ({ signal }) => api.get<{ data: CommentAiPageData }>(path(ws), signal) });
}

/** Lo que otra persona guardó entre tanto (409), o null si el error es otro. */
export function pageConflict(error: unknown): CommentAiPageData | null {
    return isApiError(error, 'comments_ai_conflict') ? ((error.body as { data?: CommentAiPageData } | null)?.data ?? null) : null;
}

/** Cuántas veces se vuelve a juntar si justo otra persona guardó otra cosa. */
const RETRIES = 2;

/**
 * Guarda lo que cambió (`base` → `form`). Si otra persona guardó entre tanto y no tocó lo mismo, se juntan las dos cosas y se guarda sin
 * preguntar; si tocó lo mismo, falla con el 409 y la pantalla pregunta con cuál se queda (`pageConflict`). Es una sola mutación: así
 * «Guardar y salir» sabe si quedó.
 */
export function useSaveCommentAiPage(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ base, form, data }: { base: PageForm; form: PageForm; data: CommentAiPageData }) => {
            let [mine, now] = [{ base, form }, data];
            for (let left = RETRIES; ; left--) {
                try {
                    return await api.put<{ data: SavedPage }>(path(ws), saveBody(mine.form, now));
                } catch (error) {
                    const other = pageConflict(error);
                    if (other === null) throw error;
                    qc.setQueryData(commentAiKeys.page(ws), { data: other });
                    const theirs = pageForm(other);
                    if (left === 0 || overlaps(mine.base, mine.form, theirs).length > 0) throw error;
                    mine = rebase(mine.base, mine.form, theirs, PAGE_PARTS);
                    now = other;
                }
            }
        },
        onSuccess: (res) => {
            qc.setQueryData(commentAiKeys.page(ws), res);
            // La lista de comentarios dice qué cuentas tienen la IA encendida.
            void qc.invalidateQueries({ queryKey: commentKeys.all(ws) });
        },
    });
}

/** «Pruébala»: no publica, no le escribe a nadie ni guarda nada. */
export function useTryComment(ws: string) {
    return useMutation({ mutationFn: (body: ReturnType<typeof tryBody>) => api.post<{ data: TryResult }>(`${path(ws)}/try`, body) });
}

/** «Usar como ejemplo para la IA»: lo que una persona del equipo respondió en público. */
export function useAddExample(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (comment: string) => api.post<{ data: { added: boolean; total: number } }>(`${wsPath(ws)}/inbox/comments/${comment}/example`, {}),
        onSuccess: () => void qc.invalidateQueries({ queryKey: commentAiKeys.page(ws) }),
    });
}
