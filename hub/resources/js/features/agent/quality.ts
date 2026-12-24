/*
 * Calidad medible (0.18.0, inteligencia.md §6.15): tipos y lógica pura del historial de versiones, los casos de prueba,
 * la nota de cada chat, los temas y «Experiencia». Sin React: se prueba en quality.test.ts.
 */
import type { ConfigChange, DraftSummary } from './procedures';

/* ---- Historial de versiones ---- */

export interface VersionChange {
    /** `setting`, `section`, `profile` o `procedure` (`ConfigChange['kind']`); otro texto si llega uno nuevo. */
    kind: string;
    key: string;
    name: string | null;
    /** `added`, `changed` o `removed`. */
    change: string;
    fields: string[] | null;
}

export interface AgentVersionRow {
    id: string;
    number: number;
    published_at: string;
    published_by: string | null;
    /** `switch` (0.90.0): alguien prendió o apagó el cupón o los cobros desde Acciones; vale en el momento, sin publicar. */
    source: 'publish' | 'restore' | 'undo' | 'switch';
    restored_from: number | null;
    changes: VersionChange[];
    can_undo: boolean;
    current: boolean;
}

export interface VersionsResponse {
    versions: AgentVersionRow[];
    draft: DraftSummary & { restored_from?: number | null };
    undo_minutes: number;
    can_manage: boolean;
}

export interface VersionDetail {
    version: AgentVersionRow;
    diff: ConfigChange[];
    draft: DraftSummary;
}

/** Cuántos minutos quedan para «Deshacer» una publicación (0 si ya no se puede). */
export function undoMinutesLeft(publishedAt: string, windowMinutes: number, now: number = Date.now()): number {
    const left = windowMinutes - (now - new Date(publishedAt).getTime()) / 60000;
    return left > 0 ? Math.ceil(left) : 0;
}

/* ---- Casos de prueba ---- */

export type CriterionKind = 'must' | 'must_not';
export interface TestCriterion {
    kind: CriterionKind;
    text: string;
}
export interface TestSituation {
    hours?: 'open' | 'closed';
    customer?: 'new' | 'returning';
    channel?: 'whatsapp' | 'messenger' | 'instagram' | 'web' | 'email';
    source?: 'ad' | 'other';
    /** Con varios agentes, el que atendió ese chat (0.87.0). */
    agent?: string;
}
export interface TestExpect {
    handoff: boolean | null;
    procedure: string | null;
    tools: string[];
}
export type TestStatus = 'pass' | 'fail' | 'error';

export interface TestCase {
    id: string;
    name: string;
    messages: string[];
    criteria: TestCriterion[];
    situation: TestSituation;
    expect: TestExpect;
    status: 'active' | 'off' | 'suggested';
    origin: 'own' | 'chat' | 'sandbox' | 'ai';
    from_chat: boolean;
    last_result: TestStatus | null;
    last_run_at: string | null;
    updated_at: string | null;
}

export interface TestCaseInput {
    name: string;
    messages: string[];
    criteria: TestCriterion[];
    situation: TestSituation;
    expect: TestExpect;
    status?: 'active' | 'off';
    origin?: 'own' | 'chat' | 'sandbox';
    conversation?: string;
}

export type RunTarget = 'draft' | 'published' | 'compare';
export interface TestRun {
    id: string;
    target: RunTarget;
    /** `correction` (0.87.0): comprobó una respuesta corregida desde el chat. */
    purpose: 'manual' | 'before_publish' | 'correction';
    status: 'queued' | 'running' | 'done' | 'failed';
    cases_total: number;
    passed: number;
    failed: number;
    errors: number;
    regressions: number;
    version_number: number | null;
    draft_changes: number;
    created_at: string | null;
    finished_at: string | null;
}

export interface TestResult {
    target: 'draft' | 'published';
    status: TestStatus;
    error: string | null;
    transcript: { role: 'user' | 'assistant'; content: string; status?: string; /** Lo que le preguntaría al equipo (0.87.0). */ asks?: string[]; /** Lo que le pediría permiso para hacer (0.90.0). */ wants?: string[] }[];
    verdicts: { kind: CriterionKind; text: string; pass: boolean; reason: string }[];
    checks: { check: 'handoff' | 'procedure' | 'tool' | 'numbers'; expected: unknown; actual: unknown; pass: boolean }[];
    summary: { handoff?: boolean; procedures?: string[]; tools?: string[]; turns?: number };
}

