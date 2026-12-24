import { describe, expect, it } from 'vitest';
import type { BookingDecision } from '@/features/agenda/types';
import type { ContactField } from '@/features/contacts/fields';
import {
    actionItems,
    actionQuery,
    blockKey,
    decisionLine,
    draftCost,
    draftProblems,
    fieldsFor,
    firstPick,
    longWhen,
    matchActions,
    moveQuestion,
    newQuestion,
    nextPick,
    payUntil,
    setDraft,
    setItems,
    shortName,
    slashEntries,
    suggestShortcut,
} from './chatActions';
import { eventLine } from './lib';
import type { ChatActions, ChatQuestionSet, ChatTask, QuickReply } from './types';

/* Las acciones del chat (0.79.0): qué sale en el menú y con `/`, qué dice cada servicio y cómo se arman las preguntas. */

const local = { charges: true, forms: false, task: null };
const reply = (shortcut: string, title = shortcut): QuickReply => ({ id: `qr_${shortcut}`, shortcut, title, body: 'Hola' });
const set = (shortcut: string, name: string, active = true): ChatQuestionSet => ({ id: `qs_${shortcut}`, shortcut, name, intro: null, outro: null, questions: [], active });
const NAMES: Record<string, string> = { booking: 'Agendar una cita', questions: 'Pedir datos', charge: 'Cobrar', package: 'Vender un paquete', access_link: 'Enviar su enlace para agendar', form: 'Formulario de WhatsApp', case: 'Abrir un caso' };
const label = (i: { key: string; set: { name: string } | null }) => i.set?.name ?? NAMES[i.key] ?? '';

describe('el menú de acciones', () => {
    it('sin la respuesta del hub salen las que se saben posibles, y con ella manda el hub', () => {
        expect(actionItems(undefined, local).map((i) => [i.key, i.command, i.available])).toEqual([
            ['booking', 'agendar', true],
            ['questions', 'pedir-datos', true],
            ['charge', 'cobrar', true],
            ['access_link', 'enlace-agenda', true],
            ['case', 'caso', true],
        ]);
        const data = { actions: [{ key: 'booking', available: false, reason: 'no_services' }] } as unknown as ChatActions;
        expect(actionItems(data, local)).toEqual([{ key: 'booking', command: 'agendar', available: false, reason: 'no_services', by: null, set: null }]);
    });

    it('«Vender un paquete» solo sale si el hub dice que hay alguno en venta', () => {
        const data = { actions: ['form', 'package', 'charge'].map((key) => ({ key, available: true, reason: null })) } as unknown as ChatActions;
        expect(actionItems(data, local).map((i) => `${i.key}:${i.command}`)).toEqual(['charge:cobrar', 'package:paquete', 'form:formulario']);
        expect(matchActions(actionItems(data, local), [], 'paq', label).map((i) => i.key)).toEqual(['package']);
    });

    it('«Cotizar» sale enseguida si se sabe con quién se habla (0.92.0) y, sin el plan, dice qué falta sin hablar de la agenda', () => {
        expect(actionItems(undefined, { ...local, quotes: true }).map((i) => `${i.key}:${i.command}`)).toEqual(['booking:agendar', 'questions:pedir-datos', 'charge:cobrar', 'quote:cotizar', 'access_link:enlace-agenda', 'case:caso']);
        const data = (reason: string | null) => ({ actions: [{ key: 'quote', available: reason === null, reason }] }) as unknown as ChatActions;
        expect(actionItems(data(null), { ...local, quotes: true }).map((i) => i.available)).toEqual([true]);
        // Quien no usa el embudo no la ve, aunque el hub la mande.
        expect(actionItems(data(null), local)).toEqual([]);
        const [item] = actionItems(data('plan'), { ...local, quotes: true });
        expect(blockKey(item as NonNullable<typeof item>)).toBe('chatActions.reasons.planQuotes');
        expect(blockKey({ key: 'access_link', reason: 'plan', by: null })).toBe('chatActions.reasons.plan');
    });

    it('con una acción en curso, agendar y pedir datos salen en gris con quién la inició, aunque la respuesta sea de antes', () => {
        const items = actionItems(undefined, { ...local, task: { status: 'running', started_by: 'Laura' } as ChatTask });
        expect(items.map((i) => [i.key, i.available])).toEqual([
            ['booking', false],
            ['questions', false],
            ['charge', true],
            ['access_link', true],
            ['case', true],
        ]);
        expect(blockKey(items[0] as (typeof items)[number])).toBe('chatActions.reasons.runningBy');
        expect(blockKey({ reason: 'running', by: null })).toBe('chatActions.reasons.running');
    });
});

