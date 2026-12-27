import type { TFunction } from 'i18next';
import { CHANNELS, changeText, type InstructionSection } from './procedures';
import type { AgentFollowUp, AgentPersonality, AgentSettings, AgentSkill } from './types';

/*
 * Varios agentes por función (0.23.0, docs/diseno/varios-agentes.md): tipos de la API (§3.7) y la lógica pura del
 * estudio, las reglas de «A quién va cada chat», «Pruébalo», la bandeja y «Desempeño», con pruebas (agents.test.ts).
 * La clave del principal es `main` en todas partes; el principal no viene en la lista de agentes.
 */

export const MAIN_AGENT = 'main';
/** Lo que se manda a «Pruébalo» para que decidan las reglas (`POST agent/sandbox {agent: 'route'}`). */
export const ROUTE_AGENT = 'route';

export const AGENT_ROLES = ['sales', 'support', 'collections', 'booking', 'custom'] as const;
export type AgentRole = (typeof AGENT_ROLES)[number];
export const AGENT_KEY_RE = /^[a-z0-9_]{2,32}$/;
export const AGENT_LIMITS = { name: 40, description: 300, avatar: 8, transferWhen: 300, assignees: 10, rules: 20, topicText: 200, simulateText: 1000 } as const;

/** Los temas de fábrica de una regla (`AgentRouting`) y uno propio con su descripción corta. */
export const ROUTING_TOPICS = ['purchase', 'order', 'complaint', 'payment', 'booking', 'custom'] as const;
export type RoutingTopic = (typeof ROUTING_TOPICS)[number];
export const RULE_SOURCES = ['any', 'ad'] as const;
export const RULE_CUSTOMERS = ['any', 'new', 'returning'] as const;
export const RULE_HOURS = ['any', 'open', 'closed'] as const;
export type RuleChannel = (typeof CHANNELS)[number];

/** Lo que cada agente puede personalizar; `null` = usa lo del principal (`AgentRow.own`). */
export const OWN_FIELDS = ['persona_name', 'personality', 'scope', 'instruction_sections', 'skills', 'actions', 'discount_rules', 'follow_up', 'max_steps'] as const;
export type OwnField = (typeof OWN_FIELDS)[number];

export interface AgentOwn {
    persona_name: string | null;
    personality: AgentPersonality | null;
    scope: string | null;
    instruction_sections: InstructionSection[] | null;
    skills: (Record<AgentSkill, boolean> & { actions?: boolean }) | null;
    /** Claves de las acciones de la 0.22.0 que puede usar; `null` = todas las activas. */
    actions: string[] | null;
    discount_rules: AgentSettings['discount_rules'] | null;
    follow_up: AgentFollowUp | null;
    max_steps: number | null;
}

/** «Pasar a otro agente»: encendido por defecto, a cuáles (`null` = todos) y cuándo (lo lee el agente). */
export interface AgentTransfer {
    enabled: boolean;
    to: string[] | null;
    when: string | null;
}

export interface AgentStats {
    chats: number;
    resolved: number;
    /** 0.94.0: los que terminaron en un caso. */
    cases: number;
    handoffs: number;
    transfers_out: number;
    transfers_in: number;
    avg_score: number | null;
    revenue: string;
    orders: number;
}

export interface AgentRow {
    key: string;
    name: string;
    role: AgentRole;
    avatar: string | null;
    description: string | null;
    /** Pausar y reanudar es al instante (fuera del borrador). */
    status: 'active' | 'paused';
    /** Nunca publicado: no atiende hasta publicar. */
    is_new: boolean;
    /** Se borra al publicar. */
    pending_delete: boolean;
    own: AgentOwn;
    transfer: AgentTransfer;
    /** Las personas entre las que asigna cuando este agente pasa el chat al equipo (vacío = las reglas de siempre). */
    handoff_assignees: string[];
    stats_30d: AgentStats;
}

export interface RuleConditions {
    channels: RuleChannel[];
    /** Cuentas conectadas concretas (`cha_…`). */
    accounts: string[];
    source: (typeof RULE_SOURCES)[number];
    customer: (typeof RULE_CUSTOMERS)[number];
    hours: (typeof RULE_HOURS)[number];
    topic: RoutingTopic | null;
    topic_text: string | null;
}

export interface RoutingRule {
    agent: string;
    conditions: RuleConditions;
}

export interface AgentTemplate {
    role: AgentRole;
    name: string;
    avatar: string | null;
    description: string | null;
    available: boolean;
    reason: string | null;
}

export interface RoutingAccount {
    id: string;
    channel: string;
    name: string;
}

export interface AgentsResponse {
    agents: AgentRow[];
    /** Las cifras de 30 días del principal (las mismas que cada agente); null con un hub de antes. */
    main_stats?: AgentStats | null;
    routing: RoutingRule[];
    limits: { max: number; used: number; upgrade_plan: string | null };
    templates: AgentTemplate[];
    topics: { key: string; label: string }[];
    accounts: RoutingAccount[];
}

