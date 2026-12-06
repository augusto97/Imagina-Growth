import type { SettingField } from './settings-api';
import type { Draft } from './settings-model';

/*
 * Lógica de Plataforma → Ajustes → IA, sin React: qué campos son del modelo y el esfuerzo (los pinta su propio bloque,
 * no la lista genérica), qué elige cada grupo y cada función con lo que la persona todavía no guardó, y qué esfuerzos
 * admite el modelo elegido (lo mismo que valida el hub, `AiModels::supportsEffort`).
 */

export type AiTier = 'main' | 'fast';

export interface AiModelInfo {
    id: string;
    efforts: string[];
    default_effort: string | null;
    input_usd: number;
    output_usd: number;
}

export interface AiFeatureInfo {
    key: string;
    tier: AiTier;
    default_model: string;
    default_effort: string | null;
    effective: { model: string; effort: string | null; tier: AiTier; source: 'override' | 'tier' | 'default' };
}

export const AI_EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'] as const;

/** Los campos de modelo y esfuerzo (de los grupos y de cada función): van en su bloque, no en la lista de campos. */
export function isAiModelField(key: string): boolean {
    return /^(main|fast)_(model|effort)$/.test(key) || /^feature_[a-z_]+_(model|effort)$/.test(key);
}

/**
 * Notas de voz (0.16.0): los campos de un proveedor de transcripción que no es el elegido (también sin guardar) no se
 * muestran: el modelo de voz solo con «En este servidor» y la URL, la clave y el modelo solo con «Servicio externo».
 */
export function hiddenMediaField(key: string, fields: SettingField[], draft: Draft): boolean {
    if (key.startsWith('voice_') && key !== 'voice_max_seconds') return hiddenVoiceField(key, fields, draft);
    if (!key.startsWith('transcription_') || key === 'transcription_provider') return false;
    const provider = picked('transcription_provider', fields, draft, 'off');
    return key === 'transcription_local_model' ? provider !== 'local' : provider !== 'api';
}

/**
 * Voz del agente (0.24.0): con la voz apagada solo se ve el motor; los datos del servicio externo, solo con «Servicio
 * externo». La duración máxima de una nota (`voice_max_seconds`) es de la transcripción, no de la voz.
 */
export function hiddenVoiceField(key: string, fields: SettingField[], draft: Draft): boolean {
    if (key === 'voice_engine') return false;
    const engine = voiceEngine(fields, draft);
    if (engine === 'off') return true;
    return key.startsWith('voice_api_') ? engine !== 'api' : false;
}

/** El motor de la voz con lo elegido sin guardar (si no, lo guardado o lo del servidor; de fábrica, «En este servidor»). */
export function voiceEngine(fields: SettingField[], draft: Draft): string {
    return picked('voice_engine', fields, draft, 'local');
}

function picked(key: string, fields: SettingField[], draft: Draft, fallback: string): string {
    const field = fields.find((f) => f.key === key);
    const value = choice(field, draft);
    if (value !== '') return value;
    return typeof field?.fallback === 'string' && field.fallback !== '' ? field.fallback : fallback;
}

/** Lo que muestra un selector: lo que la persona eligió sin guardar, si no lo guardado; '' = vacío (de fábrica o del grupo). */
export function choice(field: SettingField | undefined, draft: Draft): string {
    if (!field) return '';
    if (field.key in draft) {
        const pending = draft[field.key];
        return typeof pending === 'string' ? pending : '';
    }
    return typeof field.value === 'string' ? field.value : '';
}

/** Los esfuerzos que admite un modelo; sin modelo (o uno que no está en la lista), todos. */
export function effortsFor(models: AiModelInfo[], modelId: string): string[] {
    const model = models.find((m) => m.id === modelId);
    return model ? model.efforts : [...AI_EFFORTS];
}

/**
 * El modelo que usaría un grupo con lo elegido ahora: el del panel (o el borrador), si no el del servidor, si no el de
 * fábrica cuando todas sus funciones usan el mismo (null si cada una usa el suyo).
 */
export function tierModel(tier: AiTier, fields: SettingField[], draft: Draft, features: AiFeatureInfo[]): string | null {
    const field = fields.find((f) => f.key === `${tier}_model`);
    const picked = choice(field, draft);
    if (picked !== '') return picked;
    if (field && typeof field.fallback === 'string' && field.fallback !== '') return field.fallback;
    return factoryModel(tier, features);
}

/** El modelo de fábrica de un grupo si todas sus funciones usan el mismo. */
export function factoryModel(tier: AiTier, features: AiFeatureInfo[]): string | null {
    const models = [...new Set(features.filter((f) => f.tier === tier).map((f) => f.default_model))];
    return models.length === 1 ? (models[0] ?? null) : null;
}

/** Cuántas funciones tienen su propio modelo o esfuerzo (guardado o por guardar). */
export function overridesCount(fields: SettingField[], draft: Draft, features: AiFeatureInfo[]): number {
    return features.filter((f) => {
        const model = fields.find((x) => x.key === `feature_${f.key}_model`);
        const effort = fields.find((x) => x.key === `feature_${f.key}_effort`);
        return choice(model, draft) !== '' || choice(effort, draft) !== '';
    }).length;
}

/** Precio por millón de tokens en dólares, corto: «US$0,1», «US$10». */
export function usd(value: number, locale = 'es-CO'): string {
    const digits: Intl.NumberFormatOptions = value > 0 && value < 1 ? { maximumSignificantDigits: 2 } : { maximumFractionDigits: 2, minimumFractionDigits: 0 };
    return new Intl.NumberFormat(locale, { style: 'currency', currency: 'USD', ...digits }).format(value);
}
