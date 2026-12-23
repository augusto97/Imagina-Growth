import type { FieldValues, Path, UseFormSetError } from 'react-hook-form';
import { isApiError } from './api';

/**
 * Lleva los errores 422 de Laravel a los campos del formulario. Devuelve el
 * mensaje general si el error no corresponde a ningún campo conocido.
 */
export function applyServerErrors<T extends FieldValues>(error: unknown, setError: UseFormSetError<T>, fields: readonly Path<T>[], fallback: string): string | null {
    if (isApiError(error, 'validation') || (isApiError(error) && Object.keys(error.fieldErrors).length > 0)) {
        let matched = false;
        for (const [field, message] of Object.entries(error.fieldErrors)) {
            if ((fields as readonly string[]).includes(field)) {
                setError(field as Path<T>, { type: 'server', message });
                matched = true;
            }
        }
        if (matched) {
            return null;
        }
        return Object.values(error.fieldErrors)[0] ?? (error.message !== '' ? error.message : fallback);
    }
    if (isApiError(error) && error.message !== '') {
        return error.message;
    }
    return fallback;
}

/**
 * Los errores 422 de un formulario sin react-hook-form (0.84.0): lo de cada campo, para su `FieldError`, y el general si el error no es
 * de ninguno. Un aviso que se va a los segundos no sirve para corregir algo.
 */
export function serverProblems<K extends string>(error: unknown, fields: readonly K[], fallback: string): { field: Partial<Record<K, string>>; general: string | undefined } {
    if (error === null || error === undefined) return { field: {}, general: undefined };
    if (!isApiError(error)) return { field: {}, general: fallback };
    const field: Partial<Record<K, string>> = {};
    for (const name of fields) {
        if (error.fieldErrors[name] !== undefined) field[name] = error.fieldErrors[name];
    }
    if (Object.keys(field).length > 0) return { field, general: undefined };
    return { field, general: Object.values(error.fieldErrors)[0] ?? (error.message !== '' ? error.message : fallback) };
}

/** Una base inventada para leer `next` como lo leería el navegador (cualquier otro origen es una redirección abierta). */
const NEXT_BASE = 'https://igr.invalid';

/**
 * Solo rutas internas como destino de ?next= (evita redirecciones abiertas). El navegador lee `/\\evil.com` (y con
 * tabulaciones o saltos de línea en medio) como `//evil.com`, otro sitio: se rechazan las barras invertidas, los
 * caracteres de control y una ruta que, decodificada, empiece por dos barras (0.67.0, seguridad E8).
 */
export function safeNext(next: string | null | undefined, fallback = '/'): string {
    if (!next || !next.startsWith('/') || next.startsWith('//')) {
        return fallback;
    }
    // eslint-disable-next-line no-control-regex
    if (/[\\\u0000-\u001f\u007f]/.test(next)) {
        return fallback;
    }
    const path = next.split(/[?#]/, 1)[0] ?? '';
    let decoded: string;
    try {
        decoded = decodeURIComponent(path);
    } catch {
        return fallback;
    }
    if (decoded.startsWith('//') || decoded.includes('\\')) {
        return fallback;
    }
    try {
        if (new URL(next, NEXT_BASE).origin !== NEXT_BASE) {
            return fallback;
        }
    } catch {
        return fallback;
    }
    return next;
}
