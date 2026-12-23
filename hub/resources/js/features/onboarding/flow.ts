import type { BusinessType, Vertical } from '@/features/strategies/types';
import { stepOrder } from './api';
import type { AgentApplyInput, AgentDraftTopic, AgentWhen, LearnedFaq, LearnedQuestion, Onboarding, OnboardingStep, OnboardingStepKey } from './types';

/* Lógica pura del asistente y la bienvenida (docs/diseno/rediseno-v2.md §4 y §11.2), con pruebas en flow.test.ts. */

/** Cómo habla la bienvenida: a una tienda, a un negocio de servicios o neutra mientras no se sepa. */
export type WelcomeAudience = 'store' | 'services' | 'neutral';

export function audienceOf(type: BusinessType | null | undefined): WelcomeAudience {
    if (type === 'services') {
        return 'services';
    }
    return type === 'store' || type === 'both' ? 'store' : 'neutral';
}

/** El paso que se abre: el de `?paso=` si existe, si no donde quedó el negocio (`history` ya es parte de `connect`). */
export function initialStep(state: Pick<Onboarding, 'current_step' | 'steps'>, requested: string | null): OnboardingStepKey {
    const asked = requested === 'history' ? 'connect' : requested;
    return asked !== null && (stepOrder(state) as string[]).includes(asked) ? (asked as OnboardingStepKey) : state.current_step;
}

export function previousStep(state: Pick<Onboarding, 'steps'>, current: OnboardingStepKey): OnboardingStepKey | null {
    const order = stepOrder(state);
    const i = order.indexOf(current);
    return i > 0 ? (order[i - 1] ?? null) : null;
}

/**
 * Los pasos para la barra de arriba, sin «Listo» (como «3 de 6 pasos» del Inicio): el que se ve, actual, y hechos solo los que
 * están hechos de verdad. Los que se dejaron atrás sin hacer (`skipped`) dicen «Pendiente»: antes salían con ✓ y quien no
 * conectó su WhatsApp creía que ya estaba (0.84.0).
 */
export function stepperStatuses(state: Pick<Onboarding, 'steps'>, viewing: OnboardingStepKey): { key: OnboardingStepKey; status: 'done' | 'current' | 'todo'; skipped: boolean }[] {
    const work = state.steps.filter((s) => s.key !== 'done');
    const at = viewing === 'done' ? work.length : work.findIndex((s) => s.key === viewing);
    return work.map((s, i) => ({ key: s.key, status: i === at ? 'current' : s.done ? 'done' : 'todo', skipped: i < at && !s.done }));
}

/** Lo que falta por hacer de verdad, en su orden: sin «Listo» ni lo que el plan no trae (0.84.0). */
export function pendingSteps(state: Pick<Onboarding, 'steps'>): OnboardingStepKey[] {
    return state.steps.filter((s) => s.key !== 'done' && !s.done && !('available' in s && !s.available)).map((s) => s.key);
}

/** Las ciudades y los precios de los ejemplos de la ficha: del país y en la moneda del negocio, redondos. */
const EXAMPLE_CITY: Record<string, string> = { CO: 'Medellín', MX: 'Guadalajara', VE: 'Caracas' };
const EXAMPLE_PRICE: Record<string, { store: number; services: number }> = { COP: { store: 189_900, services: 80_000 }, MXN: { store: 899, services: 500 } };

/** Lo que cambia en los ejemplos de «Tu agente aprende» (0.84.0): un consultorio no ve ropa deportiva ni contraentrega. */
export function exampleFacts(country: string, currency: string, services: boolean): { city: string; price: number } {
    const price = EXAMPLE_PRICE[currency] ?? { store: 49, services: 30 };
    return { city: EXAMPLE_CITY[country] ?? 'tu ciudad', price: services ? price.services : price.store };
}

export function stepOf<K extends OnboardingStepKey>(state: Pick<Onboarding, 'steps'>, key: K): Extract<OnboardingStep, { key: K }> | undefined {
    return state.steps.find((s): s is Extract<OnboardingStep, { key: K }> => s.key === key);
}

/** El tipo de negocio que implica cada elección del paso 1 (la vertical manda si no es «las dos cosas»). */
export function businessChoice(type: BusinessType, vertical: Vertical | null): { business_type: BusinessType; vertical: Vertical | null } {
    if (type === 'store') {
        return { business_type: 'store', vertical: 'store' };
    }
    return { business_type: type, vertical: vertical === 'store' ? null : vertical };
}

/** La vertical que se muestra elegida en el paso 1: la guardada, si no la sugerida (para servicios, nunca «tienda»). */
export function preselectedVertical(state: Pick<Onboarding, 'vertical' | 'suggested_vertical'>): Vertical | null {
    const v = state.vertical ?? state.suggested_vertical;
    return v === 'store' ? null : v;
}

/** ¿Habla como un negocio sin tienda? (nada de carritos ni pedidos, §11.2) */
export function speaksServices(type: BusinessType | null | undefined): boolean {
    return type === 'services';
}

/** Un texto de «qué va a pasar ahora» sin «Hoy:» (la línea de tiempo ya lo dice), empezando con mayúscula. */
export function timelineText(text: string): string {
    const rest = text.replace(/^[^:]{1,20}:\s*/, '');
    return rest.charAt(0).toLocaleUpperCase('es') + rest.slice(1);
}

