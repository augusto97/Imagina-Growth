import type { HelpBrief, HelpChange, HelpFinding, HelpItem, HelpTopic, HelpVotes } from './types';

/*
 * La página de ayuda en el panel (0.91.0): lo que se calcula sin pedirle nada al hub. Qué parece interno y qué queda a la vista lo decide
 * el hub (`InternalContent`, `HelpItem::visible`); aquí solo se ordena, se busca y se muestra dónde está.
 */

/** El tema de lo que no tiene uno: en el hub, `HelpTopics::OTHER`. */
export const OTHER = 'otras';
export const MAX_TOPICS = 20;
export const TOPIC_NAME_MAX = 60;

/** Cuántas respuestas se pintan de una vez en una lista larga. */
export const PAGE = 50;

export interface TopicGroup {
    key: string;
    /** null: «Otras preguntas». */
    name: string | null;
    items: HelpItem[];
}

/** Lo que alguien eligió mostrar, por tema y en su orden. Lo que no tiene tema va al final y solo sale si hay algo. */
export function groupByTopic(topics: readonly HelpTopic[], items: readonly HelpItem[]): TopicGroup[] {
    const groups: TopicGroup[] = topics.map((topic) => ({ ...topic, items: [] }));
    const byKey = new Map(groups.map((group) => [group.key, group]));
    const rest: HelpItem[] = [];
    for (const item of items) {
        if (item.state === 'off') continue;
        (byKey.get(item.topic ?? '')?.items ?? rest).push(item);
    }
    return rest.length > 0 ? [...groups, { key: OTHER, name: null, items: rest }] : groups;
}

export const topicOrder = (topics: readonly HelpTopic[]): string[] => topics.map((topic) => topic.key);

/** Un tema un lugar antes o después. */
export function movedTopic(topics: readonly HelpTopic[], key: string, by: -1 | 1): HelpTopic[] {
    const next = [...topics];
    const at = next.findIndex((topic) => topic.key === key);
    const [here, there] = [next[at], next[at + by]];
    if (here === undefined || there === undefined) return next;
    next[at] = there;
    next[at + by] = here;
    return next;
}

/** Dónde se corrige una política: en la ficha o, el horario, donde lo define el negocio. null: es de la biblioteca y se corrige ahí mismo. */
export function policyPlace(ws: string, id: string): string | null {
    const key = id.startsWith('profile:') ? id.slice('profile:'.length) : null;
    if (key === null) return null;
    return key === 'hours' ? `/w/${ws}/ajustes#horario` : `/w/${ws}/bandeja/agente?seccion=conocimiento#kb-${key}`;
}

/** Sin mayúsculas ni tildes, para comparar. */
export const plain = (text: string): string =>
    text
        .normalize('NFD')
        .replace(/\p{M}+/gu, '')
        .toLowerCase();

/** «envíos» encuentra «envío» y «mayores», «mayor»: el plural de una palabra larga no cuenta. */
const singular = (word: string): string => (word.length < 4 ? word : word.replace(/([bcdfghjklmnpqrstvwxyz])es$|s$/, (_, before?: string) => before ?? ''));

/** Las respuestas que tienen todas las palabras, en el título o en el comienzo de lo que dicen. */
export function findItems<T extends Pick<HelpItem, 'title' | 'lead'>>(items: readonly T[], query: string): T[] {
    const words = plain(query).split(/[^\p{L}\p{N}]+/u).filter(Boolean).map(singular);
    if (words.length === 0) return [...items];
    return items.filter((item) => {
        const text = plain(`${item.title} ${item.lead}`);
        return words.every((word) => text.includes(word));
    });
}

/** Lo que se puede mostrar ya: nadie lo ha elegido y no trae nada que leer antes. */
export const readyToShow = (items: readonly HelpItem[]): HelpItem[] => items.filter((item) => item.state === 'off' && item.findings.length === 0);