export interface RunDetail {
    run: TestRun;
    cases: { case: { id: string | null; name: string }; results: Partial<Record<'draft' | 'published', TestResult>>; regression: boolean }[];
}

export interface TestsResponse {
    cases: TestCase[];
    suggestions: TestCase[];
    last_run: TestRun | null;
    settings: QualitySettings;
    limits: { max_cases: number; daily_runs: number; runs_today: number; max_saved: number };
    procedures: { key: string; name: string }[];
    tools: string[];
    suggesting: boolean;
    suggest_result: { count: number; failed: boolean; at: string } | null;
    ai_available: boolean;
    can_manage: boolean;
}

/** Un caso vacío para el editor. */
export function emptyCase(): TestCaseInput {
    return { name: '', messages: [''], criteria: [{ kind: 'must', text: '' }], situation: {}, expect: { handoff: null, procedure: null, tools: [] } };
}

/** Lo que se manda al guardar: sin mensajes ni frases vacías y sin situaciones sin elegir. */
export function casePayload(input: TestCaseInput): TestCaseInput {
    const situation = Object.fromEntries(Object.entries(input.situation).filter(([, v]) => typeof v === 'string' && v !== '')) as TestSituation;
    return {
        ...input,
        name: input.name.trim(),
        messages: input.messages.map((m) => m.trim()).filter((m) => m !== ''),
        criteria: input.criteria.map((c) => ({ kind: c.kind, text: c.text.trim() })).filter((c) => c.text !== ''),
        situation,
    };
}

/** ¿Tiene algo que revisar? Un caso sin frases de éxito ni nada exacto que verificar no prueba nada. */
export function caseProblem(input: TestCaseInput): 'name' | 'messages' | 'nothing' | null {
    const p = casePayload(input);
    if (p.name === '') return 'name';
    if (p.messages.length === 0) return 'messages';
    if (p.criteria.length === 0 && p.expect.handoff === null && p.expect.procedure === null && p.expect.tools.length === 0) return 'nothing';
    return null;
}

/** Lo esperado de una revisión exacta en palabras: sí o no, el nombre del procedimiento o la herramienta. */
export function expectedText(value: unknown, t: (key: string) => string): string {
    if (value === true) return t('agent.tests.handoffOpt.yes');
    if (value === false) return t('agent.tests.handoffOpt.no');
    if (typeof value === 'string' || typeof value === 'number') return String(value);
    return '';
}

/** ¿La corrida sigue en marcha? (la pantalla vuelve a preguntar cada pocos segundos). */
export function runActive(run: TestRun | null | undefined): boolean {
    return run !== null && run !== undefined && (run.status === 'queued' || run.status === 'running');
}

/** El tono de una corrida: con regresiones o fallas, aviso; sin nada malo, bien. */
export function runTone(run: TestRun): 'success' | 'warning' | 'danger' | 'neutral' {
    if (runActive(run)) return 'neutral';
    if (run.status === 'failed' || run.regressions > 0) return 'danger';
    if (run.failed > 0 || run.errors > 0) return 'warning';
    return 'success';
}

/** Cuántos casos van (los que ya tienen resultado). */
export function runProgress(run: TestRun): number {
    const done = run.passed + run.failed + run.errors;
    const total = run.target === 'compare' ? run.cases_total * 2 : run.cases_total;
    return total > 0 ? Math.min(1, done / total) : 0;
}

/* ---- La nota de cada chat, los temas y «Experiencia» ---- */

export type Resolution = 'ai' | 'team' | 'unresolved';
export type Sentiment = 'positive' | 'neutral' | 'negative';
export type ReviewAction = 'taught' | 'procedure' | 'test_case' | 'dismissed';

export interface ChatScore {
    id: string;
    score: number;
    reason: string | null;
    resolution: Resolution;
    sentiment: Sentiment;
    topic: { id: string; name: string } | null;
    outcome: 'sale' | 'booking' | 'lead' | null;
    outcome_value: string | null;
    ai_involved: boolean;
    low: boolean;
    flagged_message_id: string | null;
    review_status: 'pending' | ReviewAction | null;
    scored_at: string;
    conversation?: { id: string; contact: string | null } | null;
    flagged?: { id: string; direction: 'in' | 'out'; text: string; at: string | null } | null;
}

export interface QualityOverview {
    days: number;
    scored: number;
    average: number | null;
    previous_average: number | null;
    previous_scored: number;
    ai_rate: number | null;
    team_rate: number | null;
    unresolved_rate: number | null;
    negative_rate: number | null;
    low: number;
    sales: number;
    revenue: string;
    distribution: Record<string, number>;
    daily: { date: string; average: number; chats: number }[];
    worst: ChatScore[];
}

