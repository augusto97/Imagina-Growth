import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { listQuery } from './api';
import { narrowed } from './calm';
import { DEFAULT_FILTERS } from './ConversationListPane';
import { alertFor, eventLine } from './lib';
import { answerDraft, dropAnswer, keepAnswer, lostAnswers, type QuestionDrafts, questionsOf, useQuestionDrafts, waitText } from './teamQuestion';
import type { AiQuestion, ChatEvent } from './types';

/* La IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): la lógica de la tarjeta, la lista y la historia. */

const T = i18n.getFixedT('es-CO');
const NOW = new Date('2026-12-22T15:00:00Z'); // martes, 10:00 a. m. en Bogotá

function question(patch: Partial<AiQuestion> = {}): AiQuestion {
    return {
        id: 'atq_1', state: 'asks', question: '¿Hacen domicilios a Chía los domingos?', context: null, options: [], remember: true,
        asked_at: NOW.toISOString(), due_at: null, answer: null, answered_by: null, reason: null, ...patch,
    };
}

const event = (patch: Partial<ChatEvent>): ChatEvent => ({ id: 1, kind: 'team_question', at: NOW.toISOString(), actor: { kind: 'ai', name: null }, data: {}, ...patch });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useQuestionDrafts.setState({ drafts: {} });
});

describe('hasta cuándo espera', () => {
    const until = (due: string | null) => waitText(due, 'es-CO', 'America/Bogota', NOW, T).replace(/\u00a0/g, ' ');

    it('con poco tiempo dice los minutos; con más, la hora y el día', () => {
        expect(until('2026-12-22T15:12:00Z')).toBe('espera 12 min más');
        expect(until('2026-12-22T15:00:40Z')).toBe('espera un minuto más');
        expect(until('2026-12-22T20:40:00Z')).toBe('espera hasta las 3:40 p. m.');
        expect(until('2026-12-22T18:15:00Z')).toBe('espera hasta la 1:15 p. m.');
        expect(until('2026-12-23T13:15:00Z')).toBe('espera hasta mañana a las 8:15 a. m.');
        expect(until('2026-12-28T13:15:00Z')).toBe('espera hasta el lun, 28 de dic a las 8:15 a. m.');
    });

    it('si ya pasó lo dice, y sin fecha no dice nada', () => {
        expect(until('2026-12-22T14:59:00Z')).toBe('ya se le acabó el tiempo');
        expect(until(null)).toBe('');
    });
});

describe('lo que pide el chat', () => {
    it('separa lo que espera respuesta, lo que la IA está diciendo y lo que falta enviar', () => {
        const all = questionsOf({ ai_questions: [question(), question({ id: 'atq_2', state: 'telling' }), question({ id: 'atq_3', state: 'ready' }), question({ id: 'atq_4' })] });
        expect(all.asks.map((q) => q.id)).toEqual(['atq_1', 'atq_4']);
        expect(all.telling.map((q) => q.id)).toEqual(['atq_2']);
        expect(all.ready.map((q) => q.id)).toEqual(['atq_3']);
        expect(questionsOf({}).asks).toEqual([]);
    });
});

describe('lo que se estaba escribiendo', () => {
    const drafts = (): QuestionDrafts => useQuestionDrafts.getState().drafts;

    it('se guarda por pregunta mientras está abierta la app y vacío no ocupa', () => {
        keepAnswer('cnv_1', question(), { text: 'Sí, hasta las 12' });
        expect(answerDraft(drafts(), question())).toMatchObject({ text: 'Sí, hasta las 12', remember: true });
        keepAnswer('cnv_1', question(), { remember: false });
        expect(answerDraft(drafts(), question())).toMatchObject({ text: 'Sí, hasta las 12', remember: false });
        keepAnswer('cnv_1', question(), { text: '' });
        // La casilla que tocó se respeta aunque borre lo escrito.
        expect(answerDraft(drafts(), question())).toMatchObject({ text: '', remember: false });
        dropAnswer('atq_1');
        expect(answerDraft(drafts(), question())).toMatchObject({ text: '', remember: true });
    });

    it('si la pregunta se va antes de contestar, lo escrito queda a la mano; lo que ya se mandó, no', () => {
        keepAnswer('cnv_1', question(), { text: 'Sí, hasta las 12' });
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [question()] })).toEqual([]);
        expect(lostAnswers(drafts(), { id: 'cnv_2', ai_questions: [] })).toEqual([]);
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [] })).toEqual([{ id: 'atq_1', question: '¿Hacen domicilios a Chía los domingos?', text: 'Sí, hasta las 12', by: null, said: null }]);

        // Otra persona contestó primero: se dice quién y qué.
        const answered = question({ state: 'telling', answer: 'No, los domingos no', answered_by: 'Laura' });
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [answered] })).toEqual([
            { id: 'atq_1', question: '¿Hacen domicilios a Chía los domingos?', text: 'Sí, hasta las 12', by: 'Laura', said: 'No, los domingos no' },
        ]);

        // La IA ya se la dijo al cliente y la pregunta salió del chat: lo que pasó queda en la historia.
        const events = [event({ id: 7, kind: 'team_answered', actor: { kind: 'user', name: 'Laura' }, data: { question: '¿Hacen domicilios a Chía los domingos?', reply: 'No, los domingos no' } })];
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [], events })).toMatchObject([{ by: 'Laura', said: 'No, los domingos no' }]);
        keepAnswer('cnv_1', question(), { text: 'No, los domingos no' });
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [], events })).toEqual([]);
        keepAnswer('cnv_1', question(), { text: 'Sí, hasta las 12' });

        // Era su propia respuesta: llegó aunque la confirmación se perdió.
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [question({ state: 'telling', answer: 'Sí, hasta las 12' })] })).toEqual([]);

        // Va saliendo: no parpadea mientras el servidor confirma.
        keepAnswer('cnv_1', question(), { sending: true });
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [] })).toEqual([]);
        keepAnswer('cnv_1', question(), { sending: false, text: '   ' });
        expect(lostAnswers(drafts(), { id: 'cnv_1', ai_questions: [] })).toEqual([]);
    });
});