export interface AgentDetailResponse {
    agent: AgentRow;
    /** El valor que rige de cada parte: lo del agente o, si no lo define, lo del principal. */
    effective: Partial<AgentOwn>;
}

export interface SimulateInput {
    channel: RuleChannel;
    account_id?: string | null;
    source: 'any' | 'ad';
    customer: 'new' | 'returning';
    hours: 'open' | 'closed';
    text: string;
    view?: 'draft' | 'published';
}

export interface SimulateResult {
    agent: string;
    rule: number | null;
    topic: string | null;
    confidence: number | null;
    why: string | null;
}

/** Cómo se ve un agente en cualquier lado (la fila de la bandeja, la línea de tiempo, el selector). */
export interface AgentBadge {
    key: string;
    name: string;
    avatar: string | null;
}

/** Lo que hace falta para decir los nombres: los agentes, las cuentas conectadas y el nombre del principal. */
export interface AgentLookup {
    agents: readonly AgentBadge[];
    accounts?: readonly RoutingAccount[];
    main: AgentBadge;
}

/* ---- Lo que llega de la API ---- */

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
const str = (v: unknown): string | null => (typeof v === 'string' ? v : null);
const num = (v: unknown, fallback = 0): number => (typeof v === 'number' && Number.isFinite(v) ? v : fallback);
const list = <T>(v: unknown): T[] => (Array.isArray(v) ? (v as T[]) : []);

function ownOf(v: unknown): AgentOwn {
    const o = isRecord(v) ? v : {};
    const pick = <K extends OwnField>(k: K) => (o[k] === undefined ? null : (o[k] as AgentOwn[K]));
    return {
        persona_name: pick('persona_name'),
        personality: pick('personality'),
        scope: pick('scope'),
        instruction_sections: pick('instruction_sections'),
        skills: pick('skills'),
        actions: pick('actions'),
        discount_rules: pick('discount_rules'),
        follow_up: pick('follow_up'),
        max_steps: pick('max_steps'),
    };
}

/** Las cifras de 30 días de un agente, con 0 en lo que falte. */
function statsOf(stats: Record<string, unknown>): AgentStats {
    return {
        chats: num(stats.chats),
        resolved: num(stats.resolved),
        cases: num(stats.cases),
        handoffs: num(stats.handoffs),
        transfers_out: num(stats.transfers_out),
        transfers_in: num(stats.transfers_in),
        avg_score: typeof stats.avg_score === 'number' ? stats.avg_score : null,
        revenue: str(stats.revenue) ?? (typeof stats.revenue === 'number' ? String(stats.revenue) : '0'),
        orders: num(stats.orders),
    };
}

/** Una fila de agente con lo que falte en su valor por defecto (un hub de antes, o una respuesta a medias). */
export function normalizeAgent(v: unknown): AgentRow | null {
    if (!isRecord(v) || typeof v.key !== 'string') return null;
    const transfer = isRecord(v.transfer) ? v.transfer : {};
    const stats = isRecord(v.stats_30d) ? v.stats_30d : {};
    const role = (AGENT_ROLES as readonly string[]).includes(String(v.role)) ? (v.role as AgentRole) : 'custom';
    return {
        key: v.key,
        name: str(v.name) ?? v.key,
        role,
        avatar: str(v.avatar),
        description: str(v.description),
        status: v.status === 'paused' ? 'paused' : 'active',
        is_new: v.is_new === true,
        pending_delete: v.pending_delete === true,
        own: ownOf(v.own),
        transfer: {
            enabled: transfer.enabled !== false,
            to: Array.isArray(transfer.to) ? transfer.to.filter((x): x is string => typeof x === 'string') : null,
            when: str(transfer.when),
        },
        handoff_assignees: list<unknown>(v.handoff_assignees).filter((x): x is string => typeof x === 'string'),
        stats_30d: statsOf(stats),
    };
}

/** El plan que da más agentes: un nombre o `{name}`; si no llega, null. */
export function upgradePlanName(v: unknown): string | null {
    if (typeof v === 'string' && v.trim() !== '') return v;
    if (isRecord(v) && typeof v.name === 'string') return v.name;
    return null;
}

export function normalizeConditions(v: unknown): RuleConditions {
    const c = isRecord(v) ? v : {};
    const topic = (ROUTING_TOPICS as readonly string[]).includes(String(c.topic)) ? (c.topic as RoutingTopic) : null;
    return {
        channels: list<unknown>(c.channels).filter((x): x is RuleChannel => (CHANNELS as readonly unknown[]).includes(x)),
        accounts: list<unknown>(c.accounts).filter((x): x is string => typeof x === 'string'),
        source: c.source === 'ad' ? 'ad' : 'any',
        customer: c.customer === 'new' || c.customer === 'returning' ? c.customer : 'any',
        hours: c.hours === 'open' || c.hours === 'closed' ? c.hours : 'any',
        topic,
        topic_text: topic === 'custom' ? (str(c.topic_text) ?? '') : null,
    };
}

