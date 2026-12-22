import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import channels from '@/locales/es-CO/channels.json';
import connections from '@/locales/es-CO/connections.json';
import guides from '@/locales/es-CO/guides.json';
import type { ChannelAccount } from './api';
import {
    apiEmailBody,
    apiEmailFields,
    apiEmailMissing,
    bulkgateNeedsValue,
    cardWebhook,
    EMAIL_API_PROVIDERS,
    emailChoices,
    EMPTY_SMS_DRAFTS,
    emptyApiEmailDraft,
    firstEmailChoice,
    infobipBaseUrl,
    infobipBaseUrlLooksRight,
    isEmailApiProvider,
    isSmsProvider,
    MANUAL_EMAIL_WEBHOOK_PROVIDERS,
    MANUAL_WEBHOOK_PROVIDERS,
    manualWebhookUrl,
    SMS_PROVIDERS,
    smsCardInfo,
    type SmsDrafts,
    webhookSecretProblem,
    smsBody,
    smsChoices,
    smsMissing,
    smsProblems,
    smsSenderProblem,
    textSteps,
    TOKEN_WEBHOOK_PROVIDERS,
    webhookUrlOf,
} from './providers';

/*
 * Más proveedores de SMS y correo (0.58.0): qué se ofrece según el hub, los cuerpos que se mandan, lo que falta para
 * conectar, la URL del webhook para pegar a mano y que cada proveedor tenga sus pasos cortos.
 */

const t = i18n.t.bind(i18n);
const ALL_EMAIL = ['ses', 'brevo', 'mailgun', 'postmark', 'resend', 'sendgrid', 'smtp'];

describe('qué proveedores se ofrecen', () => {
    it('correo: SES (apagado si el plan no lo incluye), los de API que el hub lista y SMTP', () => {
        expect(emailChoices({ platform_email: true, providers: { email: ALL_EMAIL, sms: [] } })).toEqual(ALL_EMAIL.map((provider) => ({ provider, disabled: false })));
        // Sin SES en el plan: sale apagado para decirlo, y lo primero que se elige es Brevo.
        const noSes = emailChoices({ platform_email: false, providers: { email: ALL_EMAIL.filter((p) => p !== 'ses') } });
        expect(noSes[0]).toEqual({ provider: 'ses', disabled: true });
        expect(noSes.map((c) => c.provider)).toEqual(ALL_EMAIL);
        expect(firstEmailChoice(noSes)).toBe('brevo');
        // Un proveedor que el hub no conoce no aparece; el orden es siempre el mismo.
        expect(emailChoices({ providers: { email: ['smtp', 'mailjet', 'resend'] } }).map((c) => c.provider)).toEqual(['ses', 'resend', 'smtp']);
    });

    it('un hub de antes de la 0.58.0 (sin `providers`): SES y SMTP, como antes', () => {
        expect(emailChoices(undefined)).toEqual([
            { provider: 'ses', disabled: false },
            { provider: 'smtp', disabled: false },
        ]);
        const noPlan = emailChoices({ platform_email: false, zender_caps: { hourly: 30, daily: 200 } });
        expect(noPlan).toEqual([
            { provider: 'ses', disabled: true },
            { provider: 'smtp', disabled: false },
        ]);
        expect(firstEmailChoice(noPlan)).toBe('smtp');
        expect(firstEmailChoice(emailChoices(undefined))).toBe('ses');
    });

    it('SMS: los que lista el hub, en orden; sin lista, solo Twilio', () => {
        expect(smsChoices({ providers: { sms: ['bulkgate', 'twilio', 'infobip', 'vonage'] } })).toEqual(['twilio', 'infobip', 'bulkgate']);
        expect(smsChoices({})).toEqual(['twilio']);
        expect(smsChoices(undefined)).toEqual(['twilio']);
        expect(isSmsProvider('infobip')).toBe(true);
        expect(isSmsProvider('ses')).toBe(false);
        expect(isEmailApiProvider('postmark')).toBe(true);
        expect(isEmailApiProvider('smtp')).toBe(false);
    });
});

