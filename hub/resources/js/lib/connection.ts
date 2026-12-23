import { isApiError } from '@/lib/api';
import { useStatus } from '@/stores/status';

/*
 * ¿Hay conexión con la plataforma? (0.84.0). Cuando algo no llega se pregunta por `/up`: si el servidor responde, era otra cosa
 * (un bloqueador, una sola dirección) y no se dice nada; si no, el aviso «Sin conexión» y se sigue intentando solo.
 */
const FIRST_WAIT_MS = 3_000;
const LONGEST_WAIT_MS = 15_000;
const ANSWER_MS = 6_000;

let wait = FIRST_WAIT_MS;
let timer: ReturnType<typeof setTimeout> | undefined;
let asking: Promise<boolean> | null = null;

async function ask(): Promise<boolean> {
    if (!navigator.onLine) return false;
    const stop = new AbortController();
    const late = setTimeout(() => stop.abort(), ANSWER_MS);
    try {
        return (await fetch('/up', { method: 'HEAD', cache: 'no-store', signal: stop.signal })).status < 500;
    } catch {
        return false;
    } finally {
        clearTimeout(late);
    }
}

/** Pregunta si el servidor responde y lo anota. Mientras no responda, vuelve a preguntar cada vez más espaciado. */
export function checkConnection(): Promise<boolean> {
    asking ??= ask().then((ok) => {
        asking = null;
        clearTimeout(timer);
        if (ok) {
            wait = FIRST_WAIT_MS;
        } else {
            timer = setTimeout(() => void checkConnection(), wait);
            wait = Math.min(wait * 1.5, LONGEST_WAIT_MS);
        }
        if (useStatus.getState().offline === ok) useStatus.setState({ offline: !ok });
        return ok;
    });
    return asking;
}

/** Se resuelve cuando vuelve la conexión (enseguida, si no se había perdido). */
export function whenConnected(): Promise<void> {
    return new Promise((resolve) => {
        if (!useStatus.getState().offline) return resolve();
        const off = useStatus.subscribe((s) => {
            if (s.offline) return;
            off();
            resolve();
        });
    });
}

/** ¿El pedido no llegó a la app? Sin red, o el borde respondió por ella mientras reinicia (sin el JSON de la app). */
export function isUnreachable(error: unknown): boolean {
    if (!isApiError(error)) return false;
    return error.code === 'network' || error.status === 502 || error.status === 504 || (error.status === 503 && typeof error.body !== 'object');
}

/** El navegador avisa cuando se va y cuando vuelve la red. */
export function watchNetwork(target: Pick<Window, 'addEventListener'> = window): void {
    target.addEventListener('offline', () => void checkConnection());
    target.addEventListener('online', () => void checkConnection());
}
