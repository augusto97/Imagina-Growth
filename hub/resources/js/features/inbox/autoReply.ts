import type { TFunction } from 'i18next';
import type { AutoReplyKind, AutoReplyPart, AutoReplySettings } from './types';

/*
 * Bienvenida y ausencia sin IA (0.32.0, revisión de módulos C10; `Inbox\Support\AutoReply` en el hub). Lógica pura del
 * recuadro de Ajustes de la bandeja: el borrador, lo que se guarda y la vista previa con `{{tiempo}}` y `{{regreso}}`.
 */

export const AUTO_REPLY_KINDS: AutoReplyKind[] = ['welcome', 'away'];

/** Los tiempos de respuesta que se ofrecen (minutos); el hub acepta de 5 a 1.440. */
export const REPLY_MINUTES = [5, 15, 30, 60, 120, 240, 480, 1440] as const;

export interface AutoReplyDraft {
    welcome: AutoReplyPart;
    away: AutoReplyPart;
    reply_minutes: number;
}

export interface AutoReplyBody {
    welcome: { enabled: boolean; text: string | null };
    away: { enabled: boolean; text: string | null };
    reply_minutes: number;
}

/** El borrador del formulario: lo guardado, con el texto de fábrica a la vista si no hay uno propio. */
export function autoReplyDraft(saved: AutoReplySettings): AutoReplyDraft {
    const part = (kind: AutoReplyKind): AutoReplyPart => ({ enabled: saved[kind].enabled, text: saved[kind].text ?? saved.defaults[kind] });
    return { welcome: part('welcome'), away: part('away'), reply_minutes: saved.reply_minutes };
}

/** Lo que se manda: el texto sin espacios de más, o null si quedó vacío o es el de fábrica (así sigue al idioma). */
export function autoReplyBody(draft: AutoReplyDraft, defaults: Record<AutoReplyKind, string>): AutoReplyBody {
    const part = (kind: AutoReplyKind) => {
        const text = (draft[kind].text ?? '').trim();
        return { enabled: draft[kind].enabled, text: text === '' || text === defaults[kind].trim() ? null : text };
    };
    return { welcome: part('welcome'), away: part('away'), reply_minutes: draft.reply_minutes };
}

/** ¿Cambió algo frente a lo guardado? */
export function autoReplyChanged(draft: AutoReplyDraft, saved: AutoReplySettings): boolean {
    return JSON.stringify(autoReplyBody(draft, saved.defaults)) !== JSON.stringify(autoReplyBody(autoReplyDraft(saved), saved.defaults));
}

/** «unos 30 minutos», «una hora», «unas 3 horas», «un día» (como `AutoReply::waitWords`). */
export function waitWords(minutes: number, t: TFunction): string {
    if (minutes < 60) return t('inbox.autoReply.wait.minutes', { count: minutes });
    if (minutes >= 1440) return t('inbox.autoReply.wait.day');
    const hours = Math.round(minutes / 60);
    return hours <= 1 ? t('inbox.autoReply.wait.hour') : t('inbox.autoReply.wait.hours', { count: hours });
}

/** El texto como lo recibe el cliente: `{{tiempo}}` y `{{regreso}}` en palabras (como `AutoReply::text`). */
export function fillAutoReply(template: string, words: { tiempo: string; regreso: string }): string {
    return template
        .split('{{tiempo}}')
        .join(words.tiempo)
        .split('{{regreso}}')
        .join(words.regreso)
        .replace(/\b([ap])\. m\.\./gu, '$1. m.');
}

/** La vista previa de una parte del borrador. */
export function autoReplyPreview(kind: AutoReplyKind, draft: AutoReplyDraft, saved: AutoReplySettings, t: TFunction): string {
    const text = (draft[kind].text ?? '').trim();
    return fillAutoReply(text === '' ? saved.defaults[kind] : text, { tiempo: waitWords(draft.reply_minutes, t), regreso: saved.back_words });
}

/** Un aviso si el texto de la ausencia no dice cuándo vuelve el equipo (o la bienvenida, cuánto tarda). */
export function missingWord(kind: AutoReplyKind, text: string | null): '{{regreso}}' | '{{tiempo}}' | null {
    const value = (text ?? '').trim();
    if (value === '') return null;
    if (kind === 'away') return value.includes('{{regreso}}') ? null : '{{regreso}}';
    return value.includes('{{tiempo}}') ? null : '{{tiempo}}';
}