describe('correo por API', () => {
    it('cada proveedor pide sus campos', () => {
        expect(apiEmailFields('brevo')).toEqual(['api_key']);
        expect(apiEmailFields('mailgun')).toEqual(['api_key', 'region', 'sending_domain', 'signing_key']);
        expect(apiEmailFields('postmark')).toEqual(['api_key', 'marketing_stream']);
        expect(apiEmailFields('resend')).toEqual(['api_key']);
        expect(apiEmailFields('sendgrid')).toEqual(['api_key']);
    });

    it('el cuerpo va sin espacios de más y solo con los campos del proveedor', () => {
        const base = { ...emptyApiEmailDraft('brevo', ' Moda Andina '), api_key: ' xkeysib-123 ', from_email: ' hola@modaandina.co ', region: 'eu' as const, signing_key: 'firma' };
        expect(apiEmailBody(base)).toEqual({ provider: 'brevo', api_key: 'xkeysib-123', from_email: 'hola@modaandina.co', from_name: 'Moda Andina' });
        expect(apiEmailBody({ ...base, provider: 'mailgun', reply_to: ' ventas@modaandina.co ' })).toEqual({
            provider: 'mailgun',
            api_key: 'xkeysib-123',
            from_email: 'hola@modaandina.co',
            from_name: 'Moda Andina',
            reply_to: 'ventas@modaandina.co',
            region: 'eu',
            signing_key: 'firma',
        });
        expect(apiEmailBody({ ...base, provider: 'mailgun', sending_domain: ' MG.modaandina.co ' }).sending_domain).toBe('mg.modaandina.co');
        expect(apiEmailBody({ ...base, provider: 'brevo', sending_domain: 'mg.modaandina.co' })).not.toHaveProperty('sending_domain');
        expect(apiEmailBody({ ...base, provider: 'postmark' }).marketing_stream).toBe('broadcast');
        expect(apiEmailBody({ ...base, provider: 'postmark', marketing_stream: ' promos ' }).marketing_stream).toBe('promos');
        for (const provider of ['resend', 'sendgrid'] as const) {
            expect(Object.keys(apiEmailBody({ ...base, provider })).sort()).toEqual(['api_key', 'from_email', 'from_name', 'provider']);
        }
    });

    it('sin la clave, el remitente o (en Mailgun) la clave de firma no se puede conectar', () => {
        const draft = emptyApiEmailDraft('mailgun', 'Moda Andina');
        expect(apiEmailMissing(draft)).toEqual(['from_email', 'api_key', 'signing_key']);
        expect(apiEmailMissing({ ...draft, from_email: 'hola@modaandina.co', api_key: 'k', signing_key: 's' })).toEqual([]);
        expect(apiEmailMissing({ ...draft, provider: 'resend', from_email: 'hola@modaandina.co', api_key: 're_1' })).toEqual([]);
        expect(apiEmailMissing({ ...draft, from_name: '  ' })).toContain('from_name');
    });
});

