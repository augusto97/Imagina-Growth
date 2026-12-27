import type { TFunction } from 'i18next';

/*
 * Procedimientos, instrucciones por secciones y borrador que se publica (0.17.0, inteligencia.md §6.14): tipos y lógica
 * pura con pruebas (procedures.test.ts). Los topes son los del hub (AgentProcedure y AgentSettings).
 */

export const PROCEDURE_LIMITS = { name: 80, trigger: 400, steps: 4000, cautions: 600, handoff: 600, example: 300 } as const;
export const INSTRUCTIONS_MAX = 8000;
export const SECTION_MAX = 3000;
export const SECTION_TITLE_MAX = 60;
export const SECTIONS_MAX = 10;
/** Las secciones que se sugieren al empezar (sus títulos y ejemplos en `agent.sections.suggested.<clave>`). */
export const SUGGESTED_SECTIONS = ['tono', 'ventas', 'limites', 'casos'] as const;

export const HOURS = ['any', 'open', 'closed'] as const;
export const CUSTOMERS = ['any', 'new', 'returning'] as const;
/** Los canales a los que se puede limitar un procedimiento o una sección (el chat de la web desde la 0.21.0; el correo desde la 0.96.0). */
export const CHANNELS = ['whatsapp', 'messenger', 'instagram', 'web', 'email'] as const;
export const SOURCES = ['any', 'ad'] as const;

/** Cuándo aplica una sección o un procedimiento: horario, canales (vacío = todos), cliente nuevo o de antes y si llegó de un anuncio. */
export interface AgentConditions {
    hours: (typeof HOURS)[number];
    channels: (typeof CHANNELS)[number][];
    customer: (typeof CUSTOMERS)[number];
    source: (typeof SOURCES)[number];
}

export const ALWAYS: AgentConditions = { hours: 'any', channels: [], customer: 'any', source: 'any' };

export interface InstructionSection {
    key: string;
    title: string;
    body: string;
    conditions: AgentConditions;
    /** Solo en las del principal (0.23.0): también la leen los demás agentes (las suyas van después). */
    shared?: boolean;
}

export interface ProcedureStats {
    chats: number;
    handoffs: number;
    orders: number;
    revenue: string;
}

export type ProcedureStatus = 'active' | 'off';
export type ProcedureOrigin = 'own' | 'template' | 'ai';

export interface AgentProcedure {
    id: string;
    key: string;
    name: string;
    trigger: string;
    steps: string;
    cautions: string | null;
    handoff: string | null;
    tools: string[];
    conditions: AgentConditions;
    condition_text: string;
    status: ProcedureStatus;
    origin: ProcedureOrigin;
    template_key: string | null;
    example: string | null;
    position: number;
    uses_count: number;
    last_used_at: string | null;
    reviewed: boolean;
    placeholders: string[];
    /** Si el agente ya lo tiene (publicado) y si lo usa ahora (publicado y activo). */
    published: boolean;
    live: boolean;
    /** Qué cambia al publicar: lo agrega, lo cambia, lo quita o nada. */
    pending: 'added' | 'changed' | 'removed' | null;
    stats: ProcedureStats;
    updated_at: string | null;
    /** Qué agentes lo usan (0.23.0): claves con `main` para el principal; `null` (o sin llegar) = todos. */
    agents?: string[] | null;
}

export interface ProceduresResponse {
    procedures: AgentProcedure[];
    suggestions: number;
    usage: { count: number; active: number; max: number; max_active: number };
    tools: string[];
    stats_days: number;
    suggesting: boolean;
    suggest_result: { count: number; failed?: boolean; at?: string } | null;
    ai_available: boolean;
    can_manage: boolean;
}

export interface ProcedureTemplate {
    key: string;
    group: string;
    name: string;
    trigger: string;
    steps: string;
    cautions: string;
    handoff: string;
    example: string;
    tools: string[];
    placeholders: string[];
    recommended: boolean;
    added: boolean;
}

