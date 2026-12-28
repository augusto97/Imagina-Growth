import type { TFunction } from 'i18next';
import type { SiteCan } from '@/api/types';
import { type BusinessHours, DEFAULT_HOURS, hoursGroups, type LegacyHours, normalizeHours } from '@/features/settings/hours';
import { chargesPayload, normalizeCharges } from './charges';
import { mailPayload, normalizeMail } from './mail';
import { PROFILE_KEYS, type ProfileKey } from './knowledge';
import { sectionsPayload } from './procedures';
import { normalizeOrganize, organizePayload } from './organize';
import { normalizeReview, reviewPayload } from './reviewer';
import {
    type AgentAttention,
    type AgentPersonality,
    type AgentSettings,
    type AgentSkill,
    type ChatMessage,
    type QuestionSaveAs,
    type SandboxResult,
    type SettingsPayload,
    SKILLS,
    type TurnStatus,
} from './types';

/**
 * Un horario en palabras: «lunes a viernes, de 08:00 a 18:00», «lunes, miércoles, viernes, …» o «todos los días, …».
 * Con un horario por día (0.34.0, A11), una parte por franja: «lunes a viernes, de 08:00 a 18:00; sábado, de 09:00 a
 * 13:00». Acepta lo de antes (`{days, start, end}`). Usa los nombres de los días de `agent.daysLong` (1 = lunes … 7 =
 * domingo).
 */
export function hoursSummary(t: TFunction, hours: BusinessHours | LegacyHours): string {
    const groups = hoursGroups(normalizeHours(hours) ?? DEFAULT_HOURS);
    if (groups.length === 0) return t('agent.hoursSummary.noDays');
    const name = (d: number) => t(`agent.daysLong.${String(d)}`);
    return groups
        .map(({ days, range }) => {
            const consecutive = days.length > 2 && days.every((d, i) => i === 0 || d === (days[i - 1] ?? 0) + 1);
            const label =
                days.length === 7
                    ? t('agent.hoursSummary.everyDay')
                    : consecutive
                      ? t('agent.hoursSummary.range', { from: name(days[0] ?? 1), to: name(days[days.length - 1] ?? 7) })
                      : t('agent.hoursSummary.list', { list: days.map(name).join(', ') });
            return t('agent.hoursSummary.full', { days: label, start: range.start, end: range.end });
        })
        .join('; ');
}

/** Palabras de traspaso escritas separadas por comas → lista limpia, sin repetir y sin vacías. */
export function parseKeywords(text: string): string[] {
    const seen = new Set<string>();
    const out: string[] = [];
    for (const raw of text.split(',')) {
        const word = raw.trim().replace(/\s+/g, ' ').slice(0, 40);
        const key = word.toLowerCase();
        if (word !== '' && !seen.has(key)) {
            seen.add(key);
            out.push(word);
        }
    }
    return out.slice(0, 30);
}

/** Los grupos de los ajustes que se guardan opción por opción (`draftForm.ts`; en el hub, `AgentDraftPatch::BY_KEY`). */
export const SETTING_PARTS = ['personality', 'attention', 'handoff_rules', 'skills', 'follow_up', 'learning', 'review', 'organize', 'charges', 'mail'] as const;

/** Lo que se aplica al guardar, sin publicar: encender, el modo y cómo aprende. Lo demás espera en el borrador. */
export const INSTANT_SETTINGS: readonly string[] = ['enabled', 'default_mode', 'learning'];

/** Qué decir al guardar: ya se aplica, espera a que publiques o las dos cosas. */
export function savedText(fields: readonly string[], pending: number): 'now' | 'draft' | 'both' {
    const now = fields.some((f) => INSTANT_SETTINGS.includes(f));
    const later = pending > 0 && fields.some((f) => !INSTANT_SETTINGS.includes(f));
    return later ? (now ? 'both' : 'draft') : 'now';
}

