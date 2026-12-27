import type { RatingStats, ServiceLevelData, ServiceSettings } from './types';

/*
 * Atención medible (0.47.0, `Inbox\Support\ServiceLevel` en el hub). Lógica pura del recuadro «Tiempo de respuesta,
 * encuesta y cierre» de Ajustes de la bandeja y de las cifras nuevas de Métricas.
 */

/** Los tiempos máximos que se ofrecen (minutos); el hub acepta de 1 a 1.440. */
export const RESPONSE_MINUTES = [5, 10, 15, 30, 60, 120, 240, 480] as const;

/** Los de un correo (0.96.0): nadie espera que se conteste en cinco minutos. */
export const MAIL_MINUTES = [60, 120, 240, 480, 1440] as const;

/** A cuántas horas de nuestro último mensaje sale «¿Sigues ahí?» (antes de 24 h: dentro de la ventana de WhatsApp). */
export const REMIND_HOURS = [1, 2, 4, 6, 12, 20, 23] as const;

/** A cuántas horas del recordatorio (o de nuestro último mensaje) se cierra el chat. */
export const CLOSE_HOURS = [1, 2, 4, 12, 24, 48, 72, 168] as const;

/** El borrador del formulario: lo guardado, con el recordatorio de fábrica a la vista si no hay uno propio. */
export function serviceDraft(saved: ServiceLevelData): ServiceSettings {
    return {
        response: { ...saved.response },
        rating: { ...saved.rating },
        idle: { ...saved.idle, text: saved.idle.text ?? saved.default_idle_text },
    };
}

/** Lo que se manda: el texto sin espacios de más, o null si quedó vacío o es el de fábrica (así sigue al idioma). */
export function serviceBody(draft: ServiceSettings, defaultText: string): ServiceSettings {
    const text = (draft.idle.text ?? '').trim();
    return {
        response: { ...draft.response },
        rating: { ...draft.rating },
        idle: { ...draft.idle, text: text === '' || text === defaultText.trim() ? null : text },
    };
}

/** ¿Cambió algo frente a lo guardado? */
export function serviceChanged(draft: ServiceSettings, saved: ServiceLevelData): boolean {
    return JSON.stringify(serviceBody(draft, saved.default_idle_text)) !== JSON.stringify(serviceBody(serviceDraft(saved), saved.default_idle_text));
}

/** Las opciones de un desplegable con el valor guardado aunque no esté en la lista (otro valor puesto por la API). */
export function withValue(options: readonly number[], value: number): number[] {
    return options.includes(value) ? [...options] : [...options, value].sort((a, b) => a - b);
}

/** «3 h 20 min», «45 min» o «—» (sin tiempo conectado en el periodo). */
export function connectedWords(seconds: number | null | undefined): string {
    if (!seconds || seconds < 60) return '—';
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `${minutes} min`;
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return m === 0 ? `${h} h` : `${h} h ${m} min`;
}

/** «4,6» con el separador del idioma, o «—» sin calificaciones. */
export function ratingAverage(r: RatingStats | null | undefined, locale: string): string {
    if (!r || r.count === 0 || r.avg === null) return '—';
    return new Intl.NumberFormat(locale, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(r.avg);
}
