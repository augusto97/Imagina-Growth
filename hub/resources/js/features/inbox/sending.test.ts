import { beforeEach, describe, expect, it } from 'vitest';
import { timeline } from './lib';
import { clearSent, confirmSending, endSending, type Sending, startSending, useSendingStore, withSending } from './sending';
import type { ChatMessage } from './types';
import { leftOf, type Unsent, withUnsent } from './unsent';

/* Lo que está saliendo y lo que no salió se ven con los mensajes del chat, sin repetirse ni desordenarse cuando un texto largo
 * sale en varios (0.85.0). */

const limits = { max_text: 10 };
const LONG = 'uno dos. tres. cuatro.';
const PARTS = ['uno dos.', 'tres.', 'cuatro.'];

function message(id: string, over: Partial<ChatMessage> = {}): ChatMessage {
    return { id, client_id: null, direction: 'out', type: 'text', text: id, status: 'sent', attachments: [], at: '2026-12-23T15:00:00Z', ...over } as unknown as ChatMessage;
}
const sending = (over: Partial<Sending> = {}): Sending => ({ clientId: 'x', text: LONG, replyTo: null, at: '2026-12-23T15:00:01Z', seen: null, ...over });
const unsent = (over: Partial<Unsent> = {}): Unsent => ({
    clientId: 'x', body: { type: 'text', text: LONG }, keepAi: false, quote: null, reason: 'Se cortó la conexión.', at: '2026-12-23T15:00:01Z', ...over,
});
const lines = (messages: ChatMessage[]) => messages.map((m) => [m.id, m.text, m.status]);
/** Los que ya creó el hub de ese envío. */
const arrived = (...texts: string[]) => texts.map((text, n) => message(`msg_${n + 1}`, { client_id: n === 0 ? 'x' : `x:${n + 1}`, text, status: 'queued' }));

describe('lo que está saliendo', () => {
    it('se ve un mensaje por cada parte, después de los del chat', () => {
        const chat = [message('msg_0', { direction: 'in' })];
        expect(lines(withSending(chat, [sending()], limits)).slice(1)).toEqual([['tmp_x', PARTS[0], 'sending'], ['tmp_x:2', PARTS[1], 'sending'], ['tmp_x:3', PARTS[2], 'sending']]);
        expect(withSending([], [sending({ text: 'Hola' })], limits)).toHaveLength(1);
        expect(withSending([], [sending()], null)).toHaveLength(1); // sin saber cuánto cabe, uno
        expect(withSending(chat, [], limits)).toBe(chat);
    });

    it('cada parte se cambia por la del hub apenas llega, aunque el envío no haya terminado', () => {
        expect(lines(withSending(arrived('uno dos.', 'tres.'), [sending()], limits))).toEqual([['msg_1', PARTS[0], 'queued'], ['msg_2', PARTS[1], 'queued'], ['tmp_x:3', PARTS[2], 'sending']]);
        const all = arrived('uno dos.', 'tres.', 'cuatro.');
        expect(withSending(all, [sending()], limits)).toBe(all);
    });

    it('muestra a qué responde, solo en el primero', () => {
        const chat = [message('msg_0', { direction: 'in', text: '¿Cuánto vale?' })];
        const shown = withSending(chat, [sending({ replyTo: 'msg_0' })], limits);
        expect(shown[1]?.quoted).toEqual({ id: 'msg_0', direction: 'in', type: 'text', text: '¿Cuánto vale?' });
        expect(shown[2]?.quoted).toBeNull();
        expect(withSending([], [sending({ replyTo: 'msg_0' })], limits)[0]?.quoted).toBeNull();
    });
});