/** Lo que se manda al guardar: descuentos sin datos si están apagados y monto mínimo como número o null. */
export function settingsPayload(s: AgentSettings): SettingsPayload {
    const min = s.discount_rules.min_subtotal;
    const minNumber = min === null || min === '' ? null : Number(min);
    return {
        enabled: s.enabled,
        default_mode: s.default_mode,
        handoff_rules: s.handoff_rules,
        attention: s.attention,
        max_steps: s.max_steps,
        tone: s.tone?.trim() || null,
        persona_name: s.persona_name?.trim() || null,
        personality: { ...s.personality, greeting: s.personality.greeting?.trim() || null },
        avatar: s.avatar?.trim() || null,
        // Por secciones (0.17.0); el texto unido solo cuenta si el hub no manda secciones.
        ...(s.instruction_sections ? { instruction_sections: sectionsPayload(s.instruction_sections) } : { instructions: s.instructions?.trim() || null }),
        skills: s.skills,
        // El revisor (0.22.0): solo si llegó (un hub de antes no lo conoce).
        ...(s.review ? { review: reviewPayload(normalizeReview(s.review, '')) } : {}),
        // Ordenar el chat (0.24.0): solo si llegó.
        ...(s.organize ? { organize: organizePayload(normalizeOrganize(s.organize)) } : {}),
        // Lo que puede cobrar (0.80.0): solo si llegó.
        ...(s.charges ? { charges: chargesPayload(normalizeCharges(s.charges)) } : {}),
        // Cómo atiende los correos (0.96.0): solo si llegó.
        ...(s.mail ? { mail: mailPayload(normalizeMail(s.mail)) } : {}),
        follow_up: s.follow_up,
        learning: s.learning,
        discount_rules: s.discount_rules.enabled
            ? { enabled: true, coupon_code: s.discount_rules.coupon_code?.trim() || null, min_subtotal: Number.isFinite(minNumber) ? minNumber : null, description: s.discount_rules.description?.trim() || null }
            : { enabled: false, coupon_code: null, min_subtotal: null, description: null },
    };
}

/** Tono del estado de un turno para la insignia. */
export function statusTone(status: TurnStatus): 'success' | 'warning' | 'destructive' | 'muted' {
    switch (status) {
        case 'replied':
            return 'success';
        case 'suggested':
        case 'skipped':
        case 'superseded':
        case 'transferred':
            return 'muted';
        case 'handoff':
        case 'awaiting_approval':
            return 'warning';
        default:
            return 'destructive';
    }
}

/** Variante de la insignia del estado. */
export function statusBadge(status: TurnStatus): 'success' | 'secondary' | 'warning' | 'destructive' {
    const tone = statusTone(status);
    return tone === 'muted' ? 'secondary' : tone;
}

/** Conversación de prueba después de una respuesta: el agente responde o avisa que pasaría a una persona. */
export function appendSandboxReply(history: ChatMessage[], result: SandboxResult, handoffText: string): ChatMessage[] {
    const text = result.reply && result.reply.trim() !== '' ? result.reply : handoffText;
    return [...history, { role: 'assistant', content: text }];
}

/**
 * Lo que se pinta como respuesta cuando el agente no escribió nada: si falló, por qué (0.5.1; antes salía
 * «Pasaría la conversación a una persona:» con el motivo vacío); si pasó a una persona, el motivo, o sin él.
 */
export function sandboxFallbackText(result: SandboxResult, t: TFunction, reasonText: string): string {
    if (result.status === 'failed') {
        return t('agent.sandbox.failedReply', { message: result.error?.message || t('agent.sandbox.failedGeneric') });
    }
    // Saber cuándo parar (0.96.2): en el chat no saldría nada.
    if (result.status === 'skipped') return t('agent.sandbox.silentReply', { reason: reasonText });
    if (result.status === 'blocked' && reasonText === '') return t('agent.sandbox.blockedReply');
    return reasonText === '' ? t('agent.sandbox.handoffNoReason') : t('agent.sandbox.handoffReply', { reason: reasonText });
}

/** Un texto corto que empieza una fila: con mayúscula. */
export function sentenceCase(text: string): string {
    return text.charAt(0).toLocaleUpperCase('es') + text.slice(1);
}

/** Dos caminos para lo mismo: lo pidió con una palabra de la lista o lo entendió la IA; lo calificó para su dueño o para otra persona. */
const SAME_REASON: Record<string, string> = { keyword: 'asked_for_person', qualified_seller: 'qualified_owner' };

