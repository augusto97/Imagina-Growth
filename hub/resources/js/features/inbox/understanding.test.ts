import { describe, expect, it } from 'vitest';
import type { ContactPanelData } from './types';
import {
    attachmentLost,
    canRetry,
    durationLabel,
    headerCart,
    INSTRUCTION_MAX,
    instructionLeft,
    MEDIA_PENDING_MS,
    mediaLost,
    noReplyFix,
    payableOrders,
    problemText,
    receiptChip,
    retryTarget,
    sellStep,
    sourcesLine,
    transcriptPreview,
    transcriptView,
    visionView,
    waitingMinutes,
} from './understanding';

/* Escucha, ve y cobra en la bandeja (0.16.0): la lógica pura detrás de la burbuja, la barra de la IA y el editor. */

const panel = (patch: Partial<ContactPanelData> = {}): ContactPanelData => ({
    contact: { id: 'ct_1', name: 'Ana', phone: null, city: null, lifecycle_stage: null, orders_count: 0, revenue_total: '0', rfm_segment: null, points: 0, tier: null, wallet: '0' },
    orders: [],
    cart: null,
    segments: [],
    last_product_viewed: null,
    origin: { ad: false, source: null, first_source: null },
    ...patch,
});

describe('notas de voz y fotos', () => {
    it('solo ofrece volver a intentar lo que puede salir distinto', () => {
        expect(canRetry('provider')).toBe(true);
        expect(canRetry('unavailable')).toBe(true);
        expect(canRetry('limit')).toBe(true);
        expect(canRetry('too_long')).toBe(false);
        expect(canRetry('too_large')).toBe(false);
        expect(canRetry('unsupported')).toBe(false);
        expect(canRetry('off')).toBe(false);
        expect(canRetry(undefined)).toBe(false);
    });

    it('muestra la transcripción, la espera o el motivo', () => {
        expect(transcriptView(null)).toBeNull();
        expect(transcriptView({ status: 'pending' })).toEqual({ state: 'pending' });
        expect(transcriptView({ status: 'done', text: '  Hola, ¿tienen talla M?  ' })).toEqual({ state: 'done', text: 'Hola, ¿tienen talla M?' });
        // Una transcripción vacía no se muestra como texto: es una falla que se puede volver a intentar.
        expect(transcriptView({ status: 'done', text: '   ' })).toEqual({ state: 'failed', reason: 'provider', retry: true });
        expect(transcriptView({ status: 'failed', reason: 'too_long' })).toEqual({ state: 'failed', reason: 'too_long', retry: false });
    });

    it('muestra lo que ve la IA o por qué no pudo', () => {
        expect(visionView(undefined)).toBeNull();
        expect(visionView({ status: 'pending' })).toEqual({ state: 'pending' });
        expect(visionView({ status: 'done', kind: 'product_photo', description: 'Una camisa azul de botones.' })).toEqual({ state: 'done', text: 'Una camisa azul de botones.' });
        expect(visionView({ status: 'failed', reason: 'off' })).toEqual({ state: 'failed', reason: 'off', retry: false });
    });

    it('vuelve a intentar con el primer archivo que ya tiene id', () => {
        expect(retryTarget({ attachments: [{ type: 'audio' }, { id: 'att_2', type: 'audio' }] as never })).toBe('att_2');
        expect(retryTarget({ attachments: [] })).toBeNull();
    });

    it('da la duración y la vista previa de la transcripción', () => {
        expect(durationLabel(42.4)).toBe('0:42');
        expect(durationLabel(125)).toBe('2:05');
        expect(durationLabel(0)).toBeNull();
        expect(durationLabel(undefined)).toBeNull();
        expect(transcriptPreview('corto')).toBe('corto');
        const long = 'Hola buenas tardes quería saber si todavía tienen disponible la chaqueta negra que vi ayer en la página';
        const preview = transcriptPreview(long, 40);
        expect(preview.endsWith('…')).toBe(true);
        expect(preview.length).toBeLessThanOrEqual(41);
        expect(long.startsWith(preview.slice(0, -1))).toBe(true);
        expect(preview).not.toMatch(/\s…$/);
    });
});