export interface ProcedureInput {
    name: string;
    key?: string | null;
    trigger: string;
    steps: string;
    cautions?: string | null;
    handoff?: string | null;
    example?: string | null;
    tools?: string[];
    conditions?: AgentConditions;
    status?: ProcedureStatus;
    /** Qué agentes lo usan (0.23.0); `null` = todos. Sin el campo, el hub no lo cambia. */
    agents?: string[] | null;
}

/** Borrador y publicar: cuántos cambios esperan, desde cuándo y la última versión publicada. */
export interface DraftSummary {
    pending: number;
    updated_at: string | null;
    published_at: string | null;
    version: number | null;
}

export interface ConfigChange {
    /** `agent` y `routing` desde la 0.23.0 (varios agentes); uno que no se conoce se dice con su nombre. */
    kind: 'setting' | 'section' | 'profile' | 'procedure' | 'agent' | 'routing';
    key: string;
    name: string;
    change: 'added' | 'changed' | 'removed';
    before: unknown;
    after: unknown;
    fields?: string[];
}

export interface ConfigResponse {
    changes: ConfigChange[];
    draft: DraftSummary;
    versions: { id: string; number: number; published_at: string; published_by: string | null; changes: number }[];
    can_manage: boolean;
}

export interface InstructionIssue {
    kind: 'placeholder' | 'too_short' | 'duplicate' | 'procedure' | 'conflict' | 'duplicate_knowledge';
    fix: string;
    ref?: string;
    label?: string;
    text?: string;
    other?: string;
}

/** Lo que falta completar entre [corchetes], como lo marca el hub (`AgentProcedure::PLACEHOLDER`). */
export function placeholdersIn(text: string): string[] {
    const found = text.match(/\[[^[\]\n]{1,60}\]/gu) ?? [];
    return [...new Set(found)];
}

/** Una clave a partir del nombre: minúsculas, sin tildes y con guion bajo (igual que el hub la limpia). */
export function procedureKey(name: string): string {
    const key = name
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 40);
    return key === '' ? 'procedimiento' : key;
}

/** Por qué no se puede guardar todavía (la clave del texto en `agent.procedures.errors`), o null. */
export function procedureProblem(p: ProcedureInput): 'name' | 'trigger' | 'steps' | 'tooLong' | null {
    if (p.name.trim() === '') return 'name';
    if (p.trigger.trim() === '') return 'trigger';
    if (p.steps.trim() === '') return 'steps';
    const long =
        p.name.length > PROCEDURE_LIMITS.name ||
        p.trigger.length > PROCEDURE_LIMITS.trigger ||
        p.steps.length > PROCEDURE_LIMITS.steps ||
        (p.cautions ?? '').length > PROCEDURE_LIMITS.cautions ||
        (p.handoff ?? '').length > PROCEDURE_LIMITS.handoff ||
        (p.example ?? '').length > PROCEDURE_LIMITS.example;
    return long ? 'tooLong' : null;
}

/** Lo que se manda al guardar: textos recortados, vacíos como null y sin la clave si no se eligió. */
export function procedurePayload(p: ProcedureInput): ProcedureInput {
    const clean = (v: string | null | undefined) => (v ?? '').trim() || null;
    return {
        name: p.name.trim(),
        ...(p.key ? { key: p.key } : {}),
        trigger: p.trigger.trim(),
        steps: p.steps.trim(),
        cautions: clean(p.cautions),
        handoff: clean(p.handoff),
        example: clean(p.example),
        tools: p.tools ?? [],
        conditions: p.conditions ?? ALWAYS,
        ...(p.status ? { status: p.status } : {}),
        ...(p.agents !== undefined ? { agents: p.agents } : {}),
    };
}