/** Los traspasos por motivo, como se leen en pantalla: los que comparten nombre («otro motivo») van en una sola fila. */
export function handoffReasons(rows: { reason: string; count: number }[]): { key: string; count: number }[] {
    const totals = new Map<string, number>();
    for (const row of rows) {
        const known = reasonKey(row.reason) ?? 'other';
        const key = SAME_REASON[known] ?? known;
        totals.set(key, (totals.get(key) ?? 0) + row.count);
    }
    return [...totals].map(([key, count]) => ({ key, count })).sort((a, b) => b.count - a.count);
}

/** Los motivos que guarda el hub y tienen su texto en `agent.reasons` (de una respuesta o del traspaso de un chat). */
const REASONS = [
    'asked_for_person',
    'upset',
    'ready_to_buy',
    'booked',
    'needs_person',
    'sensitive',
    'qualified_owner',
    'qualified_seller',
    'keyword',
    'business_hours',
    'window_closed',
    'unverified_numbers',
    'rate_limit',
    'mail_loop',
    // 0.96.2: ya no hacía falta responder, o del otro lado hay una máquina.
    'chat_over',
    'auto_message',
    'bot_loop',
    'optout',
    'no_text',
    'refusal',
    'empty_reply',
    'ai_unavailable',
    'ai_failed',
    'interrupted',
    'send_denied',
    'team_first',
    'superseded',
    'follow_up_skipped',
    'follow_up_unverified',
    'follow_up_denied',
    'agent_loop',
    'review_timeout',
    'action_failed',
    'manipulation',
    'no_team_answer',
    'answer_not_sent',
    'identity_answer',
    'promise_pending',
];
/** Los que llegan con más detalle: «intent:complaint», «unreadable_audio», «agent:cobranza» (0.84.0: antes se leía el código). */
const REASON_PREFIXES = { 'intent:': 'intent', unreadable_: 'unreadable', 'agent:': 'agent' };
/** Los de antes de la 0.8.0 (siguen en los chats viejos y en la demostración), con el nombre que les toca hoy. */
const OLD_REASONS: Record<string, string> = { pide_humano: 'asked_for_person', complaint: 'intent', no_answer: 'needs_person', out_of_scope: 'needs_person', discount: 'discount' };

/** Motivo de traspaso como clave de i18n; uno que no se conoce, `null`. */
export function reasonKey(reason: string | null): string | null {
    if (reason === null || reason === '') return null;
    if (REASONS.includes(reason)) return reason;
    if (OLD_REASONS[reason]) return OLD_REASONS[reason];
    return Object.entries(REASON_PREFIXES).find(([prefix]) => reason.startsWith(prefix))?.[1] ?? null;
}

/** El motivo en palabras; uno que la app no conoce es «otro motivo», nunca su código. */
export function reasonLabel(t: TFunction, reason: string | null): string {
    return reason === null || reason === '' ? '' : t(`agent.reasons.${reasonKey(reason) ?? 'other'}`);
}

// `chatPieces` vive en `chatText.ts` (sin textos: lo usa también la vista previa del chat de la web, 0.26.0).
export { chatPieces, type ChatPiece } from './chatText';

/**
 * Si las cifras de la respuesta de prueba tienen respaldo (0.61.0, panel «Qué hizo el agente»): sin respuesta no hay
 * nada que verificar (`null`); si la validación falló o se marcó, «sin respaldo».
 */
export function sandboxVerdict(result: Pick<SandboxResult, 'status' | 'validation' | 'flagged'>): 'verified' | 'unverified' | null {
    if (result.status === 'failed' || result.status === 'skipped') return null;
    return result.validation?.ok === false || result.flagged ? 'unverified' : 'verified';
}

/** Qué parte de lo que leyó el modelo salió de la caché (lo que más abarata cada respuesta), en puntos de 0 a 100. */
export function cachedShare(u: { tokens_in: number; tokens_cached: number }): number {
    const total = u.tokens_in + u.tokens_cached;
    return total > 0 ? Math.round((u.tokens_cached / total) * 100) : 0;
}

