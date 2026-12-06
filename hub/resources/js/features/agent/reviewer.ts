import { ACTION_KEY_RE, slugKey, uniqueKey } from './actions';
import { REVIEW_TOPICS, type ReviewSettings, type ReviewTopic } from './types';

/*
 * El revisor en temas delicados (0.22.0, docs/diseno/acciones-revisor.md §3.3): con un tema detectado (una queja, un
 * reembolso, algo legal o de salud, o uno propio), la respuesta de la IA espera a que una persona la apruebe. Se guarda
 * en los ajustes del agente (`review`, en el borrador que se publica). Lógica pura con pruebas (reviewer.test.ts).
 */

export const REVIEW_LIMITS = { custom: 10, title: 40, description: 200, holdText: 200 } as const;
export const REVIEW_TIMEOUTS = [5, 10, 15, 30, 60] as const;
export const DEFAULT_TIMEOUT = 15;

/** Los ajustes de fábrica: apagado, los cuatro temas prendidos, 15 minutos, pasar al equipo y avisar al cliente. */
export function defaultReview(holdText: string): ReviewSettings {
    return {
        enabled: false,
        topics: { complaint: true, refund: true, legal: true, health: true },
        custom: [],
        timeout_minutes: DEFAULT_TIMEOUT,
        on_timeout: 'handoff',
        hold_message: true,
        hold_text: holdText,
    };
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Lo que manda el hub (o nada, uno de antes) → ajustes completos. Los temas pueden llegar como mapa (`{refund: true}`)
 * o como la lista de los prendidos.
 */
export function normalizeReview(raw: unknown, holdText: string): ReviewSettings {
    const base = defaultReview(holdText);
    if (!isRecord(raw)) return base;
    const topics = { ...base.topics };
    if (Array.isArray(raw.topics)) {
        for (const topic of REVIEW_TOPICS) topics[topic] = raw.topics.includes(topic);
    } else if (isRecord(raw.topics)) {
        for (const topic of REVIEW_TOPICS) if (typeof raw.topics[topic] === 'boolean') topics[topic] = raw.topics[topic];
    }
    const custom = Array.isArray(raw.custom)
        ? raw.custom.filter(isRecord).map((c) => ({ key: typeof c.key === 'string' ? c.key : '', title: typeof c.title === 'string' ? c.title : '', description: typeof c.description === 'string' ? c.description : '' }))
        : [];
    const timeout = Number(raw.timeout_minutes);
    return {
        enabled: raw.enabled === true,
        topics,
        custom,
        timeout_minutes: (REVIEW_TIMEOUTS as readonly number[]).includes(timeout) ? timeout : DEFAULT_TIMEOUT,
        on_timeout: raw.on_timeout === 'send' ? 'send' : 'handoff',
        hold_message: raw.hold_message !== false,
        // Vacío se respeta (se está escribiendo); sin texto, el de fábrica.
        hold_text: typeof raw.hold_text === 'string' ? raw.hold_text : holdText,
    };
}

/**
 * Lo que se guarda: sin filas vacías, con los textos limpios y una clave para cada tema propio nuevo (sale del título,
 * sin repetir otra ni las de fábrica; la de uno guardado no cambia).
 */
export function reviewPayload(r: ReviewSettings): ReviewSettings {
    const taken: string[] = [...REVIEW_TOPICS];
    const custom = r.custom
        .map((c) => ({ ...c, title: c.title.trim(), description: c.description.trim() }))
        .filter((c) => c.title !== '' || c.description !== '')
        .map((c) => {
            const key = ACTION_KEY_RE.test(c.key) && !taken.includes(c.key) ? c.key : uniqueKey(slugKey(c.title), taken, 'tema');
            taken.push(key);
            return { key, title: c.title, description: c.description };
        });
    return { ...r, custom, hold_text: r.hold_text.trim() };
}

/** Lo que el hub no va a aceptar, por ruta (`custom.0.title`, `hold_text`…), con la clave del texto en `agent.reviewer.problems`. */
export function reviewProblems(r: ReviewSettings): Record<string, { key: string; values?: Record<string, number> }> {
    const out: Record<string, { key: string; values?: Record<string, number> }> = {};
    const rows = r.custom.filter((c) => c.title.trim() !== '' || c.description.trim() !== '');
    if (rows.length > REVIEW_LIMITS.custom) out.custom = { key: 'tooMany', values: { max: REVIEW_LIMITS.custom } };
    r.custom.forEach((c, i) => {
        const title = c.title.trim();
        if (title === '' && c.description.trim() !== '') out[`custom.${String(i)}.title`] = { key: 'required' };
        else if (title.length > REVIEW_LIMITS.title) out[`custom.${String(i)}.title`] = { key: 'tooLong', values: { max: REVIEW_LIMITS.title } };
        if (c.description.trim().length > REVIEW_LIMITS.description) out[`custom.${String(i)}.description`] = { key: 'tooLong', values: { max: REVIEW_LIMITS.description } };
    });
    if (r.hold_message && r.hold_text.trim() === '') out.hold_text = { key: 'required' };
    else if (r.hold_text.trim().length > REVIEW_LIMITS.holdText) out.hold_text = { key: 'tooLong', values: { max: REVIEW_LIMITS.holdText } };
    return out;
}

/** ¿Revisa algo? Prendido y con al menos un tema (de fábrica o propio con título). */
export function reviewsSomething(r: ReviewSettings): boolean {
    return r.enabled && (REVIEW_TOPICS.some((t) => r.topics[t]) || r.custom.some((c) => c.title.trim() !== ''));
}

/** El nombre de un tema en palabras: los de fábrica por su texto y los propios por su título. */
export function topicTitle(topic: string, custom: readonly { key: string; title: string }[], builtIn: (topic: ReviewTopic) => string): string {
    if ((REVIEW_TOPICS as readonly string[]).includes(topic)) return builtIn(topic as ReviewTopic);
    return custom.find((c) => c.key === topic)?.title ?? topic;
}

/** Las cifras de la revisión del desempeño, o null si el hub todavía no las manda. */
export function reviewFigures(reviews: Partial<Record<'requested' | 'approved' | 'edited' | 'discarded' | 'expired', number>> & { median_minutes?: number | null } | null | undefined) {
    if (!reviews || typeof reviews.requested !== 'number') return null;
    const requested = reviews.requested;
    const approved = reviews.approved ?? 0;
    return {
        requested,
        approved,
        edited: reviews.edited ?? 0,
        discarded: reviews.discarded ?? 0,
        expired: reviews.expired ?? 0,
        median: reviews.median_minutes ?? null,
        /** Cuántas se aprobaron tal cual, de las que se pidieron. */
        approvedRate: requested > 0 ? approved / requested : null,
    };
}
