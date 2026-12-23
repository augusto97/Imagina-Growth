/*
 * Ajustes → IA de un negocio (0.70.0, modulos.md M21): lo que incluye la plataforma, la clave propia por proveedor y
 * qué modelo usa cada cosa con esa clave. Las reglas viven en el hub (`AiAccess`, `AiRouter`, `AiRouting`,
 * `AiSettingsController`); aquí solo la lógica pura de la pantalla, con pruebas.
 */

export type AiProvider = 'anthropic' | 'openai' | 'gemini' | 'openrouter';

/** El orden en que se muestran (el mismo de `AiProviders::ALL`). */
export const AI_PROVIDERS: readonly AiProvider[] = ['anthropic', 'openai', 'gemini', 'openrouter'];

/** Lo que paga la plataforma: `mixed` (sus modelos y la clave del negocio), `platform` (solo ella) u `own` (nada). */
export type AiBilling = 'mixed' | 'platform' | 'own';

export type AiTier = 'main' | 'fast';

/** Los esfuerzos de un modelo que no es Claude (`AiProviders::CHAT_EFFORTS`). */
export const CHAT_EFFORTS = ['low', 'medium', 'high'] as const;

export interface AiChoice {
    /** `platform` = lo que incluye la plataforma. */
    provider: AiProvider | 'platform';
    model: string;
    effort: string | null;
}

export interface AiProviderState {
    key: AiProvider;
    label: string;
    connected: boolean;
    hint: string | null;
    status: 'active' | 'error' | null;
    error: { code: string; message: string; detail: string | null } | null;
    checked_at: string | null;
    models: string[];
    efforts: string[];
}

export interface AiFeatureState {
    key: string;
    tier: AiTier;
    platform: { model: string; effort: string | null };
    effective: { provider: AiProvider | 'platform'; model: string; effort: string | null; own: boolean } | null;
}

export interface AiSettingsData {
    access: { enabled: boolean; billing: AiBilling; platform_pays: boolean; own_keys: boolean };
    platform: { main: { model: string; effort: string | null }; fast: { model: string; effort: string | null }; budget_usd: number; spent_usd: number };
    own_spent_usd: number;
    /** El tope mensual de la clave propia (0.78.0); null = sin tope. */
    own_budget_usd: number | null;
    reason: string | null;
    providers: AiProviderState[];
    choices: { main: AiChoice | null; fast: AiChoice | null; features: Record<string, AiChoice> };
    features: AiFeatureState[];
    claude_models: { id: string; efforts: string[]; input_usd: number; output_usd: number }[];
    can_manage: boolean;
    mcp: { in_plan: boolean; url: string; can_connect: boolean };
}

/** Lo que se ve arriba: la IA apagada, solo la plataforma, las dos cosas o solo la clave del negocio. */
export type AccessState = 'off' | 'platform_only' | 'mixed' | 'own_only';

export function accessState(access: AiSettingsData['access']): AccessState {
    if (!access.enabled) return 'off';
    if (!access.own_keys) return 'platform_only';
    return access.platform_pays ? 'mixed' : 'own_only';
}

/** El aviso de arriba: por qué la IA no responde ahora y qué hacer. Null si responde. */
export function statusNotice(data: Pick<AiSettingsData, 'access' | 'reason' | 'providers'>): { key: string; tone: 'warning' | 'info' } | null {
    if (!data.access.enabled) return { key: 'off', tone: 'warning' };
    switch (data.reason) {
        case null:
            return null;
        case 'own_key':
            return { key: 'ownKey', tone: 'warning' };
        case 'own_models':
            return { key: 'ownModels', tone: 'warning' };
        case 'own_error':
            return { key: 'ownError', tone: 'warning' };
        case 'own_budget':
            return { key: 'ownBudget', tone: 'warning' };
        case 'plan':
            return { key: 'plan', tone: 'warning' };
        case 'budget':
            return { key: data.access.own_keys ? 'budgetOwn' : 'budget', tone: 'warning' };
        default:
            return { key: data.access.own_keys && !data.access.platform_pays ? 'ownKey' : 'off', tone: 'warning' };
    }
}

export function connectedProviders(providers: AiProviderState[]): AiProviderState[] {
    return providers.filter((p) => p.connected);
}

/* ------------------------------------------------------------------ elecciones ------------------------------------------------------------------ */

/** El valor de un desplegable: '' (lo de siempre: su grupo o la plataforma), `platform` o `proveedor::modelo`. */
export function choiceValue(choice: AiChoice | null | undefined): string {
    if (!choice) return '';
    return choice.provider === 'platform' ? 'platform' : `${choice.provider}::${choice.model}`;
}

export function parseChoiceValue(value: string): { provider: AiProvider | 'platform'; model: string } | null {
    if (value === '') return null;
    if (value === 'platform') return { provider: 'platform', model: '' };
    const at = value.indexOf('::');
    if (at <= 0) return null;
    const provider = value.slice(0, at) as AiProvider;
    const model = value.slice(at + 2);
    return AI_PROVIDERS.includes(provider) && model !== '' ? { provider, model } : null;
}