/** Lo que hay que leer antes de mostrarlo; primero, lo que alguien ya eligió y dejó de verse. */
export function readFirst(items: readonly HelpItem[]): HelpItem[] {
    const waiting = items.filter((item) => item.state !== 'on' && item.findings.length > 0);
    return [...waiting.filter((item) => item.state === 'held'), ...waiting.filter((item) => item.state === 'off')];
}

export interface Piece {
    text: string;
    marked: boolean;
}

/** Más marcas que estas en un texto ya no ayudan a leerlo. */
const MAX_MARKS = 100;

/** El texto en pedazos, con lo que parece interno marcado: así se ve dónde está sin buscarlo. */
export function markFindings(text: string, findings: readonly HelpFinding[]): Piece[] {
    const hits: [number, number][] = [];
    for (const finding of findings.slice(0, MAX_MARKS)) {
        // «…» lo pone el hub cuando la frase sigue: en el texto no está.
        const words = finding.text.replace(/…$/, '').split(/\s+/).filter(Boolean);
        if (words.length === 0) continue;
        const pattern = new RegExp(words.map((word) => word.replace(/[\\^$.*+?()[\]{}|/]/g, '\\$&')).join('\\s+'), 'giu');
        for (const match of text.matchAll(pattern)) hits.push([match.index, match.index + match[0].length]);
    }
    hits.sort((a, b) => a[0] - b[0]);
    const pieces: Piece[] = [];
    let at = 0;
    for (const [i, [start, end]] of hits.entries()) {
        if (end <= at) continue;
        const from = Math.max(start, at);
        if (from > at) pieces.push({ text: text.slice(at, from), marked: false });
        const last = pieces[pieces.length - 1];
        // Dos marcas que se cruzan son una sola.
        if (i > 0 && start < at && last?.marked) last.text += text.slice(from, end);
        else pieces.push({ text: text.slice(from, end), marked: true });
        at = end;
    }
    if (at < text.length) pieces.push({ text: text.slice(at), marked: false });
    return pieces;
}

/** A cuántas personas les sirvió. `poor`: a más de la mitad no. Sin votos, nada que decir. */
export function votesSummary(votes: HelpVotes): { yes: number; total: number; poor: boolean } | null {
    const total = votes.yes + votes.no;
    return total === 0 ? null : { yes: votes.yes, total, poor: votes.no > votes.yes };
}

/** Lo que buscaron, como pregunta: en la página va al lado de las demás. La persona la cambia si quiere. */
export function asQuestion(query: string): string {
    const words = query.trim().replace(/^[¿?\s]+|[?\s]+$/g, '');
    return words === '' ? '' : `¿${words.charAt(0).toLocaleUpperCase('es')}${words.slice(1)}?`;
}

/** «Mostrar en la página de ayuda» al guardar una respuesta. `topic` vacío: el que parece por lo que dice, y lo pone el hub. */
export interface HelpChoice {
    show: boolean;
    topic: string;
    /** Alguien leyó lo que parece interno y decidió mostrarla así. */
    read: boolean;
}

/** Cómo empieza, según cómo está. `turnOn`: se abrió desde «Mostrar en la página de ayuda». */
export function choiceOf(help: HelpBrief | null | undefined, turnOn = false): HelpChoice {
    const shown = help != null && help.state !== 'off';
    return { show: shown || turnOn, topic: shown ? (help.topic ?? OTHER) : '', read: false };
}

/** Lo que se manda; nada si ni se muestra ni se mostraba, para no tocar la página sin querer. */
export function changeOf(choice: HelpChoice, help: HelpBrief | null | undefined, findings: readonly HelpFinding[]): HelpChange | undefined {
    if (!choice.show) return help != null && help.state !== 'off' ? { show: false } : undefined;
    return { show: true, ...(choice.topic !== '' ? { topic: choice.topic } : {}), ...(choice.read ? { reviewed: findings.map((finding) => finding.mark) } : {}) };
}