/** «Paso 2 de 6»: dónde está el paso en el orden de este negocio, sin contar «Listo» (que no lleva número). */
export function stepPosition(state: Pick<Onboarding, 'steps'>, key: OnboardingStepKey): { current: number; total: number } | null {
    const order: OnboardingStepKey[] = stepOrder(state).filter((k) => k !== 'done');
    const at = order.indexOf(key);
    return at < 0 ? null : { current: at + 1, total: order.length };
}

/** El enlace para escribirle al WhatsApp del negocio desde el celular (y ver al agente responder de verdad). */
export function waMeLink(digits: string | null | undefined, text: string): string | null {
    const clean = (digits ?? '').replace(/\D+/g, '');
    return clean.length >= 8 ? `https://wa.me/${clean}?text=${encodeURIComponent(text)}` : null;
}

/** El paso del asistente que resuelve un requisito de una estrategia (conectar la web o un canal), o null. */
export function stepForRequirement(key: string): OnboardingStepKey | null {
    if (key === 'site' || key === 'store') {
        return 'connect';
    }
    return key === 'channel' || key === 'email' || key === 'whatsapp' ? 'channels' : null;
}

// ── «Tu agente aprende» y «Pruébalo» (0.15.0) ──────────────────────────────

/** Los temas de la ficha que se piden siempre (los mismos que cuenta «La primera semana» del Inicio). */
export const CORE_TOPICS = {
    store: ['about', 'offer', 'shipping', 'payment_methods', 'hours'],
    services: ['about', 'offer', 'hours', 'contact', 'payment_methods'],
} as const;

const ALL_TOPICS = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'faq', 'other'];

/** Los temas que se muestran: los básicos del negocio y, después, los que trajo la propuesta. */
export function profileTopics(services: boolean, proposed: readonly string[]): string[] {
    const core: readonly string[] = CORE_TOPICS[services ? 'services' : 'store'];
    return [...core, ...ALL_TOPICS.filter((k) => !core.includes(k) && proposed.includes(k))];
}

export interface AgentDraft {
    template: string | null;
    /** Lo que hay en cada tema ahora. */
    profile: Record<string, string>;
    /** Lo que ya estaba guardado (para mandar solo lo que cambió). */
    saved?: Record<string, string>;
    faqs: readonly LearnedFaq[];
    /** Las preguntas frecuentes desmarcadas, por su pregunta. */
    faqOff: Record<string, boolean>;
    /** Lo que no sabe, sin tema de la ficha (se responde aquí o queda para después). */
    questions: readonly LearnedQuestion[];
    /** Las respuestas escritas aquí, por la pregunta. */
    answers: Record<string, string>;
    /** Lo que no sabe de la ficha (de la propuesta): queda como pregunta si su tema sigue vacío. */
    topicQuestions?: readonly LearnedQuestion[];
}

/** Lo que se guarda al aprobar: solo los temas que cambiaron, las preguntas marcadas y lo que queda por responder. */
export function agentApplyPayload(draft: AgentDraft): AgentApplyInput {
    const profile: Record<string, string> = {};
    for (const [key, raw] of Object.entries(draft.profile)) {
        const text = raw.trim();
        if (text !== '' && text !== (draft.saved?.[key] ?? '').trim()) profile[key] = text;
    }
    const faqs = draft.faqs.filter((faq) => draft.faqOff[faq.question] !== true).map(({ question, answer }) => ({ question, answer }));
    const questions: { text: string; key?: string | null }[] = [];
    for (const q of draft.questions) {
        const answer = (draft.answers[q.text] ?? '').trim();
        if (answer !== '') faqs.push({ question: q.text, answer });
        else questions.push({ text: q.text, key: null });
    }
    for (const q of draft.topicQuestions ?? []) {
        if (q.key !== null && (draft.profile[q.key] ?? '').trim() === '' && (draft.saved?.[q.key] ?? '').trim() === '') questions.push({ text: q.text, key: q.key });
    }
    return {
        ...(draft.template !== null ? { template: draft.template } : {}),
        ...(Object.keys(profile).length > 0 ? { profile } : {}),
        ...(faqs.length > 0 ? { faqs } : {}),
        ...(questions.length > 0 ? { questions } : {}),
    };
}

/**
 * Un tema del borrador al volver (0.81.0): se recupera lo escrito, salvo que el dato guardado haya cambiado desde
 * entonces (otra persona lo guardó): ahí manda lo guardado y lo escrito se ofrece aparte (`mine`).
 */
export function recoverTopic(entry: AgentDraftTopic | undefined, saved: string): { text: string | null; mine: string | null } {
    if (entry === undefined || entry.text.trim() === saved.trim()) return { text: null, mine: null };
    if (saved.trim() !== (entry.base ?? '').trim()) return { text: null, mine: entry.text.trim() === '' ? null : entry.text };
    return { text: entry.text, mine: null };
}

/** Cuándo responde: lo que ya tenía si estaba prendido; si no, siempre (lo que más ventas salva). */
export function initialWhen(agent: { enabled: boolean; mode: string; when: AgentWhen } | undefined): AgentWhen {
    return agent && agent.enabled && agent.mode !== 'off' ? agent.when : 'always';
}