/**
 * La respuesta de `GET agent/agents` con todo en su forma (sin agentes, todo vacío): así una pantalla que la pide no se
 * cae si el hub todavía no la tiene o responde otra cosa.
 */
export function normalizeAgents(data: unknown): AgentsResponse {
    const d = isRecord(data) ? data : {};
    const limits = isRecord(d.limits) ? d.limits : {};
    const agents = list<unknown>(d.agents)
        .map(normalizeAgent)
        .filter((a): a is AgentRow => a !== null);
    return {
        agents,
        main_stats: isRecord(d.main_stats_30d) ? statsOf(d.main_stats_30d) : null,
        routing: list<unknown>(d.routing)
            .filter(isRecord)
            .filter((r) => typeof r.agent === 'string')
            .map((r) => ({ agent: r.agent as string, conditions: normalizeConditions(r.conditions) })),
        limits: { max: num(limits.max, 0), used: num(limits.used, agents.length), upgrade_plan: upgradePlanName(limits.upgrade_plan) },
        templates: list<unknown>(d.templates)
            .filter(isRecord)
            .filter((x) => typeof x.role === 'string')
            .map((x) => ({
                role: (AGENT_ROLES as readonly string[]).includes(String(x.role)) ? (x.role as AgentRole) : 'custom',
                name: str(x.name) ?? '',
                avatar: str(x.avatar),
                description: str(x.description),
                available: x.available !== false,
                reason: str(x.reason),
            })),
        topics: list<unknown>(d.topics)
            .filter(isRecord)
            .map((x) => ({ key: str(x.key) ?? '', label: str(x.label) ?? '' }))
            .filter((x) => x.key !== ''),
        accounts: list<unknown>(d.accounts)
            .filter(isRecord)
            .map((x) => ({ id: str(x.id) ?? '', channel: str(x.channel) ?? '', name: str(x.name) ?? '' }))
            .filter((x) => x.id !== ''),
    };
}

/* ---- Nombres ---- */

/** El agente de una clave: el principal, uno de la lista o, si ya no está, la clave con el robot. */
export function agentBadge(key: string | null | undefined, lookup: AgentLookup): AgentBadge {
    if (!key || key === MAIN_AGENT) return lookup.main;
    return lookup.agents.find((a) => a.key === key) ?? { key, name: key, avatar: null };
}

/** El canal junto al nombre de una cuenta en las reglas: nada si el nombre ya lo dice («Chat de la web · tusitio.co»). */
export function accountChannelTag(t: TFunction, a: Pick<RoutingAccount, 'name' | 'channel'>): string | null {
    const channel = t(`agent.page.channel.${a.channel}`, { defaultValue: a.channel });
    return a.name.toLocaleLowerCase('es').includes(channel.toLocaleLowerCase('es')) ? null : channel;
}

/** La función bajo el nombre de un agente: nada si el nombre ya la dice («Ventas» no lleva «Ventas» debajo). */
export function roleLine(t: TFunction, a: Pick<AgentRow, 'name' | 'role'>): string | null {
    const role = t(`agent.agents.roles.${a.role}`);
    return role.trim().toLocaleLowerCase('es') === a.name.trim().toLocaleLowerCase('es') ? null : role;
}

/** El título de una plantilla en «Nuevo agente»: la de en blanco se llama así, no «Nuevo agente» como el diálogo. */
export function templateTitle(t: TFunction, tpl: Pick<AgentTemplate, 'role' | 'name'>): string {
    if (tpl.role === 'custom') return t('agent.agents.templates.blank');
    return tpl.name || t(`agent.agents.roles.${tpl.role}`);
}

/** «🧰 Soporte» (sin emoji, el robot). */
export function agentLabel(a: Pick<AgentBadge, 'name' | 'avatar'>): string {
    return `${a.avatar?.trim() || '🤖'} ${a.name}`;
}

/* ---- Lo que personaliza cada agente ---- */

/** ¿Usa lo del principal en esta parte? (`null` o sin llegar = sí). */
export function inherits(own: Partial<AgentOwn>, field: OwnField): boolean {
    return own[field] === null || own[field] === undefined;
}

const clone = <T>(v: T): T => (v === null || v === undefined ? v : (JSON.parse(JSON.stringify(v)) as T));

/**
 * Con qué empieza «Personalizar»: lo que rige hoy, que es lo del principal (el borrador que se está editando). Las
 * instrucciones empiezan con las secciones del principal que **no** comparte (las compartidas las lee igual) y las
 * acciones, con todas las activas.
 */
