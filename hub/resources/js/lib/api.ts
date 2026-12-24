import i18n from 'i18next';

/**
 * Cliente HTTP de la SPA. Sesión de Sanctum (cookies), CSRF con XSRF-TOKEN y
 * errores normalizados para la interfaz (ver hub/routes/api.php y Fortify).
 */

export type ApiErrorCode =
    | 'unauthenticated'
    | 'forbidden'
    | 'not_found'
    | 'validation'
    | 'two_factor_required'
    | 'password_confirmation_required'
    | 'csrf'
    | 'rate_limited'
    | 'server'
    | 'network'
    | (string & {});

export class ApiError extends Error {
    readonly status: number;
    readonly code: ApiErrorCode;
    readonly fieldErrors: Record<string, string>;
    readonly body: unknown;

    constructor(status: number, code: ApiErrorCode, message: string, fieldErrors: Record<string, string> = {}, body: unknown = null) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.code = code;
        this.fieldErrors = fieldErrors;
        this.body = body;
    }
}

export function isApiError(error: unknown, code?: ApiErrorCode): error is ApiError {
    return error instanceof ApiError && (code === undefined || error.code === code);
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export interface RequestOptions {
    method?: Method;
    body?: unknown;
    signal?: AbortSignal;
    /** La petición sigue aunque la página se cierre (0.81.0: el borrador que se guarda al salir). Hasta 64 KB. */
    keepalive?: boolean;
}

function readCookie(name: string): string | null {
    const match = document.cookie.split('; ').find((row) => row.startsWith(`${name}=`));
    return match ? decodeURIComponent(match.slice(name.length + 1)) : null;
}

let csrfPromise: Promise<void> | null = null;

export async function ensureCsrf(force = false): Promise<void> {
    if (!force && readCookie('XSRF-TOKEN')) {
        return;
    }
    csrfPromise ??= fetch('/sanctum/csrf-cookie', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(() => undefined)
        .finally(() => {
            csrfPromise = null;
        });
    await csrfPromise;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Lo que responde el servidor (o el que está delante) cuando nadie escribió un mensaje: en inglés, con nombres de clases o de
 * rutas. El hub ya los traduce (`App\\Support\\Http\\ErrorTexts`, 0.84.0); esto cubre lo que no pasa por él.
 */
const TECHNICAL =
    /^(?:Server Error|Internal Server Error|Unauthenticated\.|CSRF token mismatch\.|Not Found|Forbidden|Unauthorized|This action is unauthorized\.|Too Many Attempts\.|Too Many Requests|Service Unavailable|Bad Gateway|Gateway Timeout|The POST data is too large\.|The given data was invalid\.)$|^No query results for model|^The route .+ could not be found|^The \w+ method is not supported/;

/** Qué pasó y qué hacer, según el código, cuando la respuesta no trae un mensaje para la persona (0.84.0). */
function textFor(status: number, code: string): string {
    const key =
        status === 0
            ? navigator.onLine
                ? 'network'
                : 'offline'
            : status === 405
              ? 'not_allowed'
              : status === 413
                ? 'too_large'
                : status === 502 || status === 503 || status === 504
                  ? 'unavailable'
                  : status >= 500
                    ? 'server'
                    : code;
    return i18n.exists(`errors.byCode.${key}`) ? i18n.t(`errors.byCode.${key}`) : '';
}

/** Convierte una respuesta de error de Laravel en ApiError. */
export function toApiError(status: number, body: unknown): ApiError {
    const data = isRecord(body) ? body : {};
    const own = typeof data.message === 'string' && !TECHNICAL.test(data.message) ? data.message : '';
    const explicit = typeof data.error === 'string' ? data.error : null;

    if (status === 422) {
        const fieldErrors: Record<string, string> = {};
        if (isRecord(data.errors)) {
            for (const [field, messages] of Object.entries(data.errors)) {
                if (Array.isArray(messages) && typeof messages[0] === 'string') {
                    fieldErrors[field] = messages[0];
                } else if (typeof messages === 'string') {
                    fieldErrors[field] = messages;
                }
            }
        }
        return new ApiError(status, explicit ?? 'validation', own !== '' ? own : textFor(status, 'validation'), fieldErrors, body);
    }

    const code: ApiErrorCode =
        explicit ??
        (status === 401
            ? 'unauthenticated'
            : status === 403
              ? 'forbidden'
              : status === 404
                ? 'not_found'
                : status === 419
                  ? 'csrf'
                  : status === 423
                    ? 'password_confirmation_required'
                    : status === 429
                      ? 'rate_limited'
                      : 'server');

    return new ApiError(status, code, own !== '' ? own : textFor(status, code), {}, body);
}

async function send(path: string, options: RequestOptions): Promise<Response> {
    const method = options.method ?? 'GET';
    if (method !== 'GET') {
        await ensureCsrf();
    }
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const xsrf = readCookie('XSRF-TOKEN');
    if (xsrf) {
        headers['X-XSRF-TOKEN'] = xsrf;
    }
    let body: string | FormData | undefined;
    if (options.body instanceof FormData) {
        // Archivos (p. ej. los adjuntos de la bandeja): el navegador pone el Content-Type con su separador.
        body = options.body;
    } else if (options.body !== undefined) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(options.body);
    }

    return fetch(path, { method, headers, body, credentials: 'same-origin', signal: options.signal, ...(options.keepalive ? { keepalive: true } : {}) });
}

export async function apiRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
    let response: Response;
    try {
        response = await send(path, options);
        if (response.status === 419) {
            // El token CSRF venció (sesión nueva): se pide otro y se reintenta una vez.
            await ensureCsrf(true);
            response = await send(path, options);
        }
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            throw error;
        }
        throw new ApiError(0, 'network', textFor(0, 'network'), {}, null);
    }

    const text = response.status === 204 ? '' : await response.text();
    let parsed: unknown = null;
    if (text !== '') {
        try {
            parsed = JSON.parse(text);
        } catch {
            parsed = text;
        }
    }

    if (!response.ok) {
        // 0.68.0: la entrada como otra persona terminó (por tiempo): el hub ya devolvió la sesión a quien entró. Se
        // recarga la página completa para no dejar nada de la otra cuenta en pantalla.
        if (response.status === 401 && isRecord(parsed) && parsed.reason === 'impersonation_ended' && typeof window !== 'undefined') {
            try {
                window.sessionStorage.setItem('igr:impersonation-ended', '1');
            } catch {
                // Sin almacenamiento solo falta el aviso.
            }
            window.location.assign('/');
        }
        throw toApiError(response.status, parsed);
    }

    return parsed as T;
}

export const api = {
    get: <T>(path: string, signal?: AbortSignal) => apiRequest<T>(path, { signal }),
    post: <T>(path: string, body?: unknown, options?: Pick<RequestOptions, 'signal' | 'keepalive'>) => apiRequest<T>(path, { ...options, method: 'POST', body }),
    put: <T>(path: string, body?: unknown) => apiRequest<T>(path, { method: 'PUT', body }),
    patch: <T>(path: string, body?: unknown) => apiRequest<T>(path, { method: 'PATCH', body }),
    delete: <T>(path: string, body?: unknown) => apiRequest<T>(path, { method: 'DELETE', body }),
};