describe('«/» en el editor', () => {
    const items = actionItems(undefined, local);
    const entries = (query: string, replies: QuickReply[], sets: ChatQuestionSet[] = []) => slashEntries(matchActions(items, setItems(sets, items), query, label), replies);

    it('las acciones solo salen al principio, no en medio de una frase', () => {
        expect(actionQuery('/')).toBe('');
        expect(actionQuery('/agen')).toBe('agen');
        expect(actionQuery('Hola /agen')).toBeNull();
        expect(actionQuery('/agendar mañana')).toBeNull();
        expect(actionQuery('hola')).toBeNull();
    });

    it('busca por el comando o el nombre, y los juegos de preguntas por su atajo', () => {
        const sets = setItems([set('datos-soporte', 'Datos para soporte'), set('datos-viejos', 'Datos viejos', false)], items);
        expect(matchActions(items, sets, '', label).map((i) => i.command)).toEqual(['agendar', 'pedir-datos', 'cobrar', 'enlace-agenda', 'caso']);
        expect(matchActions(items, sets, 'cita', label).map((i) => i.command)).toEqual(['agendar']);
        expect(matchActions(items, sets, 'datos', label).map((i) => i.command)).toEqual(['pedir-datos', 'datos-soporte']);
        expect(matchActions(items, sets, 'datos-s', label).map((i) => i.set?.id)).toEqual(['qs_datos-soporte']);
    });

    it('el atajo exacto del negocio gana; si no, la acción exacta o la primera que se puede', () => {
        const own = entries('agendar', [reply('agendar')]);
        expect(own[firstPick(own, 'agendar')]).toMatchObject({ type: 'reply', reply: { id: 'qr_agendar' } });
        expect(firstPick(entries('agen', [reply('agenda')]), 'agen')).toBe(0);
        expect(firstPick(entries('', [reply('hola')]), '')).toBe(0);
        const blocked = slashEntries(items.map((i) => ({ ...i, available: false })), []);
        expect(firstPick(blocked, '')).toBe(-1);
        expect(firstPick([], '')).toBe(-1);
    });

    it('las flechas saltan las que están en gris y dan la vuelta', () => {
        const list = slashEntries([items[0], items[1] && { ...items[1], available: false }, items[2]].filter((i) => i !== undefined), [reply('hola')]);
        expect(nextPick(list, 0, 1)).toBe(2);
        expect(nextPick(list, 3, 1)).toBe(0);
        expect(nextPick(list, 0, -1)).toBe(3);
        expect(nextPick(list, 2, -1)).toBe(0);
    });
});

describe('qué pasa con esta persona', () => {
    const decision = (patch: Partial<BookingDecision>): BookingDecision => ({ allowed: true, reason: null, payment: 'none', amount: null, currency: null, hold_minutes: 30, because: null, ...patch });

    it('dice si es gratis y por qué, cuánto paga antes o por qué no puede', () => {
        expect(decisionLine(decision({}), 'es-CO')).toBeNull();
        expect(decisionLine(decision({ payment: 'free', because: 'Plan de soporte' }), 'es-CO')).toEqual({ key: 'chatActions.service.freeBecause', values: { because: 'Plan de soporte' } });
        expect(decisionLine(decision({ payment: 'before', amount: '80000.00', currency: 'COP' }), 'es-CO')?.values.amount).toMatch(/80\.000/);
        // Con un anticipo (0.82.0), también lo que queda; si el servidor dice que no queda nada, como siempre.
        const part = decisionLine(decision({ payment: 'before', amount: '24000.00', total: '80000.00', balance: '56000.00', currency: 'COP' }), 'es-CO');
        expect(part?.key).toBe('chatActions.service.beforePart');
        expect(part?.values).toMatchObject({ amount: expect.stringMatching(/24\.000/) as string, balance: expect.stringMatching(/56\.000/) as string });
        expect(decisionLine(decision({ payment: 'before', amount: '80000.00', total: null, balance: '0.00', currency: 'COP' }), 'es-CO')?.key).toBe('chatActions.service.before');
        // Con su paquete (0.83.0) no paga: usa una sesión.
        const pack = { id: 'pku_1', name: '10 clases', left_text: 'Te quedan 4 de 10.', available: 4, bookable_until: null };
        expect(decisionLine(decision({ payment: 'package', package: pack }), 'es-CO')).toEqual({ key: 'chatActions.service.package', values: { name: '10 clases' } });
        expect(decisionLine(decision({ allowed: false, reason: 'max_reached' }), 'es-CO')?.key).toBe('chatActions.service.blocked.max_reached');
    });

    it('usa el primer nombre, y ninguno si es un número', () => {
        expect(shortName('Carlos Pérez')).toBe('Carlos');
        expect(shortName('+57 300 123')).toBeNull();
        expect(shortName('  ')).toBeNull();
        expect(shortName(null)).toBeNull();
    });

    it('la hora apartada y hasta cuándo se guarda, en la hora del negocio', () => {
        expect(longWhen('2027-01-07T20:00:00Z', 'es-CO', 'America/Bogota')).toMatch(/^jueves 7 de enero, 3:00\s?p\.\s?m\.$/);
        const hold = { pay_until: '2027-01-07T04:45:00Z' };
        expect(payUntil(hold, 'es-CO', 'America/Bogota', new Date('2027-01-07T04:10:00Z')).time).toMatch(/^11:45/);
        const later = payUntil(hold, 'es-CO', 'America/Bogota', new Date('2027-01-05T04:10:00Z'));
        expect(later.today).toBe(false);
        expect(later.time).toMatch(/^miércoles 6 de enero, 11:45/);
    });
});