export function customizeStart<K extends OwnField>(field: K, principal: AgentSettings, activeActions: readonly string[] = []): NonNullable<AgentOwn[K]> {
    const start: Record<OwnField, unknown> = {
        persona_name: principal.persona_name ?? '',
        personality: principal.personality,
        scope: principal.scope ?? '',
        instruction_sections: (principal.instruction_sections ?? []).filter((x) => x.shared !== true).map((x) => ({ ...x, shared: false })),
        skills: principal.skills,
        actions: [...activeActions],
        discount_rules: principal.discount_rules,
        follow_up: principal.follow_up,
        max_steps: principal.max_steps,
    };
    return clone(start[field]) as NonNullable<AgentOwn[K]>;
}

/** Lo que se edita de un agente en el estudio: su identidad, lo que personaliza y sus traspasos. */
export interface AgentDraft {
    name: string;
    avatar: string | null;
    description: string;
    own: AgentOwn;
    transfer: AgentTransfer;
    handoff_assignees: string[];
}

export function draftOfAgent(a: AgentRow): AgentDraft {
    return {
        name: a.name,
        avatar: a.avatar,
        description: a.description ?? '',
        own: clone(a.own),
        transfer: clone(a.transfer),
        handoff_assignees: [...a.handoff_assignees],
    };
}

export interface AgentUpdatePayload {
    name?: string;
    avatar?: string | null;
    description?: string | null;
    own?: Partial<AgentOwn>;
    transfer?: AgentTransfer;
    handoff_assignees?: string[];
}

const same = (a: unknown, b: unknown) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

/** Las secciones de un agente como se guardan: sin las vacías, recortadas y sin la marca de compartir (es del principal). */
function ownSections(sections: InstructionSection[]): InstructionSection[] {
    return sections
        .filter((s) => s.body.trim() !== '')
        .map((s) => {
            const rest: InstructionSection = { ...s, title: s.title.trim(), body: s.body.trim() };
            delete rest.shared;
            return rest;
        });
}

/**
 * Lo que se manda al guardar (`PUT agent/agents/{key}`): solo lo que cambió. Volver a «usar lo del principal» manda
 * `null` en esa parte; los textos vacíos van como null.
 */
export function agentUpdatePayload(original: AgentRow, draft: AgentDraft): AgentUpdatePayload {
    const out: AgentUpdatePayload = {};
    if (draft.name.trim() !== original.name) out.name = draft.name.trim();
    if ((draft.avatar ?? null) !== (original.avatar ?? null)) out.avatar = draft.avatar?.trim() || null;
    if ((draft.description.trim() || null) !== (original.description?.trim() || null)) out.description = draft.description.trim() || null;
    const own: Partial<AgentOwn> = {};
    for (const field of OWN_FIELDS) {
        let next: unknown = draft.own[field];
        if (field === 'persona_name' && typeof next === 'string') next = next.trim() === '' ? '' : next.trim();
        if (field === 'instruction_sections' && Array.isArray(next)) next = ownSections(next as InstructionSection[]);
        if (!same(next, original.own[field])) (own as Record<string, unknown>)[field] = next ?? null;
    }
    if (Object.keys(own).length > 0) out.own = own;
    const transfer = { enabled: draft.transfer.enabled, to: draft.transfer.to, when: draft.transfer.when?.trim() || null };
    if (!same(transfer, original.transfer)) out.transfer = transfer;
    if (!same(draft.handoff_assignees, original.handoff_assignees)) out.handoff_assignees = draft.handoff_assignees.slice(0, AGENT_LIMITS.assignees);
    return out;
}

/** Cómo estaba lo que se cambió (0.77.0): el hub avisa si otra persona cambió lo mismo entre tanto. */
export function agentUpdateBase(original: AgentRow, payload: AgentUpdatePayload): Record<string, unknown> {
    const { own, ...rest } = payload;
    const base: Record<string, unknown> = Object.fromEntries(Object.keys(rest).map((k) => [k, original[k as keyof AgentRow] ?? null]));
    if (own) base.own = Object.fromEntries(Object.keys(own).map((k) => [k, original.own[k as keyof AgentOwn] ?? null]));
    return base;
}

export function isEmptyUpdate(p: AgentUpdatePayload): boolean {
    return Object.keys(p).length === 0;
}

/** Por qué no se puede guardar todavía (la clave de `agent.agents.errors`), o null. */
export function agentDraftProblem(d: AgentDraft): 'name' | 'nameLong' | 'descriptionLong' | 'whenLong' | null {
    if (d.name.trim() === '') return 'name';
    if (d.name.trim().length > AGENT_LIMITS.name) return 'nameLong';
    if (d.description.length > AGENT_LIMITS.description) return 'descriptionLong';
    if ((d.transfer.when ?? '').length > AGENT_LIMITS.transferWhen) return 'whenLong';
    return null;
}

