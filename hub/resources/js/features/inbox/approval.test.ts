import { beforeEach, describe, expect, it } from 'vitest';
import { ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { approvalDraft, approvalError, approvalEventLine, changesOf, dropApproval, fieldText, keepApproval, useApprovalDrafts } from './approval';
import { eventLine } from './lib';
import type { ApprovalField, ChatEvent } from './types';

/* Lo que la IA pide permiso para hacer (0.90.0, docs/diseno/conexiones-abiertas.md §5). */

const field = (patch: Partial<ApprovalField>): ApprovalField => ({ key: 'x', label: 'X', type: 'string', value: '', text: '', editable: true, required: true, options: [], ...patch });

describe('qué se le cambia a lo que quiere hacer', () => {
    const fields = [
        field({ key: 'name', value: 'Ana Gómez' }),
        field({ key: 'people', type: 'integer', value: 4 }),
        field({ key: 'amount', type: 'money', value: '80000.00', currency: 'COP' }),
        field({ key: 'gift', type: 'boolean', value: false }),
        field({ key: 'system', value: 'Fijo', editable: false }),
    ];

    it('solo va lo que de verdad cambió', () => {
        expect(changesOf(fields, {})).toEqual({});
        // Escribir lo mismo de otra forma no es un cambio.
        expect(changesOf(fields, { name: 'Ana Gómez ', people: '4', amount: '80.000', gift: 'false' })).toEqual({});
        expect(changesOf(fields, { name: 'Ana G.', people: '6', amount: '60.000', gift: 'true' })).toEqual({ name: 'Ana G.', people: '6', amount: '60000', gift: 'true' });
    });

    it('lo que no se puede cambiar no viaja, ni lo que no es de esta acción', () => {
        expect(changesOf(fields, { system: 'Otro', otro: '1' })).toEqual({});
    });

    it('vaciar un dato es un cambio, y lo que no es un número va como se escribió para que el hub diga qué le pasa', () => {
        expect(changesOf(fields, { name: '', people: 'muchas' })).toEqual({ name: '', people: 'muchas' });
        // Un valor en negativo no se vuelve positivo por el camino.
        expect(changesOf(fields, { amount: '-5000' })).toEqual({ amount: '-5000' });
    });

    it('lo que va en cada campo antes de tocarlo', () => {
        expect(fieldText({ value: 'Ana' })).toBe('Ana');
        expect(fieldText({ value: 4 })).toBe('4');
        expect(fieldText({ value: false })).toBe('false');
        expect(fieldText({ value: null })).toBe('');
        expect(fieldText({ value: { a: 1 } })).toBe('');
    });
});

describe('por qué no se hizo', () => {
    it('lee el código y el dato; lo demás no es de esto', () => {
        expect(approvalError(new ApiError(422, 'http', 'x', {}, { error: 'invalid', field: 'people' }))).toEqual({ code: 'invalid', field: 'people' });
        expect(approvalError(new ApiError(409, 'http', 'x', {}, { error: 'wrote' }))).toEqual({ code: 'wrote', field: null });
        expect(approvalError(new ApiError(500, 'server', ''))).toBeNull();
        expect(approvalError(new Error('x'))).toBeNull();
    });
});

describe('lo que se está cambiando no se pierde', () => {
    beforeEach(() => useApprovalDrafts.setState({ drafts: {} }));

    it('cada petición guarda lo suyo y se borra al decidirla', () => {
        keepApproval('atq_1', { step: 'change', typed: { people: '6' } });
        keepApproval('atq_2', { step: 'deny', why: 'Ese día no abrimos' });
        const { drafts } = useApprovalDrafts.getState();
        expect(approvalDraft(drafts, 'atq_1')).toEqual({ step: 'change', typed: { people: '6' }, why: '' });
        expect(approvalDraft(drafts, 'atq_2').why).toBe('Ese día no abrimos');
        expect(approvalDraft(drafts, 'atq_9').step).toBe('look');
        dropApproval('atq_1');
        expect(Object.keys(useApprovalDrafts.getState().drafts)).toEqual(['atq_2']);
    });
});

describe('en la historia del chat', () => {
    const event = (kind: ChatEvent['kind'], data: ChatEvent['data'], actor: ChatEvent['actor'] = { kind: 'ai', name: null }): ChatEvent => ({ id: 1, kind, at: '2026-12-06T15:00:00Z', actor, data });
    const say = (e: ChatEvent, who = '') => {
        const { key, values } = approvalEventLine(e, who);
        return i18n.t(key, values);
    };
    const laura = { kind: 'user', id: 'usr_2', name: 'Laura' } as ChatEvent['actor'];
    const asked = { question: 'Reservar mesa: 4 personas', kind: 'approval' as const };

    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });

    it('qué quería, quién lo autorizó y qué le cambió', () => {
        expect(say(event('team_question', asked))).toBe('La IA pidió permiso: «Reservar mesa: 4 personas»');
        expect(say(event('team_answered', { ...asked, reply: 'Reservar mesa quedó hecho', decision: 'allowed' }, laura), 'Laura')).toBe('Laura lo autorizó: «Reservar mesa quedó hecho»');
        expect(say(event('team_answered', { ...asked, reply: 'Reservar mesa quedó hecho', decision: 'allowed', changes: 'Personas: antes «4», ahora «6»' }, laura), 'Laura')).toBe(
            'Laura lo autorizó con cambios (Personas: antes «4», ahora «6»): «Reservar mesa quedó hecho»',
        );
        expect(say(event('team_answered', { ...asked, reply: 'x', decision: 'unsure' }, laura), 'Laura')).toBe('Laura lo autorizó y no supimos si quedó hecho');
    });

    it('quién dijo que no, si nadie decidió y si ya no hizo falta', () => {
        expect(say(event('team_answered', { ...asked, reply: 'No: Ese día no abrimos', decision: 'denied', why: 'Ese día no abrimos' }, laura), 'Laura')).toBe('Laura dijo que no: «Ese día no abrimos»');
        expect(say(event('team_answered', { ...asked, reply: 'No', decision: 'denied' }, laura), 'Laura')).toBe('Laura dijo que no');
        expect(say(event('team_question_expired', asked))).toBe('Nadie decidió a tiempo y no se hizo: «Reservar mesa: 4 personas»');
        expect(say(event('team_question_withdrawn', asked))).toBe('La IA ya no necesita permiso: «Reservar mesa: 4 personas»');
        expect(say(event('team_question_withdrawn', asked, { kind: 'contact', name: null }))).toBe('El cliente ya no lo quiere: «Reservar mesa: 4 personas»');
    });

    it('sin saber quién fue o sin los textos, sigue diciendo qué pasó', () => {
        expect(say(event('team_answered', { kind: 'approval', decision: 'allowed' }))).toBe('Tu equipo lo autorizó');
        expect(say(event('team_answered', { kind: 'approval', decision: 'denied' }))).toBe('Tu equipo dijo que no');
        expect(say(event('team_question', { kind: 'approval' }))).toBe('La IA le pidió permiso a tu equipo para hacer algo');
        expect(say(event('team_question_expired', { kind: 'approval' }))).toBe('Nadie decidió a tiempo lo que pidió la IA y no se hizo');
    });

    it('la historia la usa: una pregunta sigue diciendo lo suyo y una acción que autorizó una persona no se cuenta dos veces', () => {
        const line = (e: ChatEvent) => {
            const l = eventLine(e);
            return l === null ? null : i18n.t(l.key, l.values);
        };
        expect(line(event('team_question', asked))).toBe('La IA pidió permiso: «Reservar mesa: 4 personas»');
        expect(line(event('team_question', { question: '¿Abren el domingo?' }))).toContain('¿Abren el domingo?');
        expect(line(event('team_question', { question: '¿Abren el domingo?' }))).not.toContain('permiso');
        expect(line(event('action', { name: 'Reservar mesa', status: 'succeeded' }, laura))).toBeNull();
        expect(line(event('action', { name: 'Reservar mesa', status: 'succeeded' }))).toContain('Reservar mesa');
    });
});