/** Los esfuerzos que admite un modelo: los de su ficha si es Claude; bajo, medio y alto en los demás. */
export function effortsOf(data: Pick<AiSettingsData, 'claude_models'>, provider: AiProvider | 'platform', model: string): string[] {
    if (provider === 'platform') return [];
    if (provider === 'anthropic') {
        return data.claude_models.find((m) => m.id === model)?.efforts ?? [];
    }
    return [...CHAT_EFFORTS];
}

/** Lo que se edita: por grupo y por función, el valor del desplegable y el esfuerzo ('' = el del modelo). */
export interface ChoiceDraft {
    value: string;
    effort: string;
}

export interface ModelsDraft {
    main: ChoiceDraft;
    fast: ChoiceDraft;
    features: Record<string, ChoiceDraft>;
}

function draftOf(choice: AiChoice | null | undefined): ChoiceDraft {
    return { value: choiceValue(choice), effort: choice && choice.provider !== 'platform' ? (choice.effort ?? '') : '' };
}

export function draftFrom(data: Pick<AiSettingsData, 'choices' | 'features'>): ModelsDraft {
    const features: Record<string, ChoiceDraft> = {};
    for (const f of data.features) {
        features[f.key] = draftOf(data.choices.features[f.key]);
    }
    return { main: draftOf(data.choices.main), fast: draftOf(data.choices.fast), features };
}

/** Cambia el modelo y deja el esfuerzo solo si el modelo nuevo lo admite. */
export function withValue(data: Pick<AiSettingsData, 'claude_models'>, draft: ChoiceDraft, value: string): ChoiceDraft {
    const parsed = parseChoiceValue(value);
    const allowed = parsed ? effortsOf(data, parsed.provider, parsed.model) : [];
    return { value, effort: allowed.includes(draft.effort) ? draft.effort : '' };
}

function bodyOf(draft: ChoiceDraft): { provider: string; model?: string; effort?: string | null } | null {
    const parsed = parseChoiceValue(draft.value);
    if (!parsed) return null;
    if (parsed.provider === 'platform') return { provider: 'platform' };
    return { provider: parsed.provider, model: parsed.model, effort: draft.effort === '' ? null : draft.effort };
}

/** Lo que va en `PUT ai/models`: null es «lo de siempre». */
export function modelsBody(draft: ModelsDraft): {
    main: ReturnType<typeof bodyOf>;
    fast: ReturnType<typeof bodyOf>;
    features: Record<string, NonNullable<ReturnType<typeof bodyOf>>>;
} {
    const features: Record<string, NonNullable<ReturnType<typeof bodyOf>>> = {};
    for (const [key, value] of Object.entries(draft.features)) {
        const body = bodyOf(value);
        if (body) features[key] = body;
    }
    return { main: bodyOf(draft.main), fast: bodyOf(draft.fast), features };
}

export function sameDraft(a: ModelsDraft, b: ModelsDraft): boolean {
    return JSON.stringify(modelsBody(a)) === JSON.stringify(modelsBody(b));
}

/** Cuántas funciones tienen su propio modelo (para «Avanzado»). */
export function featureOverrides(draft: ModelsDraft): number {
    return Object.values(draft.features).filter((d) => d.value !== '').length;
}

/** Un grupo sin elección y sin lo de la plataforma: la IA de ese grupo no responde. */
export function tierMissing(draft: ModelsDraft, tier: AiTier, platformPays: boolean): boolean {
    return !platformPays && draft[tier].value === '';
}

export function featuresOf(features: AiFeatureState[], tier: AiTier): AiFeatureState[] {
    return features.filter((f) => f.tier === tier);
}

/* ------------------------------------------------------------------ la clave ------------------------------------------------------------------ */

/** Cómo empieza la clave de cada proveedor: solo para avisar, el proveedor es quien decide. */
const PREFIXES: Record<AiProvider, readonly string[]> = {
    anthropic: ['sk-ant-'],
    openai: ['sk-'],
    gemini: ['AIza'],
    openrouter: ['sk-or-'],
};

export const KEY_MIN = 8;
export const KEY_MAX = 300;

/** Lo que impide enviar la clave (vacía, con espacios, muy corta o muy larga). */
export function keyProblem(key: string): 'empty' | 'spaces' | 'short' | 'long' | null {
    const value = key.trim();
    if (value === '') return 'empty';
    if (/\s/.test(value)) return 'spaces';
    if (value.length < KEY_MIN) return 'short';
    if (value.length > KEY_MAX) return 'long';
    return null;
}

/** La clave no empieza como las de ese proveedor (aviso, no bloquea: la revisa el proveedor al conectarla). */
export function keyLooksWrong(provider: AiProvider, key: string): boolean {
    const value = key.trim();
    if (value === '') return false;
    return !PREFIXES[provider].some((p) => value.startsWith(p));
}

/** De lo que suele fallar, lo que aplica a ese proveedor (`only` en la guía `aiKey`; sin él, a todos). */
export function providerProblems<P extends { only?: string[] }>(problems: P[], provider: AiProvider): P[] {
    return problems.filter((p) => p.only === undefined || p.only.includes(provider));
}

/** El porcentaje del tope del plan que va gastado (null sin tope). */
export function budgetPct(spent: number, budget: number): number | null {
    if (budget <= 0) return null;
    return Math.min(100, Math.round((spent * 100) / budget));
}