/** «2,4 s» para la línea de la prueba (0.6.0). */
export function secondsLabel(ms: number | null | undefined, locale: string): string | null {
    if (ms === null || ms === undefined || ms <= 0) return null;
    return `${(ms / 1000).toLocaleString(locale, { minimumFractionDigits: 1, maximumFractionDigits: 1 })} s`;
}

/**
 * Cómo atiende, en una frase (0.8.0): «Responde al instante, a cualquier hora.», «Espera 5 min a que alguien de tu
 * equipo responda; si nadie lo hace, responde ella. Fuera de tu horario, al instante.», y si solo atiende contactos
 * nuevos, lo dice.
 */
export function attentionSummary(t: TFunction, a: AgentAttention): string {
    const parts = [
        a.when === 'no_reply'
            ? t(a.instant_out_of_hours ? 'agent.attention.summary.no_replyInstant' : 'agent.attention.summary.no_reply', { minutes: a.wait_minutes })
            : t(`agent.attention.summary.${a.when}`),
    ];
    if (a.who === 'new_contacts') parts.push(t('agent.attention.summary.newContacts'));
    return parts.join(' ');
}

/* ---- El estudio del agente (0.10.0; ordenado en 0.14.0) ---- */

/**
 * Las secciones del estudio (0.14.0; siete desde la 0.32.0, C5): el resumen (con su desempeño: la nota de cada chat y
 * los temas), lo que espera tu respuesta («Por revisar», con la revisión de sus respuestas), lo que sabe (ficha,
 * biblioteca, reglas e instrucciones), cómo atiende (personalidad, horario, avisos y traspasos, habilidades y
 * seguimiento), los agentes por función (0.23.0, solo quien administra el agente), cómo aprende y la prueba en vivo (con
 * los casos de prueba y el historial de versiones).
 */
export const STUDIO_SECTIONS = ['resumen', 'revisar', 'entrenar', 'conocimiento', 'atiende', 'agentes', 'aprendizaje', 'probar', 'conectar'] as const;
export type StudioSection = (typeof STUDIO_SECTIONS)[number];

/**
 * Lo que ve quien no administra la bandeja: el resumen (con el desempeño de sus chats), la revisión de las respuestas,
 * «Entrenar» (0.38.0), donde sus correcciones van a «Por revisar», y cómo conectar su Claude o su ChatGPT (0.90.0).
 */
export const VIEWER_SECTIONS: readonly StudioSection[] = ['resumen', 'revisar', 'entrenar', 'conectar'];

/* Las partes de cada sección (`?parte=`). La primera es la que abre. */

/** «Resumen» (0.32.0): lo general y el desempeño (antes una sección aparte, «Desempeño»). */
export const SUMMARY_PARTS = ['general', 'desempeno'] as const;
export type SummaryPart = (typeof SUMMARY_PARTS)[number];
/** «Por revisar»: desde la 0.32.0 también la revisión de sus respuestas (`respuestas`, antes «Revisión y entrenamiento»). */
export const REVIEW_PARTS = ['todo', 'preguntas', 'orden', 'reglas', 'procedimientos', 'experiencia', 'vacios', 'respuestas'] as const;
export type ReviewPart = (typeof REVIEW_PARTS)[number];
/** Lo que ve en «Por revisar» quien no administra la bandeja: solo la revisión de las respuestas. */
export const VIEWER_REVIEW_PARTS: readonly ReviewPart[] = ['respuestas'];
/** «Página de ayuda» (0.91.0) va al final: es lo que se muestra de todo lo anterior. */
export const KNOW_PARTS = ['biblioteca', 'reglas', 'instrucciones', 'procedimientos', 'ayuda'] as const;
export type KnowPart = (typeof KNOW_PARTS)[number];
/**
 * «Cómo atiende»: desde la 0.22.0, también las acciones propias (las llamadas a los sistemas del negocio); desde la 0.86.0, al lado de
 * la personalidad del chat, cómo habla en los comentarios de las redes; y desde la 0.96.0, qué hace con los correos.
 */