describe('la lista y los avisos', () => {
    it('«Te preguntan» filtra en el hub y cuenta como un filtro puesto', () => {
        expect(listQuery({ ...DEFAULT_FILTERS, ai_question: true })).toContain('ai_question=1');
        expect(listQuery(DEFAULT_FILTERS)).not.toContain('ai_question');
        expect(narrowed({ ...DEFAULT_FILTERS, ai_question: true })).toBe(true);
    });

    it('una pregunta avisa a quien le toca, con la app abierta, como un traspaso', () => {
        const e = { conversation: 'cnv_1', reason: 'question', assignee: 'usr_1' };
        expect(alertFor(e, 'usr_1', false, null)).toBe('question');
        expect(alertFor(e, 'usr_2', true, null)).toBeNull();
        expect(alertFor(e, 'usr_1', false, 'cnv_1')).toBeNull();
        expect(alertFor({ ...e, assignee: null, team: 'itm_1' }, 'usr_2', false, null, ['itm_1'])).toBe('question');
        // Contestarla o cerrarla cambia la lista, pero no avisa.
        expect(alertFor({ ...e, reason: 'question_done' }, 'usr_1', false, null)).toBeNull();
    });
});

describe('la historia del chat', () => {
    const line = (patch: Partial<ChatEvent>) => {
        const l = eventLine(event(patch));
        return l === null ? null : T(l.key, l.values);
    };

    it('dice qué preguntó, quién contestó y qué, y si nadie lo hizo', () => {
        expect(line({ data: { question: '¿Hacen domicilios a Chía?' } })).toBe('La IA le preguntó a tu equipo: «¿Hacen domicilios a Chía?»');
        expect(line({ kind: 'team_answered', actor: { kind: 'user', name: 'Laura' }, data: { question: '¿Hacen domicilios a Chía?', reply: 'Sí, hasta las 12' } })).toBe('Laura le contestó a la IA: «Sí, hasta las 12»');
        expect(line({ kind: 'team_question_expired', actor: { kind: 'system', name: null }, data: { question: '¿Hacen domicilios a Chía?' } })).toBe('Nadie contestó a tiempo lo que preguntó la IA: «¿Hacen domicilios a Chía?»');
        // Si ya se borró por antigua, la historia sigue diciendo lo que pasó.
        expect(line({ data: {} })).toBe('La IA le preguntó algo a tu equipo');
        expect(line({ kind: 'team_answered', actor: { kind: 'user', name: 'Laura' }, data: {} })).toBe('Laura le contestó a la IA');
        expect(line({ kind: 'team_answered', actor: { kind: 'user', name: null }, data: { reply: 'Sí' } })).toBe('Tu equipo le contestó a la IA: «Sí»');
        expect(line({ kind: 'team_question_expired', actor: { kind: 'system', name: null }, data: {} })).toBe('Nadie contestó a tiempo lo que preguntó la IA');
    });

    it('dice de qué pedido quedó de avisar la IA', () => {
        expect(line({ kind: 'order_check', data: { number: '10683', waiting_for: 'shipment' } })).toBe('La IA quedó de avisarle cuando salga el pedido 10683');
        expect(line({ kind: 'order_check', data: { number: '10683', waiting_for: 'payment' } })).toBe('La IA quedó de avisarle cuando entre el pago del pedido 10683');
        expect(line({ kind: 'order_check', data: { number: '10683', waiting_for: 'status' } })).toBe('La IA quedó de avisarle si cambia algo del pedido 10683');
        expect(line({ kind: 'order_check', data: {} })).toBeNull();
    });
});
