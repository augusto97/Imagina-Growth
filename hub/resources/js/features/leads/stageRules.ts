/*
 * El agente por etapa del embudo (0.46.0, modulos.md M18): lógica pura de «Configurar etapa» (lo que hace la IA, las
 * preguntas en orden, cuándo pasa a la etapa y a los cuántos días un lead está quieto) y de las acciones de cada columna.
 * El servidor repite y manda (`StageRules`); aquí solo se arma el borrador y se avisa antes de guardar.
 */

export interface StageRules {
    /** Solo las etapas abiertas tienen reglas (ganado y perdido no). */
    editable: boolean;
    /** ¿Es la etapa que cuenta como lead calificado para Meta? */
    qualified: boolean;
    goal: string | null;
    questions: string[];
    advance_when: string | null;
    stale_days: number | null;
}

export interface StageRulesLimits {
    goal: number;
    questions: number;
    question: number;
    advance_when: number;
    stale_days: number;
}

export interface StageRulesDraft {
    goal: string;
    questions: string[];
    advance_when: string;
    stale_days: string;
    qualified: boolean;
}

export type StageRulesProblem = 'goal_long' | 'question_long' | 'too_many' | 'advance_long' | 'days';

export const DEFAULT_LIMITS: StageRulesLimits = { goal: 1200, questions: 20, question: 200, advance_when: 300, stale_days: 90 };

export function rulesDraft(rules: StageRules | null | undefined): StageRulesDraft {
    return {
        goal: rules?.goal ?? '',
        questions: rules?.questions.length ? [...rules.questions] : [''],
        advance_when: rules?.advance_when ?? '',
        stale_days: rules?.stale_days ? String(rules.stale_days) : '',
        qualified: rules?.qualified ?? false,
    };
}

export function setQuestion(list: string[], index: number, text: string): string[] {
    return list.map((q, i) => (i === index ? text : q));
}

export function addQuestion(list: string[], max: number): string[] {
    return list.length >= max ? list : [...list, ''];
}

export function removeQuestion(list: string[], index: number): string[] {
    const next = list.filter((_, i) => i !== index);
    return next.length === 0 ? [''] : next;
}

/** Sube (-1) o baja (+1) una pregunta; en los bordes no cambia nada. */
export function moveQuestion(list: string[], index: number, dir: -1 | 1): string[] {
    const to = index + dir;
    if (to < 0 || to >= list.length) return list;
    const next = [...list];
    [next[index], next[to]] = [next[to] as string, next[index] as string];
    return next;
}

/** Las preguntas que se guardan: sin vacías ni repetidas (sin importar mayúsculas), con sus espacios limpios. */
export function cleanQuestions(list: string[]): string[] {
    const seen = new Set<string>();
    const out: string[] = [];
    for (const raw of list) {
        const q = raw.replace(/\s+/g, ' ').trim();
        if (q === '' || seen.has(q.toLowerCase())) continue;
        seen.add(q.toLowerCase());
        out.push(q);
    }
    return out;
}

export function parseStaleDays(text: string): number | null {
    const t = text.trim();
    if (t === '') return null;
    return /^\d+$/.test(t) ? Number(t) : Number.NaN;
}

/** El primer problema del borrador, o null si se puede guardar. */
export function rulesProblem(draft: StageRulesDraft, limits: StageRulesLimits = DEFAULT_LIMITS): StageRulesProblem | null {
    if (draft.goal.trim().length > limits.goal) return 'goal_long';
    const questions = cleanQuestions(draft.questions);
    if (questions.length > limits.questions) return 'too_many';
    if (questions.some((q) => q.length > limits.question)) return 'question_long';
    if (draft.advance_when.trim().length > limits.advance_when) return 'advance_long';
    const days = parseStaleDays(draft.stale_days);
    if (days !== null && (Number.isNaN(days) || days < 1 || days > limits.stale_days)) return 'days';
    return null;
}

export function rulesBody(draft: StageRulesDraft) {
    const text = (v: string) => (v.trim() === '' ? null : v.replace(/\s+/g, ' ').trim());
    return {
        goal: text(draft.goal),
        questions: cleanQuestions(draft.questions),
        advance_when: text(draft.advance_when),
        stale_days: parseStaleDays(draft.stale_days),
        qualified: draft.qualified,
    };
}

/** ¿La etapa ya le dice algo a la IA? (para el punto en el encabezado de la columna). */
export function hasGuide(rules: StageRules | null | undefined): boolean {
    return rules !== null && rules !== undefined && (rules.goal !== null || rules.questions.length > 0);
}

/** La fuente de «Escribirles uno por uno» con las personas de una etapa (`OneByOneSource`). */
export function stageSource(pipelineId: string, stageKey: string): string {
    return `stage:${pipelineId}:${stageKey}`;
}

export function stageOneByOnePath(workspaceId: string, pipelineId: string, stageKey: string): string {
    const q = new URLSearchParams({ embudo: pipelineId, etapa: stageKey });
    return `/w/${workspaceId}/leads/uno-por-uno?${q.toString()}`;
}

/**
 * Las etapas a las que se les puede escribir uno por uno, por embudo (0.59.0): solo las abiertas (ganado y perdido
 * no). La página las ofrece en un selector para cambiar de etapa sin volver al embudo, o para elegir una si el enlace
 * no traía ninguna.
 */
export function oneByOneStages(pipelines: { id: string; name: string; stages: { key: string; label: string; kind: 'open' | 'won' | 'lost' }[] }[]): {
    id: string;
    name: string;
    stages: { key: string; label: string }[];
}[] {
    return pipelines
        .map((p) => ({ id: p.id, name: p.name, stages: p.stages.filter((s) => s.kind === 'open').map((s) => ({ key: s.key, label: s.label })) }))
        .filter((p) => p.stages.length > 0);
}

/** Lee `?embudo=lpl_…&etapa=…` de la página uno por uno; null si falta algo o no tiene la forma. */
export function parseStageParams(params: URLSearchParams): { pipeline: string; stage: string } | null {
    const pipeline = params.get('embudo') ?? '';
    const stage = params.get('etapa') ?? '';
    if (!/^lpl_[0-9A-Z]{26}$/.test(pipeline) || !/^[a-z][a-z0-9_]{0,31}$/.test(stage)) return null;
    return { pipeline, stage };
}

/** Cuántos días lleva el lead en su etapa (desde que entró o desde que se creó), contados enteros. */
export function quietDays(lead: { stage_changed_at: string | null; created_at: string | null }, now: number): number {
    const since = Date.parse(lead.stage_changed_at ?? lead.created_at ?? '');
    return Number.isNaN(since) ? 0 : Math.max(0, Math.floor((now - since) / 86_400_000));
}

/** Las acciones del menú de una columna del embudo según los permisos y la etapa (la SPA solo oculta: el hub decide). */
export function columnActions(
    col: { kind: 'open' | 'won' | 'lost'; count: number; rules?: StageRules },
    can: { manageServices: boolean; manageMarketing: boolean; oneByOne: boolean },
): ('configure' | 'asks' | 'oneByOne' | 'flow')[] {
    const out: ('configure' | 'asks' | 'oneByOne' | 'flow')[] = [];
    if (can.manageServices && col.kind === 'open' && col.rules?.editable !== false) out.push('configure');
    // Los datos que pide (0.92.0): también al ganar; al perder se pregunta el motivo.
    if (can.manageServices && col.kind !== 'lost') out.push('asks');
    if (can.oneByOne && col.kind === 'open' && col.count > 0) out.push('oneByOne');
    if (can.manageMarketing) out.push('flow');
    return out;
}