/**
 * Los ajustes como los ve el editor de un agente: los del principal (el borrador que se está editando) con lo que el
 * agente personaliza encima. Las instrucciones que hereda se muestran sin las compartidas (esas las lee igual y se
 * muestran aparte). Su emoji es parte de su identidad.
 */
export function agentSettingsView(principal: AgentSettings, draft: AgentDraft): AgentSettings {
    const own = draft.own;
    return {
        ...principal,
        avatar: draft.avatar,
        persona_name: own.persona_name ?? principal.persona_name,
        personality: own.personality ?? principal.personality,
        scope: own.scope ?? principal.scope,
        instruction_sections: own.instruction_sections ?? (principal.instruction_sections ?? []).filter((x) => x.shared !== true),
        skills: own.skills ?? principal.skills,
        discount_rules: own.discount_rules ?? principal.discount_rules,
        follow_up: own.follow_up ?? principal.follow_up,
        max_steps: own.max_steps ?? principal.max_steps,
    };
}

/** Lo que una pantalla del principal cambia (`set(patch)`) llevado al agente: lo suyo y su emoji; lo demás no aplica. */
export function applySettingsPatch(draft: AgentDraft, patch: Partial<AgentSettings>): AgentDraft {
    const own = { ...draft.own };
    let avatar = draft.avatar;
    for (const [k, v] of Object.entries(patch)) {
        if (k === 'avatar') avatar = (v as string | null) ?? null;
        else if ((OWN_FIELDS as readonly string[]).includes(k)) (own as Record<string, unknown>)[k] = v;
    }
    return { ...draft, avatar, own };
}

/** Las secciones del principal que todos los agentes leen (van después de las propias de cada uno). */
export function sharedSections(principal: Pick<AgentSettings, 'instruction_sections'>): InstructionSection[] {
    return (principal.instruction_sections ?? []).filter((x) => x.shared === true && x.body.trim() !== '');
}

/** ¿Este procedimiento lo usa el agente? (`agents` null o sin llegar = todos). */
export function procedureForAgent(agents: readonly string[] | null | undefined, key: string): boolean {
    return !Array.isArray(agents) || agents.includes(key);
}

/** Quién usa un procedimiento, corto: «Todos los agentes» o «🤖 Principal, 🧰 Soporte». */
export function procedureAgentsText(t: TFunction, agents: readonly string[] | null | undefined, lookup: AgentLookup): string {
    if (!Array.isArray(agents)) return t('agent.agents.procedureAll');
    if (agents.length === 0) return t('agent.agents.procedureNone');
    return agents.map((k: string) => (k === MAIN_AGENT ? agentLabel({ name: t('agent.agents.main'), avatar: lookup.main.avatar }) : agentLabel(agentBadge(k, lookup)))).join(', ');
}

/* ---- Dónde se edita lo de cada agente en el estudio ---- */

/**
 * Qué es cada parte del estudio cuando hay varios agentes: `agent` (cada agente tiene lo suyo: cómo habla,
 * instrucciones, procedimientos, lo que hace, seguimiento y la prueba), `shared` (lo comparten todos: lo que sabe, las
 * reglas aprendidas, los comentarios de las redes, los correos, el horario, los avisos y traspasos con la revisión de una persona,
 * ordenar el chat, cómo aprende y «Por revisar») o
 * `global` (del estudio entero: resumen, desempeño, historial, revisión y la lista de agentes).
 */
export function partScope(section: string, part: string | null): 'agent' | 'shared' | 'global' {
    switch (section) {
        case 'conocimiento':
            return part === 'instrucciones' || part === 'procedimientos' ? 'agent' : 'shared';
        case 'atiende':
            return part === 'comentarios' || part === 'correo' || part === 'horario' || part === 'avisos' || part === 'cobros' || part === 'ordenar' ? 'shared' : 'agent';
        case 'probar':
            return part === 'casos' ? 'global' : 'agent';
        case 'revisar':
        case 'aprendizaje':
            return 'shared';
        default:
            return 'global';
    }
}

/** El agente de la URL (`?agente=`): uno de la lista o el principal. */
export function selectedAgent(params: URLSearchParams, agents: readonly Pick<AgentRow, 'key'>[]): string {
    const raw = params.get('agente') ?? '';
    return raw !== '' && raw !== MAIN_AGENT && agents.some((a) => a.key === raw) ? raw : MAIN_AGENT;
}

/** La misma URL con otro agente (el principal va sin `agente`). */
export function withAgent(params: URLSearchParams, key: string): URLSearchParams {
    const next = new URLSearchParams(params);
    if (key === MAIN_AGENT) next.delete('agente');
    else next.set('agente', key);
    return next;
}