describe('comprobantes de pago', () => {
    it('arma el chip solo para un comprobante leído y nunca lo da por confirmado', () => {
        const chip = receiptChip({ status: 'done', kind: 'payment_receipt', description: 'Comprobante de Nequi', receipt: { amount: '85000.00', reference: 'M123', bank: 'Nequi' } }, 'COP', 'es-CO');
        expect(chip).not.toBeNull();
        expect(chip?.amount).toMatch(/85\.000/);
        expect(chip?.reference).toBe('M123');
        expect(chip?.bank).toBe('Nequi');
        expect(receiptChip({ status: 'done', kind: 'product_photo', description: 'Una camisa' }, 'COP', 'es-CO')).toBeNull();
        expect(receiptChip({ status: 'pending' }, 'COP', 'es-CO')).toBeNull();
    });

    it('sin monto legible deja el chip sin cifra', () => {
        expect(receiptChip({ status: 'done', kind: 'payment_receipt', description: 'Un comprobante borroso' }, 'COP', 'es-CO')).toEqual({ amount: null, reference: null, bank: null });
        expect(receiptChip({ status: 'done', kind: 'payment_receipt', description: 'x', receipt: { amount: 'abc' } }, 'COP', 'es-CO')?.amount).toBeNull();
    });
});

describe('enlaces de pago y carrito', () => {
    it('sigue el enlace de enviado a pagado', () => {
        expect(sellStep({ kind: 'payment', status: 'sent' })).toBe(0);
        expect(sellStep({ kind: 'cart', status: 'opened' })).toBe(1);
        expect(sellStep({ kind: 'pending_payment', status: 'paid' })).toBe(2);
    });

    it('muestra el carrito del encabezado solo si está vivo y con productos', () => {
        const cart = { status: 'active', items_count: 2, subtotal: '120000', currency: 'COP', items: [{ name: 'Camisa', qty: 2 }], restore_url: null };
        expect(headerCart(panel({ cart }))).toEqual(cart);
        expect(headerCart(panel({ cart: { ...cart, status: 'abandoned' } }))?.status).toBe('abandoned');
        expect(headerCart(panel({ cart: { ...cart, status: 'converted' } }))).toBeNull();
        expect(headerCart(panel({ cart: { ...cart, items_count: 0 } }))).toBeNull();
        expect(headerCart(undefined)).toBeNull();
    });

    it('ofrece el enlace de pago solo en pedidos pendientes con enlace', () => {
        const order = { id: 'or_1', number: '101', status: 'pending', total: '50000', currency: 'COP', created_at: null };
        const data = panel({ orders: [{ ...order, can_pay: true }, { ...order, id: 'or_2', can_pay: false }, { ...order, id: 'or_3' }] });
        expect(payableOrders(data).map((o) => o.id)).toEqual(['or_1']);
        expect(payableOrders(undefined)).toEqual([]);
    });
});

