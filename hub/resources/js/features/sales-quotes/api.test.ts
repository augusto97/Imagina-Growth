import { describe, expect, it } from 'vitest';
import { chargesKey } from '@/features/charges/charges';
import { highlightKeys } from '@/features/contacts/highlightsApi';
import { inboxKeys } from '@/features/inbox/api';
import { leadKeys } from '@/features/leads/api';
import { refreshKeys } from '@/features/payments/api';
import { quoteKeys, targetQuery, touchedKeys } from './api';

/* Qué se vuelve a pedir después de mandar, cobrar o borrar una cotización (0.92.0): las claves de cada módulo, escritas aparte para no cargarlos. */

describe('lo que cambia con una cotización', () => {
    const covered = (key: readonly unknown[]) => touchedKeys('ws_1').some((k) => k.every((part, i) => part === key[i]));

    it('se vuelve a pedir la franja del chat, su perfil, el lead, «Cobros», los destacados y las listas', () => {
        for (const key of [
            inboxKeys.detail('ws_1', 'cnv_1'),
            inboxKeys.panel('ws_1', 'cnv_1'),
            leadKeys.all('ws_1'),
            leadKeys.detail('ws_1', 'ld_1'),
            chargesKey('ws_1'),
            highlightKeys.highlights('ws_1', { kind: 'contact', id: 'ct_1' }),
            ...refreshKeys('ws_1', { kind: 'contact', id: 'ct_1' }),
            quoteKeys.lists('ws_1'),
            quoteKeys.contact('ws_1', 'ct_1'),
            quoteKeys.route('ws_1', 'sqt_1', 'send'),
            quoteKeys.templates('ws_1'),
        ]) {
            expect(covered(key), key.join('/')).toBe(true);
        }
    });

    it('la que está abierta no se pide otra vez: ya llegó como quedó', () => {
        expect(covered(quoteKeys.detail('ws_1', 'sqt_1'))).toBe(false);
        // La lista de chats tampoco se baja de nuevo por esto.
        expect(covered(inboxKeys.list('ws_1', {} as never))).toBe(false);
    });

    it('para quién va en la dirección', () => {
        expect(targetQuery({ chat: 'cnv_1' })).toBe('chat=cnv_1');
        expect(targetQuery({ contact: 'ct_1' })).toBe('contact=ct_1');
    });
});
