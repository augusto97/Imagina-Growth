import { isApiError } from './api';

export function newClientId(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (Math.random() * 16) | 0;
        return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
    });
}

/*
 * Envíos sin respuesta (0.78.0): con mala señal el servidor puede haber recibido el mensaje aunque aquí diga que falló. Al
 * mandar otra vez lo mismo se usa el mismo identificador y el hub no lo repite. Si el servidor lo rechazó, sí es uno nuevo.
 * `subject` es de quién es el envío: la conversación o la cita (los pagos en el negocio, 0.82.0).
 */
const ATTEMPT_MS = 15 * 60_000;
const attempts = new Map<string, { id: string; at: number }>();

/** El identificador para enviar esto: el del intento que quedó sin respuesta, si es lo mismo; si no, uno nuevo. */
export function clientIdFor(subject: string, body: unknown, now = Date.now()): string {
    const last = attempts.get(`${subject}:${JSON.stringify(body)}`);
    return last && now - last.at < ATTEMPT_MS ? last.id : newClientId();
}

/** Anota cómo terminó el envío: solo se recuerda el que quedó sin saberse (sin red o una falla del servidor). */
export function settleAttempt(subject: string, body: unknown, id: string, error: unknown, now = Date.now()): void {
    const key = `${subject}:${JSON.stringify(body)}`;
    const unknown = error !== null && !(isApiError(error) && error.status >= 400 && error.status < 500);
    if (unknown) attempts.set(key, { id, at: attempts.get(key)?.at ?? now });
    else attempts.delete(key);
}