/** Cuándo aplica, en palabras (la misma frase del hub: `AgentConditions::describe`). Siempre: cadena vacía. */
export function conditionText(t: TFunction, c: AgentConditions): string {
    const parts: string[] = [];
    if (c.hours !== 'any') parts.push(t(`agent.conditions.hours.${c.hours}`));
    if (c.channels.length > 0) parts.push(t('agent.conditions.channels', { list: c.channels.map((ch) => t(`agent.page.channel.${ch}`, { defaultValue: ch })).join(', ') }));
    if (c.customer !== 'any') parts.push(t(`agent.conditions.customer.${c.customer}`));
    if (c.source === 'ad') parts.push(t('agent.conditions.source.ad'));
    if (parts.length === 0) return '';
    return t('agent.conditions.only', { list: parts.join(t('agent.conditions.and')) });
}

export function isAlways(c: AgentConditions): boolean {
    return c.hours === 'any' && c.channels.length === 0 && c.customer === 'any' && c.source === 'any';
}

/** Cuántos caracteres llevan las secciones (como el hub: solo el texto, sin los títulos). */
export function sectionsLength(sections: readonly InstructionSection[]): number {
    return sections.reduce((n, s) => n + s.body.trim().length, 0);
}

/** El medidor: normal, cerca del tope (desde el 85 %) o pasado. */
export function meterTone(used: number, max: number): 'ok' | 'near' | 'over' {
    if (used > max) return 'over';
    return used >= max * 0.85 ? 'near' : 'ok';
}

/** Una sección nueva con clave única (s1, s2…) o la sugerida si todavía no está. */
export function newSection(sections: readonly InstructionSection[], suggested?: string, title = ''): InstructionSection {
    const used = new Set(sections.map((s) => s.key));
    let key = suggested && !used.has(suggested) ? suggested : '';
    for (let i = sections.length + 1; key === ''; i++) {
        if (!used.has(`s${i}`)) key = `s${i}`;
    }
    return { key, title, body: '', conditions: { ...ALWAYS } };
}

/** Mover una sección arriba o abajo (el orden es el del system). */
export function moveSection(sections: readonly InstructionSection[], index: number, delta: -1 | 1): InstructionSection[] {
    const to = index + delta;
    if (to < 0 || to >= sections.length) return [...sections];
    const out = [...sections];
    const [item] = out.splice(index, 1);
    if (item) out.splice(to, 0, item);
    return out;
}

/** Las secciones que se guardan: sin las vacías (el hub también las quita). */
export function sectionsPayload(sections: readonly InstructionSection[]): InstructionSection[] {
    return sections.filter((s) => s.body.trim() !== '').map((s) => ({ ...s, title: s.title.trim(), body: s.body.trim() }));
}

/** El filtro de la lista de procedimientos: por texto (nombre, cuándo, pasos) y estado. */
export type ProcedureFilter = 'all' | 'active' | 'off' | 'pending';

export function filterProcedures(list: readonly AgentProcedure[], query: string, filter: ProcedureFilter): AgentProcedure[] {
    const q = query
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .trim();
    const plain = (s: string) =>
        s
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .toLowerCase();
    return list.filter((p) => {
        if (filter === 'active' && p.status !== 'active') return false;
        if (filter === 'off' && p.status !== 'off') return false;
        if (filter === 'pending' && p.pending === null) return false;
        return q === '' || plain(`${p.name} ${p.trigger} ${p.steps} ${p.key}`).includes(q);
    });
}

/** Cómo se dice un valor del «Antes / Después» (texto, lista o un objeto de ajustes con sus partes). */
export function changeText(value: unknown, fields?: string[]): string {
    if (value === null || value === undefined || value === '') return '';
    if (typeof value === 'string') return value;
    if (typeof value === 'number' || typeof value === 'boolean') return String(value);
    if (Array.isArray(value)) return value.map((v) => changeText(v)).join(', ');
    if (typeof value === 'object') {
        const entries = Object.entries(value as Record<string, unknown>).filter(([k]) => !fields || fields.length === 0 || fields.includes(k));
        return entries.map(([k, v]) => `${k}: ${changeText(v)}`).join(' · ');
    }
    return '';
}