describe('la barra de la IA y el editor', () => {
    it('dice dónde se arregla que la IA no respondiera', () => {
        expect(noReplyFix('no_balance')).toBe('billing');
        expect(noReplyFix('ai_disabled')).toBe('agent');
        expect(noReplyFix('blocked')).toBe('agent');
        expect(noReplyFix('provider')).toBeNull();
        expect(noReplyFix('team_hours')).toBeNull();
    });

    it('cuenta los minutos de espera', () => {
        const now = new Date('2026-12-06T15:10:00Z');
        expect(waitingMinutes('2026-12-06T15:00:30Z', now)).toBe(9);
        expect(waitingMinutes('2026-12-06T15:20:00Z', now)).toBe(0);
        expect(waitingMinutes('no es una fecha', now)).toBe(0);
    });

    it('resume las fuentes de una sugerencia sin repetir', () => {
        expect(sourcesLine(undefined)).toBeNull();
        expect(sourcesLine([{ id: 'a', title: '  ' }])).toBeNull();
        expect(
            sourcesLine([
                { id: 'a', title: 'Envíos' },
                { id: 'b', title: 'Envíos' },
                { id: 'c', title: 'Garantía' },
                { id: 'd', title: 'Cambios' },
                { id: 'e', title: 'Horarios' },
            ]),
        ).toEqual({ titles: ['Envíos', 'Garantía'], more: 2 });
    });

    it('cuenta lo que queda de una instrucción para la IA', () => {
        expect(instructionLeft('')).toBe(INSTRUCTION_MAX);
        expect(instructionLeft('  Ofrécele el envío gratis  ')).toBe(INSTRUCTION_MAX - 'Ofrécele el envío gratis'.length);
        expect(instructionLeft('x'.repeat(INSTRUCTION_MAX + 3))).toBe(-3);
    });
});

describe('por qué no se guardó un archivo', () => {
    it('dice el estado y el servidor cuando los hay', () => {
        expect(problemText({ code: 'http', status: 403, host: 'whats.imagina.cloud' })).toEqual({
            key: 'http_host',
            values: { status: 403, host: 'whats.imagina.cloud' },
            retry: true,
        });
        expect(problemText({ code: 'login_page', host: 'whats.imagina.cloud' }).key).toBe('login_page_host');
        expect(problemText({ code: 'login_page' }).key).toBe('login_page');
    });

    it('sin estado, un error HTTP se dice como una descarga fallida', () => {
        expect(problemText({ code: 'http' }).key).toBe('download');
    });

    it('los permisos de la clave no llevan el servidor y se pueden volver a intentar', () => {
        const text = problemText({ code: 'key_permission', status: 403, host: 'whats.imagina.cloud' });
        expect(text.key).toBe('key_permission');
        expect(text.retry).toBe(true);
    });

    it('lo que no cambia con otro intento no ofrece volver a intentar', () => {
        expect(problemText({ code: 'too_large' }).retry).toBe(false);
        expect(problemText({ code: 'unsupported' }).retry).toBe(false);
    });

    it('un código desconocido se dice como una descarga fallida', () => {
        expect(problemText({ code: 'algo_nuevo' })).toEqual({ key: 'download', values: {}, retry: true });
    });
});

describe('un archivo que se perdió', () => {
    const now = Date.parse('2026-12-07T15:00:00Z');
    const ago = (ms: number) => new Date(now - ms).toISOString();

    it('se da por perdido con motivo o pasado el tiempo de espera, nunca antes', () => {
        expect(attachmentLost({ id: 'att_1', ready: false, problem: { code: 'http', status: 403 } }, ago(1_000), now)).toBe(true);
        expect(attachmentLost({ id: 'att_1', ready: false, problem: null }, ago(MEDIA_PENDING_MS + 1), now)).toBe(true);
        expect(attachmentLost({ id: 'att_1', ready: false, problem: null }, ago(60_000), now)).toBe(false);
        expect(attachmentLost({ id: 'att_1', ready: true, problem: null }, ago(MEDIA_PENDING_MS + 1), now)).toBe(false);
        expect(attachmentLost({ ready: false }, ago(MEDIA_PENDING_MS + 1), now)).toBe(false);
    });

    it('lo que se iba a entender de él deja de estar «en proceso»', () => {
        const att = { id: 'att_1', kind: 'image', mime: 'image/jpeg', caption: null, ready: false, problem: null };
        expect(mediaLost({ attachments: [att], at: ago(MEDIA_PENDING_MS + 1) }, now)).toBe(true);
        expect(mediaLost({ attachments: [att], at: ago(30_000) }, now)).toBe(false);
    });
});
