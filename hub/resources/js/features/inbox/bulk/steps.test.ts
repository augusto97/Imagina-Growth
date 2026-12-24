import { beforeAll, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import type { QuickReply, ReplyDoes, ReplyStep, StepsResult } from '../types';
import { actionOnly, blankSteps, doesText, messageOnly, problemsText, sameSteps, stepsBody, stepsDraft, stepsText, undoStepsText, withoutStep, withStep } from './steps';

const does = (text: string, problem: string | null = null): ReplyDoes => ({ type: 'labels', text, problem });
const reply = (over: Partial<QuickReply> = {}): QuickReply => ({ id: 'qr_1', shortcut: 'demora', title: 'Demora', body: 'Tu pedido sale mañana.', attachment: null, location: null, steps: [], does: [], ...over });

const STEPS: ReplyStep[] = [
    { type: 'labels', add: ['Demorado'], remove: ['Nuevo'] },
    { type: 'stage', pipeline: 'lpl_1', stage: 'offer' },
    { type: 'assign', team: 'itm_1' },
    { type: 'snooze', preset: 'tomorrow_9' },
];

describe('«Y además» de una respuesta rápida', () => {
    it('se edita por partes y se guarda como lo pide el hub, en su orden', () => {
        const draft = stepsDraft(STEPS);
        expect(draft).toEqual({ add: ['Demorado'], remove: ['Nuevo'], stage: 'lpl_1:offer', assign: 'team:itm_1', snooze: 'tomorrow_9' });
        expect(stepsBody(draft)).toEqual(STEPS);
        expect(stepsBody({ close: '', assign: 'user:usr_2' })).toEqual([{ type: 'assign', user: 'usr_2' }, { type: 'close' }]);
        expect(stepsBody({ remove: ['Nuevo'] })).toEqual([{ type: 'labels', add: [], remove: ['Nuevo'] }]);
        expect(stepsBody({})).toEqual([]);
    });

    it('lo que se agregó y falta llenar no se guarda, y dice cuál es', () => {
        const draft = withStep(withStep(withStep({}, 'assign'), 'add'), 'snooze');
        expect(draft).toEqual({ add: [], assign: '', snooze: 'tomorrow_9' });
        expect(blankSteps(draft)).toEqual(['add', 'assign']);
        expect(stepsBody(draft)).toEqual([{ type: 'snooze', preset: 'tomorrow_9' }]);
        expect(blankSteps(stepsDraft(STEPS))).toEqual([]);
    });

    it('posponer y cerrar no van juntos: el que se agrega reemplaza al otro', () => {
        expect(withStep({ snooze: 'in_1h' }, 'close')).toEqual({ close: '' });
        expect(withStep({ close: 'sold', add: ['VIP'] }, 'snooze')).toEqual({ add: ['VIP'], snooze: 'tomorrow_9' });
        expect(withoutStep({ close: 'sold', add: ['VIP'] }, 'close')).toEqual({ add: ['VIP'] });
    });

    it('cerrar puede decir cómo terminó; si el negocio lo pide, hace falta elegirlo', () => {
        const sold: ReplyStep[] = [{ type: 'close', outcome: 'sold' }];
        expect(stepsDraft(sold)).toEqual({ close: 'sold' });
        expect(stepsBody(stepsDraft(sold))).toEqual(sold);
        expect(sameSteps({ close: '' }, sold)).toBe(false);
        expect(blankSteps({ close: '' })).toEqual([]);
        expect(blankSteps({ close: '' }, true)).toEqual(['close']);
        expect(blankSteps({ close: 'sold' }, true)).toEqual([]);
    });

    it('sabe si algo cambió, para no volver a mandar lo que nadie tocó', () => {
        expect(sameSteps(stepsDraft(STEPS), STEPS)).toBe(true);
        expect(sameSteps(withoutStep(stepsDraft(STEPS), 'assign'), STEPS)).toBe(false);
        expect(sameSteps({}, undefined)).toBe(true);
        expect(sameSteps(withStep({}, 'assign'), undefined)).toBe(true); // nada elegido todavía
    });

    it('la que no lleva mensaje se usa de una vez', () => {
        expect(actionOnly(reply({ body: ' ', steps: [{ type: 'close' }] }))).toBe(true);
        expect(actionOnly(reply({ body: '' }))).toBe(false); // no hace nada
        expect(actionOnly(reply({ steps: [{ type: 'close' }] }))).toBe(false);
        expect(actionOnly(reply({ body: '', steps: [{ type: 'close' }], attachment: { name: 'a.pdf', kind: 'document', size: 1 } }))).toBe(false);
        expect(actionOnly(reply({ body: '', steps: [{ type: 'close' }], location: { lat: 1, lng: 2 } }))).toBe(false);
    });

    it('a quien solo nombraron en el chat le quedan las que llevan mensaje, sin lo que además hacen', () => {
        const close = reply({ id: 'qr_2', body: '', steps: [{ type: 'close' }], does: [does('se cierra')] });
        const late = reply({ steps: STEPS, does: [does('etiqueta Demorado')] });
        expect(messageOnly([close, late])).toEqual([{ ...late, steps: [], does: [] }]);
        expect(messageOnly([])).toEqual([]);
    });

    it('dice lo que hace y, aparte, lo que ya no se puede', () => {
        const list = [does('etiqueta Demorado'), does('pasa a Laura', 'Laura ya no está en el equipo'), does('se cierra')];
        expect(doesText(list)).toBe('etiqueta Demorado · se cierra');
        expect(problemsText(list)).toBe('Laura ya no está en el equipo');
        expect(problemsText([does('a', 'El equipo Bodega ya no existe'), ...list])).toBe('El equipo Bodega ya no existe. Laura ya no está en el equipo');
        expect(problemsText([does('se cierra')])).toBeNull();
        expect(doesText(undefined)).toBe('');
    });
});

describe('lo que dice el aviso cuando los pasos corrieron', () => {
    beforeAll(async () => {
        await i18n.changeLanguage('es-CO');
    });
    const result = (over: Partial<StepsResult> = {}): StepsResult => ({ done: ['etiqueta Demorado', 'pasa a Logística'], missing: [], undo: 'x', gone: false, ...over });
    const text = (r: StepsResult | null, sent = true, name?: string) => stepsText(r, { t: i18n.t, sent, name });

    it('dice qué se hizo, lo que faltó y si el chat ya no está en su lista', () => {
        expect(text(result())).toEqual({ title: 'Listo', detail: 'Etiqueta Demorado · pasa a Logística', partial: false });
        expect(text(result({ gone: true }))).toEqual({ title: 'Listo', detail: 'Etiqueta Demorado · pasa a Logística. El chat ya no está en tu lista.', partial: false });
        const some = result({ missing: ['Ana no está en el embudo Ventas', 'Mateo ya no está en el equipo'] });
        const detail = 'Se hizo: etiqueta Demorado · pasa a Logística. No se pudo: Ana no está en el embudo Ventas. Mateo ya no está en el equipo.';
        expect(text(some)).toEqual({ title: 'Faltó algo', detail, partial: true });
        // Ya se abrió otro chat: dice de quién es.
        expect(text(result(), true, 'Ana Gómez')).toEqual({ title: 'Chat de Ana Gómez', detail: 'Listo: etiqueta Demorado · pasa a Logística', partial: false });
        expect(text(some, true, 'Ana Gómez')).toEqual({ title: 'Chat de Ana Gómez', detail, partial: true });
    });

    it('si no se pudo nada, dice que el mensaje sí salió, cuando llevaba uno', () => {
        const none = result({ done: [], missing: ['Mateo ya no está en el equipo'], undo: null });
        expect(text(none)).toEqual({ title: 'El mensaje salió, pero lo demás no se hizo', detail: 'Mateo ya no está en el equipo.', partial: true });
        expect(text(none, false)).toEqual({ title: 'No se hizo nada', detail: 'Mateo ya no está en el equipo.', partial: true });
        expect(text(none, true, 'Ana Gómez')).toEqual({ title: 'Chat de Ana Gómez', detail: 'El mensaje salió, pero lo demás no se hizo. Mateo ya no está en el equipo.', partial: true });
        // Borraron la respuesta, o le quitaron los pasos, mientras se escribía.
        expect(text(null)).toEqual({ title: 'El mensaje salió, pero lo demás no se hizo', detail: 'Esa respuesta rápida cambió mientras escribías.', partial: true });
    });

    it('«Deshacer» devuelve el chat, no el mensaje', () => {
        expect(undoStepsText({ undone: 1, kept: 0 }, { t: i18n.t, sent: true })).toEqual({ title: 'El chat volvió a como estaba', detail: 'El mensaje ya salió.' });
        expect(undoStepsText({ undone: 1, kept: 0 }, { t: i18n.t, sent: false })).toEqual({ title: 'El chat volvió a como estaba', detail: undefined });
        expect(undoStepsText({ undone: 0, kept: 1 }, { t: i18n.t, sent: true })).toEqual({ title: 'No se deshizo: alguien ya cambió este chat' });
    });
});
