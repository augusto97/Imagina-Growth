/*
 * Por qué el agente prendido no puede responder (0.26.1, AiAvailability en el hub) y qué hacer, en palabras: el
 * administrador de la plataforma va a Plataforma → Ajustes → IA; los demás le piden que la active; sin IA en el plan o
 * sin cupo, al plan. Nunca «falta la clave de Anthropic» a un cliente. Desde la 0.70.0, si la plataforma no incluye IA
 * (`own_key`), falta elegir el modelo de la clave del negocio (`own_models`) o esa clave dejó de servir (`own_error`,
 * 0.77.0: sin saldo, revocada o sin permiso), a Ajustes → IA; ahí la clave la pone quien administra el negocio y a los
 * demás se les dice a quién pedírselo (0.81.0). Lógica pura con pruebas.
 */

export type AiUnavailable = 'disabled' | 'plan' | 'budget' | 'own_key' | 'own_models' | 'own_error' | 'own_budget';

export const AI_UNAVAILABLE: readonly AiUnavailable[] = ['disabled', 'plan', 'budget', 'own_key', 'own_models', 'own_error', 'own_budget'];

/** Adónde se arregla lo de la clave propia del negocio (relativo a /w/:ws). */
export const AI_SETTINGS_PATH = 'ia';

export interface AiUnavailableNotice {
    /** Clave del texto en `agent.aiUnavailable.*`. */
    body: string;
    /** Adónde lleva el botón (relativo a /w/:ws) y la clave de su texto; null si quien lo ve no lo puede resolver. */
    action: { to: string; label: string } | null;
    /** Clave del texto que dice a quién pedírselo, cuando lo arregla otra persona del negocio (0.81.0). */
    ask?: string;
}

/** Lo de la clave propia del negocio: se arregla en Ajustes → IA, y solo quien administra el negocio. */
export function isOwnKeyReason(reason: unknown): boolean {
    return typeof reason === 'string' && reason.startsWith('own_');
}

/** El motivo que llegó del hub; cualquier otra cosa (o nada, con la IA caída) cuenta como `disabled`. */
export function aiUnavailableReason(raw: unknown): AiUnavailable {
    return AI_UNAVAILABLE.includes(raw as AiUnavailable) ? (raw as AiUnavailable) : 'disabled';
}

export function aiUnavailableNotice(raw: unknown, platformAdmin: boolean, canManage = true): AiUnavailableNotice {
    const reason = aiUnavailableReason(raw);
    if (reason === 'disabled') {
        return platformAdmin
            ? { body: 'agent.aiUnavailable.disabledAdmin', action: { to: 'plataforma?pestana=ajustes&seccion=ai', label: 'agent.aiUnavailable.goSettings' } }
            : { body: 'agent.aiUnavailable.disabled', action: null };
    }
    if (isOwnKeyReason(reason)) {
        const body = `agent.aiUnavailable.${reason}`;
        if (!canManage) return { body, action: null, ask: 'agent.aiUnavailable.askOwner' };
        return { body, action: { to: AI_SETTINGS_PATH, label: reason === 'own_key' ? 'agent.aiUnavailable.connectKey' : 'agent.aiUnavailable.goAiSettings' } };
    }
    return { body: `agent.aiUnavailable.${reason}`, action: { to: 'facturacion', label: 'agent.aiUnavailable.goPlan' } };
}

/**
 * El estado corto del agente (la ficha de la bandeja): apagado, prendido pero sin IA (no responde) o su modo. Null
 * mientras no hay ajustes.
 */
export function agentChipState(settings: { enabled: boolean; default_mode: string } | null | undefined, aiAvailable: boolean | undefined): string | null {
    if (!settings) return null;
    if (!settings.enabled || settings.default_mode === 'off') return 'off';
    return aiAvailable === false ? 'noAi' : settings.default_mode;
}
