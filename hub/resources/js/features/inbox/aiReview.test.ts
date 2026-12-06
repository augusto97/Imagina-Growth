import { describe, expect, it } from 'vitest';
import { listQuery } from './api';
import { DEFAULT_FILTERS } from './ConversationListPane';
import { actionEventLine, customTopicName, dueLabel, isReviewSuggestion, minutesLeft, reviewEventLine, reviewText, topicKey, topicLabel } from './aiReview';
import { eventLine } from './lib';
import type { AiReview, ChatEvent } from './types';

/* La respuesta que espera aprobación y las acciones propias en el chat (0.22.0, docs/diseno/acciones-revisor.md §2). */

const now = new Date('2026-12-06T15:00:00Z');

function review(patch: Partial<AiReview> = {}): AiReview {
    return { turn: 'atn_1', topic: 'refund', due_at: '2026-12-06T15:12:00Z', stale: false, text: 'Claro, te devolvemos el dinero.', ...patch };
}

function event(kind: ChatEvent['kind'], data: ChatEvent['data']): ChatEvent {
    return { id: 1, kind, at: '2026-12-06T15:00:00Z', actor: { kind: 'ai', name: null }, data };
}

describe('cuándo vence la revisión', () => {
    it('cuenta los minutos hacia arriba y dice si ya venció', () => {
        expect(minutesLeft('2026-12-06T15:11:30Z', now)).toBe(12);
        expect(minutesLeft('2026-12-06T14:58:00Z', now)).toBe(-2);
        expect(minutesLeft(null, now)).toBeNull();
        expect(minutesLeft('no es una fecha', now)).toBeNull();
    });

    it('elige el texto: faltan minutos, falta menos de uno, ya venció o sin fecha', () => {
        expect(dueLabel('2026-12-06T15:12:00Z', now)).toEqual({ key: 'due', count: 12 });
        expect(dueLabel('2026-12-06T15:00:40Z', now)).toEqual({ key: 'dueSoon', count: 1 });
        expect(dueLabel('2026-12-06T14:59:00Z', now)).toEqual({ key: 'overdue', count: 0 });
        expect(dueLabel(undefined, now)).toEqual({ key: 'noDue', count: 0 });
    });
});

describe('el texto que preparó la IA', () => {
    it('usa el de la revisión y, si no llegó, el de la sugerencia del mismo turno', () => {
        expect(reviewText({ ai_review: review() })).toBe('Claro, te devolvemos el dinero.');
        const suggestion = { id: 'atn_1', text: 'Texto de la sugerencia', flagged: false };
        expect(reviewText({ ai_review: review({ text: null }), ai_suggestion: suggestion })).toBe('Texto de la sugerencia');
        expect(reviewText({ ai_review: review({ text: '  ' }), ai_suggestion: { ...suggestion, id: 'atn_2' } })).toBeNull();
        expect(reviewText({ ai_review: null, ai_suggestion: suggestion })).toBeNull();
    });

    it('la sugerencia del mismo turno no se muestra dos veces', () => {
        expect(isReviewSuggestion({ ai_review: review() }, { id: 'atn_1' })).toBe(true);
        expect(isReviewSuggestion({ ai_review: review() }, { id: 'atn_2' })).toBe(false);
        expect(isReviewSuggestion({ ai_review: null }, { id: 'atn_1' })).toBe(false);
        expect(isReviewSuggestion({ ai_review: review() }, null)).toBe(false);
    });
});

describe('el tema', () => {
    it('los de fábrica por su texto y los propios por su título o su clave', () => {
        expect(topicKey('legal')).toBe('legal');
        expect(topicKey('envios_exterior')).toBe('custom');
        expect(topicLabel({ topic: 'health' })).toEqual({ key: 'inbox.review.topics.health', name: '' });
        expect(topicLabel({ topic: 'garantias', topic_title: 'Garantías' })).toEqual({ key: 'inbox.review.topics.custom', name: 'Garantías' });
        expect(customTopicName({ topic: 'envios_exterior', topic_title: null })).toBe('envios exterior');
    });
});

describe('la línea de tiempo del chat', () => {
    it('una acción en palabras, según cómo terminó', () => {
        expect(actionEventLine(event('action', { name: 'Consultar mi envío', status: 'succeeded', kind: 'read' }))).toEqual({
            key: 'inbox.timeline.action_succeeded_read',
            values: { name: 'Consultar mi envío' },
        });
        expect(actionEventLine(event('action', { name: 'Crear garantía', status: 'failed', error: 'timeout' }))?.key).toBe('inbox.timeline.action_failed_timeout');
        expect(actionEventLine(event('action', { name: 'Crear garantía', status: 'failed', error: 'raro' }))?.key).toBe('inbox.timeline.action_failed_other');
        expect(actionEventLine(event('action', { name: 'Crear garantía', status: 'confirmed' }))?.key).toBe('inbox.timeline.action_confirmed');
        expect(actionEventLine(event('action', { name: 'Crear garantía', status: 'awaiting_confirmation' }))?.key).toBe('inbox.timeline.action_awaiting');
        expect(actionEventLine(event('action', { name: 'Crear garantía', status: 'succeeded' }))?.key).toBe('inbox.timeline.action_succeeded');
        // Las pruebas (simuladas) no se muestran en el chat.
        expect(actionEventLine(event('action', { name: 'Crear garantía', status: 'simulated' }))).toBeNull();
    });

    it('la revisión pedida, con el tema de fábrica o el propio', () => {
        expect(reviewEventLine(event('review_requested', { topic: 'refund' }))).toEqual({ key: 'inbox.timeline.review_refund', values: {} });
        expect(reviewEventLine(event('review_requested', { topic: 'garantias', title: 'Garantías' }))).toEqual({
            key: 'inbox.timeline.review_custom',
            values: { topic: 'Garantías' },
        });
    });

    it('eventLine las reconoce', () => {
        expect(eventLine(event('action', { name: 'Consultar mi envío', status: 'declined' }))?.key).toBe('inbox.timeline.action_declined');
        expect(eventLine(event('review_requested', { topic: 'legal' }))?.key).toBe('inbox.timeline.review_legal');
    });
});

describe('el filtro de la lista', () => {
    it('pide solo las que esperan aprobación con ai_review=1', () => {
        expect(listQuery({ ...DEFAULT_FILTERS, ai_review: true })).toContain('ai_review=1');
        expect(listQuery(DEFAULT_FILTERS)).not.toContain('ai_review');
    });
});
