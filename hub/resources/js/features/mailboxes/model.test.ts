import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/email-in.json';
import { type Mailbox, type MailSeen, settled } from './api';
import { asksToConfirm, gmailFilter, lateCauses, looksLikeEmail, mailboxState, mailOutcome, PROVIDERS, receivingNeedsYou, receivingStatus, stepsKey, suggestName } from './model';

/* «Recibir correos aquí» (0.96.0): qué se le dice a quien conecta un correo, sin pantalla. */

const names = texts.emailIn.names as Record<string, string>;
const known = (key: string) => names[key] ?? '';
const box = (more: Partial<Mailbox> = {}): Mailbox => ({
    id: 'imb_1',
    account_id: 'cha_9',
    name: 'Ventas',
    address: 'negocio-7k2m@entra.example',
    public_address: 'ventas@negocio.example',
    provider: 'gmail',
    status: 'active',
    bank_notices: false,
    to: null,
    verified_at: '2026-12-20T10:00:00Z',
    last_received_at: '2026-12-24T10:00:00Z',
    week: { received: 4, chats: 3 },
    confirmation: null,
    problem: null,
    ...more,
});
const seen = (more: Partial<MailSeen> = {}): MailSeen => ({ id: 'iem_1', at: '2026-12-24T10:00:00Z', state: 'chat', reason: null, from: { name: 'Ana', email: 'ana@correo.example' }, subject: 'Hola', direct: false, conversation_id: 'conv_1', ...more });
const confirmation = { url: 'https://mail.google.com/mail/vf-1', code: null, from: 'ventas@negocio.example', other: false, at: '2026-12-24T10:00:00Z', expires_at: '2026-12-31T10:00:00Z' };

describe('el nombre que se propone', () => {
    it('es el de siempre, con su tilde, o el de la dirección bien escrito', () => {
        expect(suggestName('ventas@negocio.example', known)).toBe('Ventas');
        expect(suggestName('Facturacion@negocio.example', known)).toBe('Facturación');
        expect(suggestName('servicio-al-cliente@negocio.example', known)).toBe('Servicio al cliente');
        expect(suggestName('laura.gomez@negocio.example', known)).toBe('Laura Gomez');
        expect(suggestName('', known)).toBe('');
    });

    it('se mira dónde está solo cuando la dirección está completa', () => {
        expect(['ventas', 'ventas@', 'ventas@negocio', 'ventas@negocio.c'].map(looksLikeEmail)).toEqual([false, false, false, false]);
        expect(looksLikeEmail(' ventas@negocio.co ')).toBe(true);
    });
});

describe('los pasos y las causas, según dónde está el correo', () => {
    it('cada uno tiene los suyos, escritos', () => {
        const steps = texts.emailIn.steps as Record<string, Record<string, string[]>>;
        for (const provider of [...PROVIDERS, null]) {
            for (const part of ['all', 'some'] as const) {
                const [of = '', which = ''] = stepsKey(provider, part).split('.');
                expect(steps[of]?.[which]?.length ?? 0, `${provider} ${part}`).toBeGreaterThan(2);
            }
        }
        expect(gmailFilter('ventas@negocio.example')).toBe('to:ventas@negocio.example');
        expect([asksToConfirm('gmail'), asksToConfirm('workspace'), asksToConfirm('m365'), asksToConfirm(null)]).toEqual([true, true, false, false]);
    });

    it('si no llega, tres causas de ese proveedor, y la de Microsoft 365 empieza por el permiso', () => {
        const written = Object.keys(texts.emailIn.late.cause);
        for (const provider of [...PROVIDERS, null]) {
            for (const part of ['all', 'some'] as const) {
                const causes = lateCauses(provider, part);
                expect(new Set(causes).size).toBe(3);
                expect(causes.filter((c) => !written.includes(c))).toEqual([]);
            }
        }
        expect(lateCauses('m365', 'all')[0]).toBe('blocked');
        expect(lateCauses('gmail', 'some')).toContain('filter');
    });
});

describe('qué dice el correo de prueba', () => {
    const says = (more: Partial<MailSeen>) => mailOutcome(seen(more), 'ventas@negocio.example');

    it('funciona si llegó por el reenvío; directo a la nuestra no prueba nada', () => {
        expect(says({})).toBe('works');
        expect(says({ state: 'taken', reason: 'bank_notice' })).toBe('works');
        expect(says({ direct: true })).toBe('direct');
        expect(says({ state: 'received' })).toBe('reading');
    });

    it('explica por qué no abrió un chat', () => {
        expect(says({ state: 'other', reason: 'own' })).toBe('own');
        expect(says({ state: 'other', reason: 'forwarded' })).toBe('own');
        // La regla de Outlook que «reenvía» lo manda como si lo hubiera escrito el buzón.
        expect(says({ state: 'other', reason: 'forwarded', from: { name: null, email: 'ventas@negocio.example' } })).toBe('rewritten');
        expect(says({ state: 'other', reason: 'automatic' })).toBe('machine');
        expect(says({ state: 'other', reason: 'spam' })).toBe('spam');
    });

    it('deja de preguntar cuando ya funcionó, no antes', () => {
        expect([settled(null), settled(seen({ state: 'received' })), settled(seen({ direct: true })), settled(seen({ state: 'other', reason: 'spam' })), settled(seen())]).toEqual([false, false, false, false, true]);
    });
});

describe('lo que dice la tarjeta', () => {
    const none = box({ last_received_at: null, verified_at: null });

    it('primero lo que se cayó, después lo que falta', () => {
        expect(receivingStatus(undefined)).toBeNull();
        expect(receivingStatus([])).toBeNull();
        expect(receivingStatus([box()])).toMatchObject({ tone: 'on', label: 'mailOn', detail: 'ventas@negocio.example' });
        expect(receivingStatus([none])).toMatchObject({ tone: 'attention', label: 'mailWaiting' });
        expect(receivingStatus([box(), { ...none, confirmation }])).toMatchObject({ label: 'mailConfirm' });
        expect(receivingStatus([box(), box({ problem: { code: 'quiet', since: null, message: 'x' } }), { ...none, confirmation }])).toMatchObject({ label: 'mailStopped' });
    });

    it('una que se empezó y no se terminó no tapa las que sí reciben', () => {
        expect(receivingStatus([none, box({ public_address: 'info@negocio.example' })])).toMatchObject({ tone: 'on', detail: 'info@negocio.example' });
    });

    it('la tarjeta se abre en «Recibir» solo si es ahí donde falta algo', () => {
        expect(receivingNeedsYou({ tone: 'attention', label: 'mailWaiting' })).toBe(true);
        expect(receivingNeedsYou({ tone: 'attention', label: 'mailOnly' })).toBe(false);
        expect(receivingNeedsYou(undefined)).toBe(false);
        expect([mailboxState(none), mailboxState({ ...none, confirmation }), mailboxState(box())]).toEqual(['waiting', 'confirm', 'on']);
    });
});
