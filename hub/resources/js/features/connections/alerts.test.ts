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
    it('«Reconectar» abre el consentimiento de Meta, Google o TikTok y lleva a su tarjeta o a la agenda en lo demás', () => {
        expect(reconnectAction(base)).toEqual({ kind: 'oauth', provider: 'meta' });
        expect(reconnectAction({ ...base, provider: 'google' })).toEqual({ kind: 'oauth', provider: 'google' });
        expect(reconnectAction({ ...base, provider: 'google', subject: 'calendar' })).toEqual({ kind: 'link', path: 'agenda?pestana=personas' });
        // A la tarjeta donde se vuelve a conectar (0.84.0): en Conexiones apuntaba a un ancla que ya no existía y no hacía nada.
        expect(reconnectAction({ ...base, provider: 'meta_whatsapp', subject: 'workspace' })).toEqual({ kind: 'link', path: 'conexiones?tarjeta=whatsapp' });
        expect(reconnectAction({ ...base, kind: 'channel', provider: 'meta', subject: 'messenger', state: 'disconnected' })).toEqual({ kind: 'link', path: 'conexiones?tarjeta=messenger' });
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

    it('queda poco saldo de SMS (0.80.0): aviso amarillo que lleva a la tarjeta', () => {
        const low: ConnectionAlert = { ...base, kind: 'channel', provider: 'twilio', subject: 'sms', state: 'low_balance', name: '+15005550006', message: 'Te quedan 3,2 USD en Twilio.' };
        expect(alertTitle(t, low)).toBe('Te queda poco saldo de SMS');
        expect(alertBody(t, low)).toBe('Te quedan 3,2 USD en Twilio.');
        expect(isUrgent(low)).toBe(false);
        expect(reconnectAction(low)).toEqual({ kind: 'link', path: 'conexiones?tarjeta=sms' });
    });

    it('dejaron de llegar los correos de una dirección (0.96.0): en amarillo, con el motivo, y a donde se prueba', () => {
        const quiet: ConnectionAlert = { ...base, kind: 'channel', id: 'cha_9', provider: 'mailbox', subject: 'email', state: 'mail_quiet', name: 'ventas@negocio.example', message: 'El último llegó el lunes 21 de septiembre.' };
        expect(alertTitle(t, quiet)).toBe('Dejaron de llegar los correos de ventas@negocio.example');
        expect(alertBody(t, quiet)).toBe('El último llegó el lunes 21 de septiembre.');
        expect(alertBody(t, { ...quiet, message: null })).toContain('reenvío');
        expect(isUrgent(quiet)).toBe(false);
        expect(reconnectAction(quiet)).toEqual({ kind: 'link', path: 'conexiones?tarjeta=email&correo=recibir' });
    });

    it('una página que dejó de traer leads de anuncios (0.80.0): el motivo y a Leads de anuncios', () => {
        const page: ConnectionAlert = { ...base, kind: 'leads', provider: 'meta', subject: 'leads', state: 'lead_ads', name: 'Clínica Sonrisa', message: 'Meta no deja leer los clientes potenciales.' };
        expect(alertTitle(t, page)).toBe('Dejaron de llegar los leads de Facebook e Instagram (Clínica Sonrisa)');
        expect(alertBody(t, page)).toBe('Meta no deja leer los clientes potenciales.');
        expect(alertBody(t, { ...page, message: null })).toContain('Leads de anuncios');
        expect(isUrgent(page)).toBe(true);
        expect(reconnectAction(page)).toEqual({ kind: 'link', path: 'leads-de-anuncios' });
    });

    it('una hoja de Google que se detuvo (0.90.0): qué pasó, en amarillo, y a su fila; la cuenta se vuelve a conectar aquí mismo', () => {
        const sheet: ConnectionAlert = { ...base, kind: 'sheet', id: 'shl_9', provider: 'google', subject: 'sheets', state: 'sheet', name: 'Pacientes', message: 'Falta la columna «Teléfono»: la borraron o le cambiaron el título.' };
        expect(alertTitle(t, sheet)).toBe('Pacientes: dejó de guardarse en tu hoja de Google');
        expect(alertBody(t, sheet)).toBe('Falta la columna «Teléfono»: la borraron o le cambiaron el título.');
        expect(alertBody(t, { ...sheet, message: null })).toContain('no se pierde');
        expect(isUrgent(sheet)).toBe(false);
        expect(reconnectAction(sheet)).toEqual({ kind: 'link', path: 'conexiones?tarjeta=sheets&hoja=shl_9' });

        const account: ConnectionAlert = { ...base, provider: 'google', subject: 'sheets', state: 'expired', name: 'clinica@gmail.com' };
        expect(alertTitle(t, account)).toBe('Hay que volver a conectar Google Sheets');
        expect(isUrgent(account)).toBe(false);
        // No es la conexión de los anuncios: abrir esa pediría otros permisos.
        expect(reconnectAction(account)).toEqual({ kind: 'sheets' });
        // Lo que se guarda espera: decir solo «no funciona» asusta sin motivo.
        expect(alertBody(t, account)).toBe('Tus hojas dejaron de ponerse al día. Lo nuevo espera y no se pierde: al volver a conectar llega todo.');
    });
});