export const ATTEND_PARTS = ['personalidad', 'comentarios', 'correo', 'horario', 'avisos', 'habilidades', 'acciones', 'cobros', 'ordenar', 'seguimiento'] as const;
export type AttendPart = (typeof ATTEND_PARTS)[number];
/** «Pruébalo» (0.18.0): el chat en vivo, los casos de prueba y, desde la 0.32.0, el historial de versiones. */
export const TEST_PARTS = ['chat', 'casos', 'versiones'] as const;
export type TestPart = (typeof TEST_PARTS)[number];

/**
 * Las secciones de antes (0.10.0 a 0.31.0) y dónde quedaron: los enlaces, los correos y los avisos viejos siguen
 * sirviendo. Desde la 0.32.0, «Desempeño» es una parte del resumen, «Revisión y entrenamiento» una de «Por revisar» y
 * el historial una de «Pruébalo».
 */
export const LEGACY_SECTIONS: Record<string, { section: StudioSection; part?: string }> = {
    preguntas: { section: 'revisar', part: 'preguntas' },
    personalidad: { section: 'atiende', part: 'personalidad' },
    atencion: { section: 'atiende', part: 'horario' },
    seguimiento: { section: 'atiende', part: 'seguimiento' },
    instrucciones: { section: 'conocimiento', part: 'instrucciones' },
    procedimientos: { section: 'conocimiento', part: 'procedimientos' },
    sabe: { section: 'conocimiento' },
    ajustes: { section: 'atiende' },
    configurar: { section: 'atiende' },
    calidad: { section: 'resumen', part: 'desempeno' },
    desempeno: { section: 'resumen', part: 'desempeno' },
    revision: { section: 'revisar', part: 'respuestas' },
    versiones: { section: 'probar', part: 'versiones' },
    historial: { section: 'probar', part: 'versiones' },
    casos: { section: 'probar', part: 'casos' },
    experiencia: { section: 'revisar', part: 'experiencia' },
};

/**
 * La sección de la URL (`?seccion=`). Las de antes siguen sirviendo: `?seccion=preguntas` abre «Por revisar»,
 * `?seccion=personalidad` «Cómo atiende», `?seccion=calidad` el desempeño del resumen, `?tab=sabe` «Lo que sabe»,
 * `?tab=revision` la revisión de las respuestas y `?tab=probar` la prueba. Sin sección, el resumen.
 */
export function studioSection(params: URLSearchParams, allowed: readonly StudioSection[]): StudioSection {
    const raw = params.get('seccion') ?? '';
    const tab = params.get('tab');
    const wanted: StudioSection | undefined = (STUDIO_SECTIONS as readonly string[]).includes(raw)
        ? (raw as StudioSection)
        : (LEGACY_SECTIONS[raw]?.section ?? (tab !== null ? (LEGACY_SECTIONS[tab]?.section ?? ((STUDIO_SECTIONS as readonly string[]).includes(tab) ? (tab as StudioSection) : undefined)) : undefined));
    return wanted !== undefined && allowed.includes(wanted) ? wanted : (allowed[0] ?? 'resumen');
}

/** La parte de la sección (`?parte=`, o la que traía una sección de antes); si no es de la lista, la primera. */
export function studioPart<T extends string>(params: URLSearchParams, parts: readonly T[]): T {
    const raw = params.get('parte') ?? LEGACY_SECTIONS[params.get('seccion') ?? '']?.part ?? LEGACY_SECTIONS[params.get('tab') ?? '']?.part ?? '';
    return (parts as readonly string[]).includes(raw) ? (raw as T) : (parts[0] as T);
}

/** La URL de una sección y su parte (el resumen general va sin nada; su desempeño, con su parte). */
export function studioParams(section: StudioSection, part?: string | null): URLSearchParams {
    if (section === 'resumen' && (part === 'desempeno' || part === 'general')) return new URLSearchParams(part === 'desempeno' ? { seccion: 'resumen', parte: part } : {});
    if (section === 'resumen') return new URLSearchParams();
    return new URLSearchParams(part ? { seccion: section, parte: part } : { seccion: section });
}

/**
 * Adónde lleva «ir a» desde una cifra o un botón del estudio (0.32.0): los errores marcados (`flagged`) y los chats que
 * pasó (`handoff`) abren «Por revisar» → «Sus respuestas» con ese filtro; lo demás, la sección y su parte.
 */