export interface QualityTopic {
    id: string;
    name: string;
    chats: number;
    previous: number;
    change: number;
    ai_rate: number | null;
    average: number | null;
    sales: number;
    revenue: string;
}

export interface QualitySettings {
    score_chats: boolean;
    test_before_publish: boolean;
}

export interface QualityResponse {
    overview: QualityOverview;
    topics: QualityTopic[];
    settings: QualitySettings;
    usage: { month: number; cap: number };
    ai_available: boolean;
    can_manage: boolean;
    /** Varios agentes (0.23.0): las cifras de cada uno (`byAgentRows` las pone en su forma). */
    by_agent?: unknown;
}

export interface ExperienceResponse {
    items: ChatScore[];
    counts: { pending: number };
}

/** El tono de una nota: 1–2 mal, 3 a medias, 4–5 bien. */
export function scoreTone(score: number | null | undefined): 'danger' | 'warning' | 'success' | 'neutral' {
    if (score === null || score === undefined) return 'neutral';
    if (score <= 2) return 'danger';
    if (score === 3) return 'warning';
    return 'success';
}

/** La nota con una cifra decimal en el formato del país (3,7). */
export function formatScore(value: number | null | undefined, locale: string): string {
    if (value === null || value === undefined) return '—';
    return new Intl.NumberFormat(locale, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(value);
}

/** Cuánto cambió la nota frente al periodo anterior (null si falta alguna). */
export function scoreDelta(now: number | null, before: number | null): number | null {
    if (now === null || before === null) return null;
    return Math.round((now - before) * 10) / 10;
}

/** La distribución 1 a 5 como filas para la gráfica, con su parte del total. */
export function distributionRows(distribution: Record<string, number>): { score: string; chats: number; share: number }[] {
    const rows = [1, 2, 3, 4, 5].map((n) => ({ score: String(n), chats: distribution[String(n)] ?? 0 }));
    const total = rows.reduce((s, r) => s + r.chats, 0);
    return rows.map((r) => ({ ...r, share: total > 0 ? r.chats / total : 0 }));
}

/** La dirección del cambio de un tema frente a la semana anterior. */
export function topicTrend(t: Pick<QualityTopic, 'chats' | 'previous'>): 'new' | 'up' | 'down' | 'same' {
    if (t.previous === 0 && t.chats > 0) return 'new';
    if (t.chats > t.previous) return 'up';
    if (t.chats < t.previous) return 'down';
    return 'same';
}

/** La URL de la bandeja con los chats de un tema o con nota baja. */
export function inboxFilterUrl(filter: { topic?: string; topicName?: string; quality?: 'low' }): string {
    const params = new URLSearchParams();
    if (filter.quality === 'low') params.set('nota', 'baja');
    if (filter.topic) params.set('tema', filter.topic);
    if (filter.topic && filter.topicName) params.set('tema_nombre', filter.topicName.slice(0, 60));
    return `bandeja?${params.toString()}`;
}

/** El filtro de calidad de la URL de la bandeja (`?nota=baja`, `?tema=act_…`) para la API. */
export function inboxQualityFilter(params: URLSearchParams): { quality?: 'low'; topic?: string; topicName?: string; view?: 'ai' | 'needs_person' | 'mine'; status?: 'all' | 'pending' } {
    const out: { quality?: 'low'; topic?: string; topicName?: string; view?: 'ai' | 'needs_person' | 'mine'; status?: 'all' | 'pending' } = {};
    if (params.get('nota') === 'baja') out.quality = 'low';
    const topic = params.get('tema');
    if (topic && /^act_[0-9A-Z]{26}$/.test(topic)) {
        out.topic = topic;
        const name = params.get('tema_nombre')?.trim();
        if (name) out.topicName = name.slice(0, 60);
    }
    // Las cifras del estudio (0.32.0, C5, `agentInboxLink`): los que atiende la IA y los que esperan a una persona.
    const view = params.get('vista');
    if (view === 'ia') out.view = 'ai';
    if (view === 'por-atender') out.view = 'needs_person';
    // Los avisos de «Te pasaron 3 chats» (0.88.0, `Actions\TransferChats`).
    if (view === 'mios') out.view = 'mine';
    if (params.get('estado') === 'todos') out.status = 'all';
    // «43 ya están así» de un chat que sigue en espera (0.93.0, `features/flows/AlreadyList`).
    if (params.get('estado') === 'en-espera') out.status = 'pending';
    return out;
}
