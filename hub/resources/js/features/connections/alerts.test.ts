import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import type { ConnectionAlert } from './api';
import { alertBody, alertTitle, isUrgent, reconnectAction } from './alerts';

const t = i18n.t.bind(i18n);

const base: ConnectionAlert = {
    kind: 'connection',
    id: 'oac_1',
    provider: 'meta',
    subject: 'workspace',
    state: 'expires_7d',
    name: 'Pinturas La 14 SAS',
    expires_at: '2026-11-30T14:00:00Z',
    message: null,
};

describe('aviso de conexiones por vencer o caídas', () => {
    it('«Reconectar» abre el consentimiento de Meta, Google o TikTok y lleva a Conexiones o a la agenda en lo demás', () => {
        expect(reconnectAction(base)).toEqual({ kind: 'oauth', provider: 'meta' });
        expect(reconnectAction({ ...base, provider: 'google' })).toEqual({ kind: 'oauth', provider: 'google' });
        expect(reconnectAction({ ...base, provider: 'google', subject: 'calendar' })).toEqual({ kind: 'link', path: 'agenda?pestana=personas' });
        expect(reconnectAction({ ...base, provider: 'meta_whatsapp', subject: 'whatsapp' })).toEqual({ kind: 'link', path: 'conexiones' });
        expect(reconnectAction({ ...base, kind: 'channel', provider: 'meta', subject: 'messenger', state: 'disconnected' })).toEqual({ kind: 'link', path: 'conexiones' });
    });

    it('dice qué vence y cuándo, en palabras del dueño', () => {
        expect(alertTitle(t, base, 'es-CO', 'America/Bogota')).toBe('Meta (Facebook e Instagram) vence el 30 de nov de 2026');
        expect(alertTitle(t, { ...base, state: 'expires_1d' })).toBe('Meta (Facebook e Instagram) vence mañana');
        expect(alertTitle(t, { ...base, provider: 'google', subject: 'calendar', state: 'expired' })).toBe('Hay que volver a conectar Google Calendar de la agenda');
        const number: ConnectionAlert = {
            ...base,
            kind: 'channel',
            provider: 'meta_whatsapp',
            subject: 'whatsapp',
            state: 'disconnected',
            name: '+57 300 0000000',
            message: 'Meta desconectó este número.',
        };
        expect(alertTitle(t, number)).toBe('Tu WhatsApp +57 300 0000000 se desconectó');
        expect(alertBody(t, number)).toBe('Meta desconectó este número.');
        expect(alertBody(t, base)).toContain('Vuelve a conectarlo antes');
        expect(isUrgent(number)).toBe(true);
        expect(isUrgent(base)).toBe(false);
        // Meta lleva horas pasando el número a otro celular (0.75.0): se avisa sin decir que se desconectó.
        const moving: ConnectionAlert = { ...number, state: 'reconnecting', message: null };
        expect(alertTitle(t, moving)).toBe('Tu WhatsApp +57 300 0000000 lleva horas reconectándose con Meta');
        expect(alertBody(t, moving)).toContain('Sigues recibiendo');
        expect(isUrgent(moving)).toBe(false);
    });

    it('la clave de IA que dejó de servir (0.77.0): qué pasó y a Ajustes → IA', () => {
        const key: ConnectionAlert = { ...base, kind: 'ai', provider: 'openai', subject: 'ai', state: 'ai_key', name: 'OpenAI', message: 'Tu cuenta de OpenAI no tiene saldo.' };
        expect(alertTitle(t, key)).toBe('Tu clave de IA de OpenAI dejó de funcionar');
        expect(alertBody(t, key)).toBe('Tu cuenta de OpenAI no tiene saldo.');
        expect(isUrgent(key)).toBe(true);
        expect(reconnectAction(key)).toEqual({ kind: 'link', path: 'ia' });
    });

    it('un canal que no está enviando o que Meta restringió (0.77.0): el motivo y a su tarjeta', () => {
        const problem: ConnectionAlert = { ...base, kind: 'channel', provider: 'smtp', subject: 'email', state: 'problem', name: 'moda.co', message: 'Tu servidor de correo no acepta la contraseña.' };
        expect(alertTitle(t, problem)).toBe('Tu Correo moda.co dejó de enviar');
        expect(alertBody(t, problem)).toBe('Tu servidor de correo no acepta la contraseña.');
        expect(reconnectAction(problem)).toEqual({ kind: 'link', path: 'conexiones?tarjeta=email' });
        const restricted: ConnectionAlert = { ...problem, provider: 'meta_whatsapp', subject: 'whatsapp', state: 'restricted', name: '+57 300 0000000', message: null };
        expect(alertTitle(t, restricted)).toBe('Meta restringió tu WhatsApp +57 300 0000000');
        expect(alertBody(t, restricted)).toContain('tarjeta del canal');
        expect([isUrgent(problem), isUrgent(restricted)]).toEqual([true, true]);
    });
});