/** El estado de un agente en la lista: se borra al publicar, nuevo sin publicar, en pausa o activo. */
export function agentState(a: Pick<AgentRow, 'status' | 'is_new' | 'pending_delete'>): 'deleting' | 'new' | 'paused' | 'active' {
    if (a.pending_delete) return 'deleting';
    if (a.is_new) return 'new';
    return a.status === 'paused' ? 'paused' : 'active';
}

/** Mover un elemento arriba o abajo (el orden de las reglas y de los agentes). */
export function moveItem<T>(items: readonly T[], index: number, delta: -1 | 1): T[] {
    const to = index + delta;
    if (index < 0 || index >= items.length || to < 0 || to >= items.length) return [...items];
    const out = [...items];
    const [item] = out.splice(index, 1);
    if (item !== undefined) out.splice(to, 0, item);
    return out;
}

/** A quién puede pasar un agente: los demás agentes activos (sin borrar) y el principal. */
export function transferTargets(from: string, agents: readonly Pick<AgentRow, 'key' | 'status' | 'pending_delete'>[]): string[] {
    const others = agents.filter((a) => a.key !== from && a.status === 'active' && !a.pending_delete).map((a) => a.key);
    return from === MAIN_AGENT ? others : [MAIN_AGENT, ...others];
}

/* ---- «A quién va cada chat» ---- */

export function emptyConditions(): RuleConditions {
    return { channels: [], accounts: [], source: 'any', customer: 'any', hours: 'any', topic: null, topic_text: null };
}

/** ¿La regla se cumple siempre? (sin ninguna condición: las de abajo nunca se usan). */
export function ruleAlways(c: RuleConditions): boolean {
    return c.channels.length === 0 && c.accounts.length === 0 && c.source === 'any' && c.customer === 'any' && c.hours === 'any' && c.topic === null;
}

/** Por qué una regla no se puede guardar (la clave de `agent.agents.rules.errors`), o null. */
export function ruleProblem(rule: RoutingRule): 'agent' | 'topicText' | 'topicTextLong' | null {
    if (rule.agent === '' || rule.agent === MAIN_AGENT) return 'agent';
    if (rule.conditions.topic === 'custom') {
        const text = (rule.conditions.topic_text ?? '').trim();
        if (text === '') return 'topicText';
        if (text.length > AGENT_LIMITS.topicText) return 'topicTextLong';
    }
    return null;
}

/** Una regla como se guarda: cuentas de los canales elegidos, el texto del tema solo si es propio. */
export function rulePayload(rule: RoutingRule): RoutingRule {
    const c = rule.conditions;
    return {
        agent: rule.agent,
        conditions: {
            channels: [...new Set(c.channels)],
            accounts: [...new Set(c.accounts)],
            source: c.source,
            customer: c.customer,
            hours: c.hours,
            topic: c.topic,
            topic_text: c.topic === 'custom' ? (c.topic_text ?? '').trim() : null,
        },
    };
}

/** Una parte de la frase de una regla: «llega por» + **WhatsApp de cobros**. */
export interface RulePart {
    key: 'channels' | 'accounts' | 'source' | 'customer' | 'hours' | 'topic';
    lead: string;
    value: string;
}

/** Las condiciones de una regla en palabras, en el orden en que se leen. */
export function ruleParts(t: TFunction, c: RuleConditions, lookup: Pick<AgentLookup, 'accounts'>): RulePart[] {
    const parts: RulePart[] = [];
    const or = t('agent.agents.rules.or');
    if (c.accounts.length > 0) {
        const names = c.accounts.map((id) => lookup.accounts?.find((a) => a.id === id)?.name || t('agent.agents.rules.unknownAccount'));
        parts.push({ key: 'accounts', lead: t('agent.agents.rules.lead.accounts'), value: names.join(or) });
    } else if (c.channels.length > 0) {
        parts.push({ key: 'channels', lead: t('agent.agents.rules.lead.channels'), value: c.channels.map((ch) => t(`agent.page.channel.${ch}`, { defaultValue: ch })).join(or) });
    }
    if (c.source === 'ad') parts.push({ key: 'source', lead: t('agent.agents.rules.lead.source'), value: t('agent.agents.rules.value.ad') });
    if (c.customer !== 'any') parts.push({ key: 'customer', lead: t(`agent.agents.rules.lead.customer_${c.customer}`), value: t(`agent.agents.rules.value.customer_${c.customer}`) });
    // «Si llega por WhatsApp y fuera de tu horario»: después de «llega por…» no se repite «llega».
    if (c.hours !== 'any') {
        const after = parts.some((p) => p.key === 'channels' || p.key === 'accounts');
        parts.push({ key: 'hours', lead: after ? '' : t('agent.agents.rules.lead.hours'), value: t(`agent.agents.rules.value.hours_${c.hours}`) });
    }
    if (c.topic !== null) {
        const value = c.topic === 'custom' ? (c.topic_text ?? '').trim() || t('agent.agents.rules.value.topic_custom_empty') : t(`agent.agents.rules.value.topic_${c.topic}`);
        parts.push({ key: 'topic', lead: t(`agent.agents.rules.lead.topic_${c.topic}`), value });
    }
    return parts;
}