export function studioTarget(section: StudioSection, sub?: string | null): { params: URLSearchParams; filter: 'flagged' | 'handoff' | null } {
    const filter = section === 'revisar' && (sub === 'flagged' || sub === 'handoff') ? sub : null;
    return { params: studioParams(section, filter ? 'respuestas' : sub), filter };
}

/**
 * Cómo cambió una cifra frente al periodo anterior (0.32.0, C5): el porcentaje redondeado y hacia dónde. Sin nada
 * antes y algo ahora es `new` (sin porcentaje); sin nada en los dos, `none` (no se muestra).
 */
export function periodChange(current: number, previous: number | null | undefined): { pct: number | null; direction: 'up' | 'down' | 'same' | 'new' | 'none' } {
    if (previous === null || previous === undefined || !Number.isFinite(previous) || !Number.isFinite(current)) return { pct: null, direction: 'none' };
    if (previous === 0) return current > 0 ? { pct: null, direction: 'new' } : { pct: null, direction: 'none' };
    const pct = Math.round(((current - previous) / previous) * 100);
    return { pct, direction: pct > 0 ? 'up' : pct < 0 ? 'down' : 'same' };
}

/**
 * La bandeja con los chats de una cifra del estudio (0.32.0, C5), con el filtro que la lista entiende
 * (`inboxQualityFilter` de `quality.ts`): los que atiende la IA, los que esperan a una persona («Por atender», la regla
 * de `WaitingChats::needsPerson`, la misma del número de «Lo de hoy») y lo vendido en las métricas de la bandeja.
 */
export function agentInboxLink(kind: 'attending' | 'attended' | 'waiting' | 'sales'): string {
    if (kind === 'sales') return 'bandeja?tab=metricas';
    if (kind === 'waiting') return 'bandeja?vista=por-atender';
    return kind === 'attended' ? 'bandeja?vista=ia&estado=todos' : 'bandeja?vista=ia';
}

/**
 * Cuándo te avisa y cuándo te pasa el chat cuando el cliente decide comprar o contratar (0.14.0): te avisa y sigue
 * atendiendo (lo recomendado), te pasa el chat, o sigue sola sin avisarte.
 */
export type SaleChoice = 'notify' | 'handoff' | 'quiet';
export const SALE_CHOICES: readonly SaleChoice[] = ['notify', 'handoff', 'quiet'];
/** Cuántos minutos espera la respuesta del equipo antes de pasar el chat (0.87.0, `AgentSettings::TEAM_WAIT_MINUTES`). */
export const TEAM_WAITS = [5, 15, 30, 60, 120] as const;

export function saleChoice(rules: { on_sale: boolean; notify_sale: boolean }): SaleChoice {
    if (rules.on_sale) return 'handoff';
    return rules.notify_sale ? 'notify' : 'quiet';
}

export function saleChoicePatch(choice: SaleChoice): { on_sale: boolean; notify_sale: boolean } {
    return { on_sale: choice === 'handoff', notify_sale: choice === 'notify' };
}

/** Lo que espera tu respuesta en «Por revisar»: preguntas, cosas para ordenar, reglas nuevas y preguntas sin responder. */
export interface ReviewCounts {
    preguntas: number;
    orden: number;
    reglas: number;
    vacios: number;
    /** Procedimientos que redactó la IA y esperan tu aprobación (0.17.0). */
    procedimientos?: number;
    /** Chats con nota baja que nadie ha revisado (0.18.0, «Experiencia»). */
    experiencia?: number;
}

export function reviewTotal(c: ReviewCounts): number {
    return c.preguntas + c.orden + c.reglas + c.vacios + (c.procedimientos ?? 0) + (c.experiencia ?? 0);
}

/** Cómo se dice cada cambio de una propuesta y si se ve como antes y después. */
export function changeShape(change: { op: string; before: string | null; after: string | null }): 'edit' | 'delete' | 'create' {
    if (change.op === 'delete' || change.after === null) return 'delete';
    if (change.op === 'create' || change.before === null) return 'create';
    return 'edit';
}