describe('SMS', () => {
    const drafts = (over: Partial<{ [K in keyof SmsDrafts]: Partial<SmsDrafts[K]> }>): SmsDrafts => ({
        twilio: { ...EMPTY_SMS_DRAFTS.twilio, ...over.twilio },
        infobip: { ...EMPTY_SMS_DRAFTS.infobip, ...over.infobip },
        bulkgate: { ...EMPTY_SMS_DRAFTS.bulkgate, ...over.bulkgate },
    });

    it('Infobip: la URL base con https y sin la barra final', () => {
        expect(infobipBaseUrl(' abc123.api.infobip.com/ ')).toBe('https://abc123.api.infobip.com');
        expect(infobipBaseUrl('https://abc123.api.infobip.com')).toBe('https://abc123.api.infobip.com');
        expect(infobipBaseUrl('')).toBe('');
        expect(infobipBaseUrlLooksRight('abc123.api.infobip.com')).toBe(true);
        expect(infobipBaseUrlLooksRight('https://api.infobip.com/')).toBe(true);
        expect(infobipBaseUrlLooksRight('http://abc123.api.infobip.com')).toBe(false);
        expect(infobipBaseUrlLooksRight('https://abc123.api.infobip.com/sms/2/text')).toBe(false);
        expect(infobipBaseUrlLooksRight('https://abc123.api.infobip.com:8443')).toBe(false);
        expect(infobipBaseUrlLooksRight('https://portal.infobip.com')).toBe(false);
        expect(infobipBaseUrlLooksRight('https://evil.com/.api.infobip.com')).toBe(false);
    });

    it('Infobip: la URL base de una cuenta fuera de la UE lleva la región (0.69.9)', () => {
        expect(infobipBaseUrlLooksRight('abc123.api-us.infobip.com')).toBe(true);
        expect(infobipBaseUrlLooksRight('https://k3x9q.api-in.infobip.com/')).toBe(true);
        expect(infobipBaseUrlLooksRight('https://abc123.api-us.infobip.com.evil.test')).toBe(false);
        expect(infobipBaseUrlLooksRight('https://abc123.api-.infobip.com')).toBe(false);
        expect(infobipBaseUrlLooksRight('https://api-us.infobip.com')).toBe(false);
        expect(infobipBaseUrlLooksRight('http://abc123.api-us.infobip.com')).toBe(false);
        expect(smsProblems('infobip', drafts({ infobip: { base_url: 'abc123.api-us.infobip.com', api_key: 'k', from: 'ModaAndina' } }))).toEqual({});
    });

    it('el remitente: un número o un nombre de 3 a 11 letras y números', () => {
        expect(smsSenderProblem('+57 300 123 4567')).toBeNull();
        expect(smsSenderProblem('573001234567')).toBeNull();
        expect(smsSenderProblem('ModaAndina')).toBeNull();
        expect(smsSenderProblem('Moda Andina')).toBe('invalid');
        expect(smsSenderProblem('ModaAndinaSAS')).toBe('invalid');
        expect(smsSenderProblem('MA')).toBe('invalid');
        expect(smsSenderProblem('')).toBeNull();
    });

    it('el remitente también puede ser un código corto, sin + (0.69.9, como lo lee el hub)', () => {
        expect(smsSenderProblem('12345')).toBeNull();
        expect(smsSenderProblem('89 123')).toBeNull();
        expect(smsSenderProblem('+12345')).toBe('invalid');
        expect(smsSenderProblem('12')).toBe('invalid');
    });

    it('Twilio: un nombre o un código corto en «Remitente» se revisan como en Infobip (0.69.9)', () => {
        expect(smsProblems('twilio', drafts({ twilio: { account_sid: 'AC1', auth_token: 't', from: 'MiTienda' } }))).toEqual({});
        expect(smsProblems('twilio', drafts({ twilio: { account_sid: 'AC1', auth_token: 't', from: '89123' } }))).toEqual({});
        expect(smsProblems('twilio', drafts({ twilio: { account_sid: 'AC1', auth_token: 't', from: 'Mi Tienda' } }))).toEqual({ from: 'invalid' });
        expect(smsProblems('twilio', drafts({ twilio: { account_sid: 'AC1', auth_token: 't', from: '', messaging_service_sid: 'MG1' } }))).toEqual({});
        expect(smsBody('twilio', drafts({ twilio: { account_sid: 'AC1', auth_token: 'tok', from: ' MiTienda ' } }))).toEqual({ account_sid: 'AC1', auth_token: 'tok', from: 'MiTienda' });
    });

    it('los cuerpos de cada proveedor', () => {
        expect(smsBody('twilio', drafts({ twilio: { account_sid: ' AC1 ', auth_token: 'tok', from: ' +573001234567 ' } }))).toEqual({ account_sid: 'AC1', auth_token: 'tok', from: '+573001234567' });
        expect(smsBody('infobip', drafts({ infobip: { base_url: 'abc123.api.infobip.com/', api_key: ' App1 ', from: ' ModaAndina ' } }))).toEqual({
            base_url: 'https://abc123.api.infobip.com',
            api_key: 'App1',
            from: 'ModaAndina',
        });
        expect(smsBody('bulkgate', drafts({ bulkgate: { application_id: ' 39238 ', application_token: ' tok ', sender_id: 'gSystem', sender_value: 'sobra' } }))).toEqual({
            application_id: '39238',
            application_token: 'tok',
            sender_id: 'gSystem',
        });
        expect(smsBody('bulkgate', drafts({ bulkgate: { application_id: '1', application_token: 't', sender_id: 'gText', sender_value: ' ModaAndina ' } }))).toEqual({
            application_id: '1',
            application_token: 't',
            sender_id: 'gText',
            sender_value: 'ModaAndina',
        });
    });

    it('lo que falta y lo que no sirve', () => {
        expect(smsMissing('twilio', EMPTY_SMS_DRAFTS)).toEqual(['account_sid', 'auth_token']);
        expect(smsMissing('infobip', EMPTY_SMS_DRAFTS)).toEqual(['base_url', 'api_key', 'from']);
        expect(smsMissing('bulkgate', EMPTY_SMS_DRAFTS)).toEqual(['application_id', 'application_token']);
        expect(smsMissing('bulkgate', drafts({ bulkgate: { application_id: '1', application_token: 't', sender_id: 'gOwn' } }))).toEqual(['sender_value']);
        expect(['gText', 'gOwn', 'gProfile'].every((s) => bulkgateNeedsValue(s as 'gText'))).toBe(true);
        expect(bulkgateNeedsValue('gSystem') || bulkgateNeedsValue('gShort')).toBe(false);
        expect(smsProblems('infobip', drafts({ infobip: { base_url: 'https://portal.infobip.com', api_key: 'k', from: 'Moda Andina' } }))).toEqual({ base_url: 'invalid', from: 'invalid' });
        expect(smsProblems('infobip', drafts({ infobip: { base_url: 'abc.api.infobip.com', api_key: 'k', from: '+573001234567' } }))).toEqual({});
        expect(smsProblems('twilio', drafts({ infobip: { from: 'x' } }))).toEqual({});
    });
});

