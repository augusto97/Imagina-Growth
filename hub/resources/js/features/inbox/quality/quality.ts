import type { Resolution } from '@/features/agent/quality';

/*
 * «Métricas → Calidad» (0.88.0, docs/diseno/equipo-en-orden.md §7): cómo atiende cada persona, para ayudarle y no para compararla. Aquí, lo
 * que manda el hub (`TeamQualityController`) y qué se está viendo, que vive en la dirección.
 */

export interface TopicScore {
    id: string;
    name: string;
    chats: number;
    average: number;
    /** Cuántas de sus notas son bajas. */
    low: number;
}

export interface PersonQuality {
    id: string;
    name: string;
    me: boolean;
    chats: number;
    /** null con menos de `min_chats`: uno solo pesaría demasiado. */
    average: number | null;
    low: number;
    excluded: number;
    good: TopicScore[];
    help: TopicScore[];
}

/** La nota de un chat. Lo que quien la pide no puede ver llega en null, y `can` dice qué puede hacer con ella. */
export interface ScoreRow {
    id: string;
    at: string;
    person: { id: string; name: string | null; me: boolean; member: boolean } | null;
    score: number | null;
    low: boolean;
    reason: string | null;
    resolution: Resolution | null;
    topic: string | null;
    /** El mensaje del chat que explica la nota, tal como se dijo. */
    quote: { id: string; who: 'person' | 'customer' | 'ai' | 'auto'; name: string | null; text: string; at: string | null } | null;
    counted: boolean;
    excluded: { by: string | null; me: boolean; at: string | null } | null;
    comment: { text: string; by: string | null; me: boolean; at: string | null; reply: { text: string; at: string | null } | null } | null;
    recheck: { status: 'asked' | 'kept' | 'removed'; note: string | null; at: string | null; by: string | null } | null;
    conversation: { id: string; open: boolean; contact: string | null };
    can: { comment: boolean; edit: boolean; remove: boolean; reply: boolean; count: boolean; recheck: boolean };
}

export interface TeamQuality {
    manages: boolean;
    /** «Que cada persona vea su calidad», y si quien la pide lo puede cambiar. */
    people_see: boolean;
    can_change: boolean;
    min_chats: number;
    /** La IA está calificando los chats. */
    scoring: boolean;
    /** Las notas de antes que todavía no se sabe de quién son. */
    pending: number;
    /** En orden alfabético. */
    people: PersonQuality[];
    /** Quienes atienden y no tienen chats calificados en esos días. */
    without: { id: string; name: string }[];
    /** Las que alguien pidió revisar. */
    rechecks: ScoreRow[];
    /** Los que le dejaron a quien la pide. */
    comments: { total: number; open: number };
}

export interface ScorePage {
    data: ScoreRow[];
    next_before: string | null;
}

export const COMMENT_MAX = 500;
export const LINE_MAX = 240;

/** Qué chats de una persona se están viendo. */
export interface ChatsFilter {
    topic: string | null;
    low: boolean;
}

export interface QualityView extends ChatsFilter {
    person: string | null;
    /** En lo propio: los chats o los comentarios. null, lo que convenga al abrir. */
    list: 'chats' | 'comments' | null;
}

const ID = /^(usr|act)_\w+$/;

export function viewFrom(params: URLSearchParams): QualityView {
    const id = (name: string) => (ID.test(params.get(name) ?? '') ? params.get(name) : null);
    const list = params.get('lista');
    return { person: id('persona'), topic: id('sobre'), low: params.get('bajas') === '1', list: list === 'comentarios' ? 'comments' : list === 'chats' ? 'chats' : null };
}

export function withView(params: URLSearchParams, { person, topic, low, list }: QualityView): URLSearchParams {
    const next = new URLSearchParams(params);
    const put = (name: string, value: string | null) => (value === null ? next.delete(name) : next.set(name, value));
    put('persona', person);
    put('sobre', topic);
    put('bajas', low ? '1' : null);
    put('lista', list === null ? null : list === 'comments' ? 'comentarios' : 'chats');
    return next;
}

export const TEAM_VIEW: QualityView = { person: null, topic: null, low: false, list: null };
