import type { ChannelAccount } from './api';

/**
 * El aviso de mensajes entrantes de Imagina Whats (0.43.1): si no quedó registrado, el número envía pero no recibe.
 * La tarjeta ofrece «Volver a intentar» (el mismo «Revisar», que ahora lo registra otra vez).
 *
 * - `missing`: el hub no tiene el webhook ni su secreto.
 * - `error`: está guardado, pero la última revisión dejó un problema (p. ej. el secreto ya no sirve).
 */
export function webhookRetry(account: Pick<ChannelAccount, 'provider' | 'status' | 'webhook_ready' | 'last_error'>): 'missing' | 'error' | null {
    if (account.provider !== 'imagina_whats' || account.status === 'disconnected') return null;
    if (account.webhook_ready === false) return 'missing';
    return account.last_error ? 'error' : null;
}