describe('la historia del chat y la lista', () => {
    const event = (status: string, reason: string | undefined, name: string | null, data: Record<string, unknown> = {}) =>
        eventLine({ id: 1, kind: 'chat_task', at: '', actor: { kind: name ? 'user' : 'system', name }, data: { status, reason, ...data } });

    it('dice quién inició la acción y cómo terminó', () => {
        expect(event('running', undefined, 'Laura', { kind: 'booking', name: 'Soporte por horas' })).toEqual({ key: 'inbox.timeline.task.started.bookingOf', values: { name: 'Laura', what: 'Soporte por horas' } });
        expect(event('running', undefined, 'Laura', { kind: 'questions' })?.key).toBe('inbox.timeline.task.started.questions');
        expect(event('done', 'booked', null)?.key).toBe('inbox.timeline.task.ended.booked');
        expect(event('stopped', 'team_wrote', 'Laura')).toEqual({ key: 'inbox.timeline.task.ended.team_wrote', values: { name: 'Laura' } });
        expect(event('stopped', 'team_wrote', null)?.key).toBe('inbox.timeline.task.ended.team');
        expect(event('failed', 'algo_nuevo', null)?.key).toBe('inbox.timeline.task.ended.other');
    });
});

describe('los juegos de preguntas', () => {
    const field = (key: string, type: ContactField['type'], sensitive = false) => ({ id: key, key, label: key, type, options: null, sensitive, ai_fill: false, ai_hint: null }) as ContactField;

    it('cada respuesta se guarda en un campo del mismo tipo, nunca en uno delicado', () => {
        const fields = [field('sitio', 'text'), field('salud', 'text', true), field('talla', 'enum'), field('vip', 'bool')];
        expect(fieldsFor('text', fields).map((f) => f.key)).toEqual(['sitio']);
        expect(fieldsFor('choice', fields).map((f) => f.key)).toEqual(['talla']);
        expect(fieldsFor('yes_no', fields).map((f) => f.key)).toEqual(['vip']);
        expect(fieldsFor('email', fields)).toEqual([]);
    });

    it('propone el atajo con el nombre', () => {
        expect(suggestShortcut('Datos para soporte')).toBe('datos-para-soporte');
        expect(suggestShortcut('  ¿Qué página quieres? ')).toBe('que-pagina-quieres');
        expect(suggestShortcut('Datos para cotizar una página web nueva')).toHaveLength(32);
    });

    it('dice qué falta para guardar y cuántos mensajes usa', () => {
        expect(draftProblems(setDraft())).toEqual({ name: 'name', shortcut: 'shortcut', 'questions.0.text': 'text' });
        const draft = { ...setDraft(), name: 'Datos', shortcut: 'datos', intro: 'Hola', outro: 'Gracias', questions: ['a', 'b', 'c', 'd', 'e'].map((q) => newQuestion(q)) };
        expect(draftProblems(draft)).toEqual({});
        expect(draftCost(draft)).toBe(6);
        expect(draftCost({ ...draft, outro: ' ' })).toBe(5);
        expect(draftProblems({ ...draft, questions: [newQuestion('¿Cuál?', 'choice')] })).toEqual({ 'questions.0.options': 'options' });
        expect(draftProblems({ ...draft, questions: [], shortcut: 'con espacio' })).toEqual({ shortcut: 'shortcut', questions: 'questions' });
        expect(draftProblems({ ...draft, shortcut: 'agendar' })).toEqual({ shortcut: 'taken' });
        expect(moveQuestion(draft.questions, 0, 1).map((q) => q.text)).toEqual(['b', 'a', 'c', 'd', 'e']);
    });
});
