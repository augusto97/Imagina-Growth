import { describe, expect, it } from 'vitest';
import cases from '../../../../tests/fixtures/inbox/long-text.json';
import { sendPlan, textParts, textPlan } from './textParts';
import type { InboxUpload } from './types';

/*
 * La cuenta de en cuántos mensajes sale un texto largo (0.85.0) es la misma del hub: estos casos los lee también
 * `tests/Unit/Messaging/LongTextTest.php`. Si una de las dos cambia, falla aquí o allá.
 */

type Text = string | [string, number][];
interface PartsCase {
    name: string;
    text: Text;
    max: number;
    bytes?: boolean;
    limit?: number;
    parts: Text[];
}
interface PlanCase {
    name: string;
    text: Text;
    file?: InboxUpload['kind'];
    max_text: number;
    text_bytes?: boolean;
    max_caption?: number;
    messages?: number;
    over: number;
}
const { parts, plan } = cases as unknown as { parts: PartsCase[]; plan: PlanCase[] };

const written = (text: Text): string => (typeof text === 'string' ? text : text.map(([piece, times]) => piece.repeat(times)).join(''));

describe('los mismos cortes que el hub', () => {
    it.each(parts.map((c) => [c.name, c] as const))('%s', (_name, c) => {
        expect(textParts(written(c.text), c.max, c.bytes, c.limit)).toEqual(c.parts.map(written));
    });

    it.each(plan.map((c) => [c.name, c] as const))('cuántos mensajes y cuánto sobra: %s', (_name, c) => {
        const result = textPlan(written(c.text), c, c.file ?? null);
        expect(result.over).toBe(c.over);
        if (c.messages !== undefined) expect(result.messages).toBe(c.messages);
    });
});

describe('sendPlan: lo que hay en el editor', () => {
    const instagram = { max_text: 999, text_bytes: true, max_caption: 0 };
    const whatsApp = { max_text: 4096, max_caption: 1024 };

    it('un texto que cabe, o un archivo con su pie, no dice nada', () => {
        expect(sendPlan('Hola, Ana', whatsApp)).toEqual({ messages: 1, over: 0, split: false });
        expect(sendPlan('Te comparto la lista', whatsApp, ['document'])).toEqual({ messages: 1, over: 0, split: false });
        expect(sendPlan('Las fotos', whatsApp, ['image', 'image', 'image'])).toEqual({ messages: 3, over: 0, split: false });
        expect(sendPlan('', whatsApp, ['audio'])).toEqual({ messages: 1, over: 0, split: false });
        expect(sendPlan('   ', instagram, ['image', 'image'])).toEqual({ messages: 2, over: 0, split: false });
    });

    it('cuenta los archivos y las partes del texto', () => {
        expect(sendPlan('a'.repeat(5000), whatsApp)).toEqual({ messages: 2, over: 0, split: true });
        // El texto va con el primero que lo admite; si no cabe en el pie, aparte.
        expect(sendPlan('a'.repeat(1025), whatsApp, ['audio', 'document', 'image'])).toEqual({ messages: 4, over: 0, split: true });
        // Un audio no lleva pie, y Messenger e Instagram no juntan archivo y texto.
        expect(sendPlan('Te lo cuento aquí', whatsApp, ['audio'])).toEqual({ messages: 2, over: 0, split: true });
        expect(sendPlan('Te comparto la foto', instagram, ['image'])).toEqual({ messages: 2, over: 0, split: true });
    });

    it('si pasa de cinco dice cuántas letras sobran', () => {
        expect(sendPlan('a'.repeat(4096 * 5 + 7), whatsApp)).toMatchObject({ over: 7, split: true });
        expect(sendPlan('a'.repeat(999 * 4 + 7), instagram, ['image'])).toMatchObject({ over: 7, split: true });
        // También el texto que sale después de un audio, igual que al programarlo.
        expect(sendPlan('a'.repeat(4096 * 4), whatsApp, ['audio'])).toEqual({ messages: 5, over: 0, split: true });
        expect(sendPlan('a'.repeat(4096 * 4 + 7), whatsApp, ['audio'])).toMatchObject({ over: 7, split: true });
    });

    it('sin el tope del canal no se cuenta', () => {
        expect(sendPlan('a'.repeat(50_000), null)).toEqual({ messages: 1, over: 0, split: false });
        expect(sendPlan('a'.repeat(50_000), {})).toEqual({ messages: 1, over: 0, split: false });
    });
});
