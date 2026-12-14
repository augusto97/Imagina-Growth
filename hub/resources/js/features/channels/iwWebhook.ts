import type { ChannelAccount } from './api';

/**
 * El aviso de mensajes entrantes de Imagina Whats (0.43.1): si no quedó registrado, el número envía pero no recibe.
 * La tarjeta ofrece «Volver a intentar» (el mismo «Revisar», que ahora lo registra otra vez) y «Conectarlo a mano»
 * (`IwManualWebhook`): crearlo en Imagina Whats con la URL y los eventos y pegar aquí el secreto.
 *
 * - `missing`: el hub no tiene el webhook ni su secreto.
 * - `error`: está guardado, pero la última revisión dejó un problema (p. ej. el secreto ya no sirve).
 */
export function webhookRetry(account: Pick<ChannelAccount, 'provider' | 'status' | 'webhook_ready' | 'last_error'>): 'missing' | 'error' | null {
    if (account.provider !== 'imagina_whats' || account.status === 'disconnected') return null;
    if (account.webhook_ready === false) return 'missing';
    return account.last_error ? 'error' : null;
}

/**
 * Si llegan los avisos (0.43.1): `seen` con la hora del último aviso firmado; `waiting` si se conectó a mano y todavía
 * no llega ninguno (falta la prueba en Imagina Whats o el secreto no coincide); null si no hay nada que decir.
 */
export function webhookSeen(account: Pick<ChannelAccount, 'provider' | 'status' | 'webhook_ready' | 'webhook_manual' | 'webhook_seen_at'>): 'seen' | 'waiting' | null {
    if (account.provider !== 'imagina_whats' || account.status === 'disconnected' || account.webhook_ready !== true) return null;
    if (account.webhook_seen_at) return 'seen';
    return account.webhook_manual ? 'waiting' : null;
}

/**
 * Los permisos de la clave en dos grupos (0.44.1), para decir para qué sirve cada uno: `send` (enviar y ver los números)
 * y `receive` (los de webhooks, con los que el hub crea el aviso de mensajes entrantes).
 */
export function abilityGroups(abilities: readonly string[]): { send: string[]; receive: string[] } {
    return {
        send: abilities.filter((a) => !a.startsWith('webhooks.')),
        receive: abilities.filter((a) => a.startsWith('webhooks.')),
    };
}