/** Avatares para elegir (emojis que se ven bien en cualquier celular). */
export const AVATARS = ['🤖', '😊', '👩‍💼', '👨‍💼', '👩‍⚕️', '🧑‍🔧', '🛍️', '💬', '⭐', '🌸', '🦷', '💄', '🏠', '🚗', '🐾', '☕'] as const;

/** Lo que se hace en la tienda del cliente (0.95.0, `AgentToolbox::NEEDS` en el hub): sin una web que pueda, el agente no lo tiene. */
const SKILL_NEEDS: Partial<Record<AgentSkill, SiteCan>> = { cart: 'orders', orders: 'orders', loyalty: 'loyalty' };

/**
 * Las habilidades que aplican al negocio: las de tienda si vende en línea y su web puede (`can`), la agenda si la tiene, calificar si da servicios. Cotizar, a
 * todos (0.92.0).
 */
export function visibleSkills(ctx: { store: boolean; services: boolean; bookings: boolean; can?: (what: SiteCan) => boolean }): AgentSkill[] {
    return SKILLS.filter((skill) => {
        const need = SKILL_NEEDS[skill];
        if (need !== undefined && ctx.can?.(need) === false) return false;
        if (skill === 'products' || skill === 'cart' || skill === 'orders' || skill === 'loyalty') return ctx.store;
        if (skill === 'booking') return ctx.bookings;
        if (skill === 'qualification') return ctx.services;
        return true;
    });
}

/**
 * Cómo sonaría con esta personalidad (la vista previa): un saludo y una respuesta de ejemplo según el estilo y el trato,
 * con emojis si los usa. Es una muestra escrita, no una respuesta de la IA: sirve para cualquier negocio, con un precio en su moneda.
 */
export function personalityPreview(t: TFunction, p: AgentPersonality, name: string | null, { business, price }: { business: string; price: string }): string {
    const greeting = p.greeting?.trim() ? p.greeting.trim() : t(`agent.studio.preview.greeting.${p.address}`, { business });
    const intro = name ? t(`agent.studio.preview.intro.${p.address}`, { name, business }) : '';
    const body = t(`agent.studio.preview.body.${p.style}.${p.address}`, { price });
    const extra = p.length === 'short' ? '' : ` ${t(`agent.studio.preview.extra.${p.length}.${p.address}`)}`;
    const emoji = p.emojis === 'none' ? '' : p.emojis === 'few' ? ' 😊' : ' 😊✨';
    return `${greeting}${emoji}${intro ? ` ${intro}` : ''}\n${body}${extra}`;
}

/* ---- «Te pregunta» (0.13.0) ---- */

/** Lo más largo que puede ser una regla (igual que una lección). */
export const QUESTION_RULE_MAX = 280;

/** Lo más largo que puede ser una respuesta (pregunta frecuente o ficha). */
export const QUESTION_ANSWER_MAX = 5000;

/** Dónde guardar la respuesta, según lo que sugiere el agente (`faq`, `lesson` o `profile:<parte>`). */
export function defaultSaveAs(target: string): { saveAs: QuestionSaveAs; profileKey: ProfileKey } {
    if (target === 'lesson') return { saveAs: 'lesson', profileKey: 'other' };
    if (target.startsWith('profile:')) {
        const key = target.slice(8);
        if ((PROFILE_KEYS as readonly string[]).includes(key)) return { saveAs: 'profile', profileKey: key as ProfileKey };
    }
    return { saveAs: 'faq', profileKey: 'other' };
}

/** Por qué no se puede guardar todavía (la clave del texto), o null si está bien. «Que lo atienda mi equipo» no pide respuesta. */
export function answerProblem(saveAs: QuestionSaveAs, answer: string): 'empty' | 'tooLongRule' | 'tooLong' | null {
    const text = answer.trim();
    if (saveAs === 'handoff') return text.length > QUESTION_RULE_MAX - 120 ? 'tooLongRule' : null;
    if (text === '') return 'empty';
    if (saveAs === 'lesson' && text.length > QUESTION_RULE_MAX) return 'tooLongRule';
    return text.length > QUESTION_ANSWER_MAX ? 'tooLong' : null;
}
