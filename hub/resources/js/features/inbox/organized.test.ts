import { describe, expect, it } from 'vitest';
import { eventLine } from './lib';
import type { ChatEvent } from './types';

/* Lo que ordena la IA en la historia del chat (0.24.0): etiquetas, datos de la ficha y el cierre con su motivo. */

const event = (over: Partial<ChatEvent>): ChatEvent => ({ id: 1, kind: 'label', at: '2026-12-07T15:00:00Z', actor: { kind: 'ai', name: null }, data: {}, ...over });

describe('la IA ordena el chat', () => {
    it('etiquetas y datos guardados en una línea', () => {
        expect(eventLine(event({ data: { labels: 'Mayorista, Reclamo' } }))).toEqual({ key: 'inbox.timeline.aiLabels', values: { list: 'Mayorista, Reclamo' } });
        expect(eventLine(event({ data: {} }))).toBeNull();
        expect(eventLine(event({ kind: 'contact_field', data: { fields: 'Talla, Barrio' } }))).toEqual({ key: 'inbox.timeline.aiFields', values: { list: 'Talla, Barrio' } });
    });

    it('el cierre de la IA dice por qué; el de una persona, quién', () => {
        expect(eventLine(event({ kind: 'status', data: { to: 'closed', reason: 'Recibió el enlace y se despidió.' } }))).toEqual({ key: 'inbox.timeline.closedAiWhy', values: { why: 'Recibió el enlace y se despidió.' } });
        expect(eventLine(event({ kind: 'status', data: { to: 'closed' } }))).toEqual({ key: 'inbox.timeline.closedAi', values: {} });
        expect(eventLine(event({ kind: 'status', actor: { kind: 'user', name: 'Ana' }, data: { to: 'closed' } }))).toEqual({ key: 'inbox.timeline.closed', values: { name: 'Ana' } });
    });
});