/** Una regla en una frase: «Si llega por WhatsApp de cobros → 💳 Cobranza». Sin condiciones: «Todos los chats → …». */
export function ruleText(t: TFunction, rule: RoutingRule, lookup: AgentLookup): string {
    const parts = ruleParts(t, rule.conditions, lookup);
    const agent = agentLabel(agentBadge(rule.agent, lookup));
    if (parts.length === 0) return t('agent.agents.rules.alwaysSentence', { agent });
    return t('agent.agents.rules.sentence', { when: parts.map((p) => (p.lead ? `${p.lead} ${p.value}` : p.value)).join(t('agent.agents.rules.and')), agent });
}

/** Lo que atiende un agente según las reglas, corto para la lista: «WhatsApp de cobros · pagos o cobros». */
export function rulesSummary(t: TFunction, key: string, rules: readonly RoutingRule[], lookup: Pick<AgentLookup, 'accounts'>): string[] {
    return rules
        .filter((r) => r.agent === key)
        .map((r) => {
            const parts = ruleParts(t, r.conditions, lookup);
            return parts.length === 0 ? t('agent.agents.rules.allChats') : parts.map((p) => p.value).join(' · ');
        });
}

/** Las reglas que apuntan a un agente que ya no está (borrado) o en pausa: se saltan. */
export function skippedRule(rule: RoutingRule, agents: readonly Pick<AgentRow, 'key' | 'status' | 'pending_delete'>[]): 'missing' | 'paused' | null {
    const a = agents.find((x) => x.key === rule.agent);
    if (!a || a.pending_delete) return 'missing';
    return a.status === 'paused' ? 'paused' : null;
}

/** «Probar una situación» en palabras: quién lo atendería y por qué regla, o por qué ninguna. */
export function simulateSummary(t: TFunction, r: SimulateResult, lookup: AgentLookup): { title: string; detail: string | null } {
    const agent = agentLabel(agentBadge(r.agent, lookup));
    const title = r.rule === null ? t('agent.agents.simulate.noRule', { agent }) : t('agent.agents.simulate.byRule', { agent, number: r.rule + 1 });
    const parts: string[] = [];
    if (r.topic) parts.push(t('agent.agents.simulate.topic', { topic: topicName(t, r.topic) }));
    // Con una regla, el porqué del hub («Se cumple la regla 1: …») repite el título y la tarjeta de la regla.
    if (r.why && r.rule === null) parts.push(r.why);
    return { title, detail: parts.length > 0 ? parts.join(' · ') : null };
}

/** El nombre de un tema de fábrica («pagos o cobros»); uno propio o desconocido, tal cual. */
export function topicName(t: TFunction, topic: string): string {
    return (ROUTING_TOPICS as readonly string[]).includes(topic) && topic !== 'custom' ? t(`agent.agents.rules.value.topic_${topic}`) : topic;
}

/* ---- Plan ---- */

/** «2 de 3 agentes» y si ya está lleno. */
export function limitState(limits: AgentsResponse['limits'], agents: readonly Pick<AgentRow, 'pending_delete'>[]): { used: number; max: number; full: boolean } {
    const used = Math.max(limits.used, agents.filter((a) => !a.pending_delete).length);
    return { used, max: limits.max, full: used >= limits.max };
}

/** El 422 de crear de más: `{code: 'limit', upgrade_plan}` (`null` si es otro error). */
export function limitError(err: unknown): { upgrade_plan: string | null; message: string | null } | null {
    if (!isRecord(err)) return null;
    const body = (err as { body?: unknown }).body;
    if (!isRecord(body) || body.code !== 'limit') return null;
    return { upgrade_plan: upgradePlanName(body.upgrade_plan), message: str(body.message) };
}

/* ---- «Pruébalo» con varios agentes ---- */

export interface SandboxAgentResult {
    agent?: AgentBadge | null;
    routed?: { rule: number | null; topic: string | null } | null;
    transfers?: { from: string; to: string; reason: string | null }[];
}