describe('cuándo deja de estar saliendo', () => {
    const now = () => useSendingStore.getState().chats['cnv_1'] ?? [];
    beforeEach(() => useSendingStore.setState({ chats: {} }));

    it('al confirmarlo el hub sigue a la vista hasta que el chat trae otros mensajes', () => {
        const before = [message('msg_0')];
        startSending('cnv_1', { clientId: 'x', text: 'Hola', replyTo: null });
        startSending('cnv_1', { clientId: 'y', text: '¿Sigues ahí?', replyTo: null });
        confirmSending('cnv_1', 'x', before);
        clearSent('cnv_1', before); // el chat que se ve es de antes
        expect(now().map((s) => s.clientId)).toEqual(['x', 'y']);
        clearSent('cnv_1', [...before, message('msg_1')]);
        expect(now().map((s) => s.clientId)).toEqual(['y']); // el otro sigue saliendo
        endSending('cnv_1', 'y');
        expect(now()).toEqual([]);
    });

    it('repetir un envío no lo deja dos veces', () => {
        startSending('cnv_1', { clientId: 'x', text: 'Hola', replyTo: null });
        confirmSending('cnv_1', 'x', []);
        startSending('cnv_1', { clientId: 'x', text: 'Hola', replyTo: null });
        expect(now()).toHaveLength(1);
        expect(now()[0]?.seen).toBeNull();
    });
});

describe('lo que no salió', () => {
    it('es una sola burbuja con todo el texto', () => {
        expect(lines(withUnsent([], [unsent()], limits))).toEqual([['tmp_x', LONG, 'failed']]);
        expect(leftOf([], unsent(), limits)).toEqual({ text: LONG, some: false });
    });

    it('si el hub alcanzó a mandar una parte, es solo lo que falta', () => {
        const chat = arrived('uno dos.');
        expect(lines(withUnsent(chat, [unsent()], limits))).toEqual([['msg_1', PARTS[0], 'queued'], ['tmp_x', 'tres. cuatro.', 'failed']]);
        expect(leftOf(chat, unsent(), limits)).toEqual({ text: 'tres. cuatro.', some: true });
    });

    it('y si salió todo, no se ve: la respuesta se perdió, el mensaje no', () => {
        const chat = arrived(...PARTS);
        expect(withUnsent(chat, [unsent()], limits)).toBe(chat);
        expect(leftOf(chat, unsent(), limits).text).toBeNull();
    });
});

describe('en qué orden se ven', () => {
    const order = (messages: ChatMessage[]) => timeline(messages, []).map((i) => (i.type === 'message' ? i.message.id : i.type));

    it('las partes de un texto van seguidas mientras salen y también si una falló', () => {
        // La hora de lo que ya salió es la de salida; la de lo que sigue en la fila, la de cuando se escribió: es más vieja.
        const part = (n: number, status: string, at: string) => message(`msg_${n}`, { client_id: n === 1 ? 'x' : `x:${n}`, status, at });
        expect(order([part(1, 'sent', '2026-12-23T15:00:05Z'), part(2, 'queued', '2026-12-23T15:00:02Z'), part(3, 'queued', '2026-12-23T15:00:02Z')])).toEqual(['msg_1', 'msg_2', 'msg_3']);
        expect(order([part(1, 'read', '2026-12-23T15:00:05Z'), part(2, 'failed', '2026-12-23T15:00:02Z'), part(3, 'denied', '2026-12-23T15:00:02Z')])).toEqual(['msg_1', 'msg_2', 'msg_3']);
    });

    it('lo que todavía no sale no se ve encima de lo que ya salió', () => {
        const chat = [message('a', { at: '2026-12-23T15:00:05Z' }), message('b', { status: 'queued', at: '2026-12-23T15:00:03Z' }), message('c', { direction: 'in', status: 'received', at: '2026-12-23T15:00:04Z' })];
        expect(order(chat)).toEqual(['c', 'a', 'b']);
        // Tampoco si el reloj de este computador va atrasado.
        const late = withSending([message('d', { at: '2026-12-23T15:10:00Z' })], [sending({ text: 'Hola' })], limits);
        expect(order(late)).toEqual(['d', 'tmp_x']);
    });

    it('uno que falló hace rato se queda en su lugar aunque otro de antes haya salido al otro día', () => {
        const chat = [message('aplazado', { at: '2026-12-24T13:00:00Z' }), message('fallo', { status: 'failed', at: '2026-12-23T21:00:00Z' }), message('hoy', { at: '2026-12-24T14:00:00Z' })];
        expect(order(chat)).toEqual(['fallo', 'aplazado', 'hoy']);
        expect(timeline(chat, []).map((i) => i.at)).toEqual(['2026-12-23T21:00:00Z', '2026-12-24T13:00:00Z', '2026-12-24T14:00:00Z']);
    });
});