describe('el webhook para pegar a mano', () => {
    const account = (over: Partial<ChannelAccount>) =>
        ({ provider: 'infobip', status: 'active', webhook_url: null, webhook: null, webhook_ready: null, ...over }) as Pick<ChannelAccount, 'provider' | 'status' | 'webhook_url' | 'webhook' | 'webhook_ready'>;

    it('solo con `needs_manual` y una URL', () => {
        expect(manualWebhookUrl({ url: 'https://go.test/webhooks/infobip/cha_1/tok', needs_manual: true })).toBe('https://go.test/webhooks/infobip/cha_1/tok');
        expect(manualWebhookUrl({ registered: true, url: 'https://go.test/webhooks/email/brevo/cha_2', needs_manual: false, problem: null })).toBeNull();
        expect(manualWebhookUrl({ url: null, needs_manual: true })).toBeNull();
        expect(manualWebhookUrl(null)).toBeNull();
        expect(manualWebhookUrl(undefined)).toBeNull();
    });

    it('la tarjeta: Infobip y BulkGate siempre con su URL; el correo por API solo si falta', () => {
        expect(webhookUrlOf({ webhook_url: null, webhook: 'https://go.test/b' })).toBe('https://go.test/b');
        expect(webhookUrlOf({ webhook_url: 'https://go.test/a', webhook: 'https://go.test/b' })).toBe('https://go.test/a');
        expect(cardWebhook(account({ webhook_url: 'https://go.test/webhooks/infobip/cha_1/tok' }))).toEqual({ url: 'https://go.test/webhooks/infobip/cha_1/tok', manual: true, missing: false, secret: false });
        expect(cardWebhook(account({ provider: 'bulkgate', webhook: 'https://go.test/webhooks/bulkgate/cha_1/tok', webhook_ready: false }))).toEqual({
            url: 'https://go.test/webhooks/bulkgate/cha_1/tok',
            manual: true,
            missing: true,
            secret: false,
        });
        expect(cardWebhook(account({}))).toBeNull();
        expect(cardWebhook(account({ provider: 'brevo', webhook_ready: true, webhook_url: 'https://go.test/x' }))).toBeNull();
        // Brevo, Mailgun, Postmark y SendGrid solo sirven creados por el hub: sin URL para pegar, solo «Volver a intentar».
        expect(cardWebhook(account({ provider: 'sendgrid', webhook_ready: false, webhook_url: 'https://go.test/webhooks/email/sendgrid/cha_1' }))).toEqual({ url: null, manual: false, missing: true, secret: false });
        // Resend se puede crear a mano: la URL y su «Signing secret».
        expect(cardWebhook(account({ provider: 'resend', webhook_ready: false, webhook_url: 'https://go.test/webhooks/email/resend/cha_1' }))).toEqual({
            url: 'https://go.test/webhooks/email/resend/cha_1',
            manual: false,
            missing: true,
            secret: true,
        });
        expect(cardWebhook(account({ status: 'disconnected', webhook_url: 'https://go.test/x' }))).toBeNull();
    });

    it('Twilio también muestra su URL para pegar en el número, pero no se regenera: no lleva token (0.69.9)', () => {
        expect(cardWebhook(account({ provider: 'twilio', webhook_url: 'https://go.test/webhooks/twilio/cha_1' }))).toEqual({
            url: 'https://go.test/webhooks/twilio/cha_1',
            manual: true,
            missing: false,
            secret: false,
        });
        expect(cardWebhook(account({ provider: 'twilio', webhook_url: 'https://go.test/webhooks/twilio/cha_1', webhook_ready: false }))?.missing).toBe(true);
        expect(cardWebhook(account({ provider: 'twilio', status: 'disconnected', webhook_url: 'https://go.test/webhooks/twilio/cha_1' }))).toBeNull();
        expect(MANUAL_WEBHOOK_PROVIDERS).toEqual(['twilio', 'infobip', 'bulkgate']);
        expect(TOKEN_WEBHOOK_PROVIDERS).toEqual(['infobip', 'bulkgate']);
        expect(manualWebhookUrl({ url: 'https://go.test/webhooks/twilio/cha_1', needs_manual: true })).toBe('https://go.test/webhooks/twilio/cha_1');
    });
});