/** Las líneas de la prueba: quién tomó el chat (y por qué regla) y cada traspaso con su motivo. */
export function sandboxAgentLines(t: TFunction, r: SandboxAgentResult, lookup: AgentLookup, routed: boolean): string[] {
    const lines: string[] = [];
    const transfers = Array.isArray(r.transfers) ? r.transfers : [];
    const first = transfers[0]?.from ?? r.agent?.key ?? null;
    if (routed && first !== null) {
        const agent = agentLabel(agentBadge(first, lookup));
        const rule = r.routed?.rule ?? null;
        lines.push(rule === null ? t('agent.agents.sandbox.routedDefault', { agent }) : t('agent.agents.sandbox.routedRule', { agent, number: rule + 1 }));
    }
    for (const tr of transfers) {
        const values = { from: agentLabel(agentBadge(tr.from, lookup)), to: agentLabel(agentBadge(tr.to, lookup)), reason: tr.reason ?? '' };
        lines.push(t(tr.reason ? 'agent.agents.sandbox.transfer' : 'agent.agents.sandbox.transferNoReason', values));
    }
    return lines;
}

/* ---- Desempeño por agente ---- */

export interface AgentPerformanceRow {
    key: string;
    name: string;
    avatar: string | null;
    chats: number;
    resolved: number;
    /** 0.94.0: los que terminaron en un caso. */
    cases: number;
    handoffs: number;
    transfers_out: number;
    transfers_in: number;
    avg_score: number | null;
    revenue: string;
    orders: number;
}

/** Las filas de «Por agente» en su forma, el principal primero y después las demás por chats. */
export function byAgentRows(v: unknown): AgentPerformanceRow[] {
    return list<unknown>(v)
        .filter(isRecord)
        .filter((r) => typeof r.key === 'string')
        .map((r) => ({
            key: r.key as string,
            name: str(r.name) ?? (r.key as string),
            avatar: str(r.avatar),
            chats: num(r.chats),
            resolved: num(r.resolved),
            cases: num(r.cases),
            handoffs: num(r.handoffs),
            transfers_out: num(r.transfers_out),
            transfers_in: num(r.transfers_in),
            avg_score: typeof r.avg_score === 'number' ? r.avg_score : null,
            revenue: str(r.revenue) ?? (typeof r.revenue === 'number' ? String(r.revenue) : '0'),
            orders: num(r.orders),
        }))
        .sort((a, b) => (a.key === MAIN_AGENT ? -1 : b.key === MAIN_AGENT ? 1 : b.chats - a.chats));
}

/** La parte de los chats que resolvió sin una persona, sin contar los que terminaron en un caso (null si no queda ninguno). */
export function resolvedShare(row: Pick<AgentPerformanceRow, 'chats' | 'resolved'> & { cases?: number }): number | null {
    const rest = row.chats - (row.cases ?? 0);
    return rest > 0 ? row.resolved / rest : null;
}

/* ---- «Antes / Después» de la barra de publicar ---- */

/**
 * Cómo se lee un cambio de agentes o de reglas al publicar: las reglas en frases («1. Si llega por WhatsApp → 💳
 * Cobranza») y un agente por partes («Nombre: Soporte», «Personalidad: usa lo del principal»). Lo demás, como siempre.
 */
export function agentChangeText(t: TFunction, kind: string, value: unknown, fields: string[] | undefined, lookup: AgentLookup): string {
    const isRule = (v: unknown): v is { agent: string; conditions: unknown } => isRecord(v) && typeof v.agent === 'string';
    if (kind === 'routing') {
        if (Array.isArray(value)) return value.filter(isRule).map((r, i) => `${i + 1}. ${ruleText(t, { agent: r.agent, conditions: normalizeConditions(r.conditions) }, lookup)}`).join('\n');
        if (isRule(value)) return ruleText(t, { agent: value.agent, conditions: normalizeConditions(value.conditions) }, lookup);
        return changeText(value, fields);
    }
    if (kind === 'agent' && isRecord(value)) {
        const lines: string[] = [];
        for (const [k, v] of Object.entries(value)) {
            if (fields && fields.length > 0 && !fields.includes(k) && k !== 'own') continue;
            const label = t(`agent.agents.fields.${k}`, { defaultValue: k });
            if (k === 'status' && typeof v === 'string') lines.push(`${label}: ${t(`agent.agents.state.${v === 'paused' ? 'paused' : 'active'}`)}`);
            else if (k === 'own' && isRecord(v)) {
                for (const [field, own] of Object.entries(v)) {
                    if (fields && fields.length > 0 && !fields.includes(field) && !fields.includes('own')) continue;
                    lines.push(`${t(`agent.agents.fields.${field}`, { defaultValue: field })}: ${own === null ? t('agent.agents.inherit.badge') : changeText(own)}`);
                }
            } else if (k === 'transfer' && isRecord(v)) {
                lines.push(`${label}: ${v.enabled === false ? t('agent.agents.transfer.off') : Array.isArray(v.to) ? v.to.map((x) => agentLabel(agentBadge(String(x), lookup))).join(', ') : t('agent.agents.transfer.toAll')}`);
            } else lines.push(`${label}: ${changeText(v)}`);
        }
        return lines.join('\n');
    }
    return changeText(value, fields);
}
