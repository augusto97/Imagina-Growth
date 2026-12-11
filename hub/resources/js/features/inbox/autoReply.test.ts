import type { TFunction } from 'i18next';
import { describe, expect, it } from 'vitest';
import { autoReplyBody, autoReplyChanged, autoReplyDraft, autoReplyPreview, fillAutoReply, missingWord, waitWords } from './autoReply';
import type { AutoReplySettings } from './types';

/* Bienvenida y ausencia sin IA (0.32.0, C10): el borrador, lo que se guarda y la vista previa. */

const words: Record<string, string> = {
    'inbox.autoReply.wait.minutes': 'unos {{count}} minutos',
    'inbox.autoReply.wait.hour': 'una hora',
    'inbox.autoReply.wait.hours': 'unas {{count}} horas',
    'inbox.autoReply.wait.day': 'un día',
};
const t = ((key: string, o?: { count?: number }) => (words[key] ?? key).replace('{{count}}', String(o?.count ?? ''))) as unknown as TFunction;

const saved: AutoReplySettings = {
    welcome: { enabled: true, text: null },
    away: { enabled: false, text: 'Volvemos {{regreso}}.' },
    reply_minutes: 30,
    defaults: { welcome: '¡Hola! Te respondemos en {{tiempo}}.', away: 'Estamos fuera de horario: te respondemos {{regreso}}.' },
    preview: { welcome: '¡Hola! Te respondemos en unos 30 minutos.', away: 'Volvemos mañana a las 8:00 a. m.' },
    back_words: 'mañana a las 8:00 a. m.',
    text_max: 600,
};

describe('respuesta automática', () => {
    it('el tiempo en palabras, como en el hub', () => {
        expect([5, 30, 60, 90, 120, 480, 1440].map((m) => waitWords(m, t))).toEqual(['unos 5 minutos', 'unos 30 minutos', 'una hora', 'unas 2 horas', 'unas 2 horas', 'unas 8 horas', 'un día']);
    });

    it('la vista previa llena {{tiempo}} y {{regreso}} y no deja «a. m..»', () => {
        expect(fillAutoReply('Volvemos {{regreso}}.', { tiempo: 'x', regreso: 'mañana a las 8:00 a. m.' })).toBe('Volvemos mañana a las 8:00 a. m.');
        const draft = autoReplyDraft(saved);
        expect(autoReplyPreview('welcome', { ...draft, reply_minutes: 120 }, saved, t)).toBe('¡Hola! Te respondemos en unas 2 horas.');
        expect(autoReplyPreview('away', { ...draft, away: { enabled: true, text: '   ' } }, saved, t)).toBe('Estamos fuera de horario: te respondemos mañana a las 8:00 a. m.');
    });

    it('el borrador muestra el texto de fábrica pero no lo guarda; un texto propio sí', () => {
        const draft = autoReplyDraft(saved);
        expect(draft.welcome.text).toBe(saved.defaults.welcome);
        expect(autoReplyChanged(draft, saved)).toBe(false);
        const edited = { ...draft, welcome: { enabled: true, text: '  Hola, ya te leemos.  ' } };
        expect(autoReplyChanged(edited, saved)).toBe(true);
        expect(autoReplyBody(edited, saved.defaults)).toEqual({ welcome: { enabled: true, text: 'Hola, ya te leemos.' }, away: { enabled: false, text: 'Volvemos {{regreso}}.' }, reply_minutes: 30 });
        expect(autoReplyBody({ ...draft, away: { enabled: true, text: '' } }, saved.defaults).away).toEqual({ enabled: true, text: null });
    });

    it('avisa si la ausencia no dice cuándo vuelve el equipo o la bienvenida cuánto tarda', () => {
        expect(missingWord('away', 'Ya cerramos.')).toBe('{{regreso}}');
        expect(missingWord('away', 'Volvemos {{regreso}}.')).toBeNull();
        expect(missingWord('welcome', 'Hola')).toBe('{{tiempo}}');
        expect(missingWord('welcome', '')).toBeNull();
    });
});