describe('la tarjeta de Infobip y BulkGate', () => {
    const base = { provider: 'infobip' as const, status: 'active' as const, webhook_seen_at: null, sms_balance: null };
    it('el último aviso y el saldo, solo si los hay', () => {
        expect(smsCardInfo(base)).toBeNull();
        expect(smsCardInfo({ ...base, sms_balance: { amount: 47.79, currency: 'USD' } })).toEqual({ seenAt: null, balance: { amount: 47.79, currency: 'USD', credits: false, low: false } });
        expect(smsCardInfo({ ...base, provider: 'bulkgate', sms_balance: { amount: 12, currency: null } })?.balance?.credits).toBe(true);
        expect(smsCardInfo({ ...base, sms_balance: { amount: null, currency: 'USD' }, webhook_seen_at: '2026-12-15T10:00:00Z' })).toEqual({ seenAt: '2026-12-15T10:00:00Z', balance: null });
        expect(smsCardInfo({ ...base, status: 'disconnected', webhook_seen_at: '2026-12-15T10:00:00Z' })).toBeNull();
        // Twilio: el último entrante (0.69.9) y, desde la 0.80.0, el saldo; `low` si queda poco.
        expect(smsCardInfo({ ...base, provider: 'twilio', sms_balance: { amount: 3.2, currency: 'USD', low: true } })?.balance).toEqual({ amount: 3.2, currency: 'USD', credits: false, low: true });
        expect(smsCardInfo({ ...base, provider: 'twilio', webhook_seen_at: '2026-12-15T10:00:00Z' })).toEqual({ seenAt: '2026-12-15T10:00:00Z', balance: null });
        expect(smsCardInfo({ ...base, provider: 'twilio' })).toBeNull();
    });
});

