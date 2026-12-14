import { describe, expect, it } from 'vitest';
import channels from '@/locales/es-CO/channels.json';
import { UNOFFICIAL_PROVIDERS } from './api';
import { iwCredential, numberStatusKey, usableNumber } from './dialogs/ImaginaWhatsDialog';
import { CONTACTS_ABILITY, contactNamesNotice, lacksContactsView } from './iwContactNames';
import { webhookRetry } from './iwWebhook';

describe('Imagina Whats', () => {
    it('es WhatsApp no oficial, como Zender', () => {
        expect(UNOFFICIAL_PROVIDERS).toEqual(['zender', 'imagina_whats']);
        expect(channels.channels.provider.imagina_whats).toContain('Imagina Whats');
    });

    it('solo se elige un número conectado y habilitado, y cada estado tiene su texto', () => {
        expect(usableNumber({ id: 1, phone: '+573105550000', name: 'Ventas', status: 'connected', enabled: true })).toBe(true);
        expect(usableNumber({ id: 2, phone: null, name: null, status: 'connected', enabled: false })).toBe(false);
        expect(usableNumber({ id: 3, phone: null, name: null, status: 'logged_out', enabled: true })).toBe(false);
        const texts = channels.channels.imaginaWhats.status as Record<string, string>;
        for (const status of ['connected', 'disconnected', 'logged_out', 'banned', 'registering', 'pending_pair', 'raro']) {
            expect(texts[numberStatusKey(status)], status).toBeTypeOf('string');
        }
        expect(numberStatusKey('pending_pair')).toBe('pairing');
        expect(numberStatusKey('raro')).toBe('other');
    });

    it('con la autorización de Imagina Whats no se pide la clave; una clave escrita gana (0.34.0, A14)', () => {
        expect(iwCredential('', true)).toEqual({ authorized: true });
        expect(iwCredential('  ', true)).toEqual({ authorized: true });
        expect(iwCredential('iw_clave_1234', true)).toEqual({ api_key: 'iw_clave_1234' });
        expect(iwCredential('iw_clave_1234', false)).toEqual({ api_key: 'iw_clave_1234' });
        const iw = channels.channels.imaginaWhats as Record<string, unknown>;
        for (const key of ['authorize', 'authorizeHelp', 'orKey', 'authorizeError', 'authorizedChecking', 'authorizedExpiredTitle', 'authorizedExpired']) {
            expect(iw[key], key).toBeTypeOf('string');
        }
    });

    it('el permiso de los contactos es opcional: se avisa al conectar y en la tarjeta del número (0.36.4)', () => {
        expect(CONTACTS_ABILITY).toBe('contacts.view');
        expect(lacksContactsView({ optional_missing: ['contacts.view'] })).toBe(true);
        expect(lacksContactsView({ optional_missing: [] })).toBe(false);
        expect(lacksContactsView({})).toBe(false);
        expect(lacksContactsView(null)).toBe(false);
        expect(contactNamesNotice({ provider: 'imagina_whats', contact_names: 'permission' })).toBe('permission');
        expect(contactNamesNotice({ provider: 'imagina_whats', contact_names: 'plan' })).toBe('plan');
        expect(contactNamesNotice({ provider: 'imagina_whats', contact_names: 'ok' })).toBeNull();
        expect(contactNamesNotice({ provider: 'imagina_whats', contact_names: 'unknown' })).toBeNull();
        expect(contactNamesNotice({ provider: 'meta_cloud', contact_names: null })).toBeNull();
        const iw = channels.channels.imaginaWhats as Record<string, unknown>;
        for (const key of ['optional', 'namesTitle', 'names']) {
            expect(iw[key], key).toBeTypeOf('string');
        }
        const card = iw.namesCard as Record<string, string>;
        expect(card.permission).toContain('{{ability}}');
        expect(card.plan).toBeTypeOf('string');
        expect(iw.names as string).toContain('{{ability}}');
    });

    it('sin el aviso de mensajes entrantes, la tarjeta ofrece volver a intentarlo (0.43.1)', () => {
        const base = { provider: 'imagina_whats', status: 'active', webhook_ready: true, last_error: null } as const;
        expect(webhookRetry(base)).toBeNull();
        expect(webhookRetry({ ...base, webhook_ready: false })).toBe('missing');
        expect(webhookRetry({ ...base, webhook_ready: false, last_error: 'Imagina Whats no devolvió…' })).toBe('missing');
        expect(webhookRetry({ ...base, last_error: 'El secreto ya no sirve' })).toBe('error');
        expect(webhookRetry({ ...base, webhook_ready: false, status: 'disconnected' })).toBeNull();
        expect(webhookRetry({ ...base, provider: 'zender', webhook_ready: null, last_error: 'algo' })).toBeNull();
        expect(webhookRetry({ ...base, provider: 'meta_cloud', webhook_ready: undefined })).toBeNull();
        const iw = channels.channels.imaginaWhats as Record<string, unknown>;
        for (const key of ['webhookProblemHelp', 'webhookMissing', 'webhookRetry', 'webhookFixed', 'webhookStill']) {
            expect(iw[key], key).toBeTypeOf('string');
        }
        expect(iw.webhookProblemHelp as string).toContain(iw.webhookRetry as string);
    });
});
