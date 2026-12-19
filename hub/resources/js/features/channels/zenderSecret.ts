import type { ChannelAccount } from './api';

/** Lo mínimo que el hub acepta como secreto del webhook de Zender (igual que `ChannelController::zenderWebhook`). */
export const ZENDER_SECRET_MIN = 8;

/** ¿Se puede guardar? Sin espacios y con el largo que acepta el hub (el hub lo vuelve a revisar). */
export function zenderSecretOk(secret: string): boolean {
    const value = secret.trim();
    return value.length >= ZENDER_SECRET_MIN && value.length <= 255 && !/\s/.test(value);
}

/**
 * ¿Falta el aviso de mensajes entrantes de Zender? (revisión 2026-12). Zender genera el secreto de cada webhook y no
 * deja escribir uno propio: hasta que el dueño lo pega, el hub rechaza los avisos y el número envía pero no recibe.
 */
export function zenderWebhookMissing(account: Pick<ChannelAccount, 'provider' | 'status' | 'webhook_ready'>): boolean {
    return account.provider === 'zender' && account.status !== 'disconnected' && account.webhook_ready === false;
}