describe('el secreto del webhook de Resend', () => {
    it('empieza por whsec_ y no lleva espacios', () => {
        expect(webhookSecretProblem('  ')).toBe('empty');
        expect(webhookSecretProblem('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')).toBe('format');
        expect(webhookSecretProblem('whsec_corto')).toBe('format');
        expect(webhookSecretProblem(' whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw ')).toBeNull();
    });
});

describe('los textos de cada proveedor', () => {
    const c = channels.channels;

    it('cada proveedor tiene nombre, sus pasos cortos y, si hace falta, dónde pegar el webhook', () => {
        const provider = c.provider as Record<string, string>;
        for (const p of [...EMAIL_API_PROVIDERS, ...SMS_PROVIDERS]) expect(provider[p], p).toBeTypeOf('string');
        const api = c.email.api as unknown as Record<string, { steps: string[]; domain: string }>;
        for (const p of EMAIL_API_PROVIDERS) {
            const steps = textSteps(api[p]?.steps);
            expect(steps.length, p).toBeGreaterThan(0);
            expect(steps.length, p).toBeLessThanOrEqual(2);
            // Cortos y con el menú exacto entre comillas.
            for (const s of steps) expect(s.length, s).toBeLessThanOrEqual(200);
            expect(steps[0], p).toMatch(/«.+»/);
            expect(api[p]?.domain, p).toMatch(/^En .+: «.+»\.$/);
        }
        const sms = c.sms as unknown as Record<string, { steps?: string[] }>;
        for (const p of SMS_PROVIDERS) expect(textSteps(sms[p]?.steps).length, p).toBeGreaterThan(0);
        const hooks = c.webhookSetup as Record<string, string>;
        for (const p of [...MANUAL_EMAIL_WEBHOOK_PROVIDERS, ...MANUAL_WEBHOOK_PROVIDERS]) {
            expect(hooks[p], p).toMatch(/«.+»/);
            expect(hooks[p]?.length ?? 0, p).toBeLessThanOrEqual(260);
        }
    });

    it('los permisos que se piden están escritos', () => {
        expect(c.email.api.resend.steps[0]).toContain('«Full access»');
        expect(c.email.api.sendgrid.steps[0]).toContain('«Mail Send»');
        expect(c.email.api.mailgun.steps[0]).toContain('«Developer»');
        expect(c.sms.infobip.steps[0]).toContain('sms:message:send');
        expect(c.sms.infobip.baseUrlHelp).toContain('inicio de tu cuenta de Infobip');
        expect(c.sms.infobip.baseUrlHelp).toContain('api-us.infobip.com');
        expect(c.webhookSetup.twilio).toContain('«A message comes in»');
        expect(c.sms.twilio.steps.join(' ')).toContain('respuestas');
        expect(c.sms.bulkgate.steps.join(' ')).toContain('Application ID');
        for (const s of ['gSystem', 'gShort', 'gText', 'gOwn', 'gProfile'] as const) expect(t(`channels.sms.bulkgate.senders.${s}`)).not.toContain('channels.');
    });

    it('Conexiones y la guía hablan de los proveedores nuevos', () => {
        expect(connections.connections.hub.cards.sms.allows).toContain('Infobip o BulkGate');
        expect(connections.connections.hub.sheet.email.apiHelp).toContain('{{providers}}');
        expect(t('connections.hub.sheet.email.apiHelp', { providers: 'Brevo o Resend' })).toMatch(/^Brevo o Resend: /);
        const problems = guides.guides.connections.email.problems.map((p) => p.problem).join(' ');
        expect(problems).toContain('Brevo');
        expect(problems).toContain('Mailgun');
        expect(problems).toContain('Postmark');
        expect(guides.guides.connections.sms.problems.map((p) => p.problem).join(' ')).toContain('Infobip');
        expect(t('analytics.cost.costHelp')).toContain('no tienen estimado');
    });
});
