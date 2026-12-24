import { describe, expect, it } from 'vitest';
import { daysOf, moveStep, overLegal, settingsForm, settingsPatch, settingsProblems, stepRow } from './settings';
import { someSettings } from './cases.fixtures';

const { settings, limits } = someSettings();

describe('los ajustes de los casos', () => {
    it('sin tocar nada no hay nada que guardar, y solo viaja lo que cambió', () => {
        const form = settingsForm(settings);
        expect(settingsPatch(settings, form, limits.days)).toEqual({});
        form.kinds.claim.days = '8';
        form.kinds.suggestion.on = false;
        form.quiet = false;
        expect(settingsPatch(settings, form, limits.days)).toEqual({ kinds: { claim: { on: true, days: 8 }, suggestion: { on: false, days: 15 } }, quiet: false });
    });

    it('el responsable es uno solo: al elegir un equipo se quita la persona, y al revés', () => {
        const form = settingsForm(settings);
        expect(settingsPatch(settings, { ...form, who: 'itm_1' }, limits.days)).toEqual({ owner: null, team: 'itm_1' });
        expect(settingsPatch(settings, { ...form, who: 'usr_1' }, limits.days)).toEqual({ owner: 'usr_1', team: null });
        const taken = { ...settings, owner: { id: 'usr_1', name: 'Ana', here: false } };
        expect(settingsPatch(taken, settingsForm(taken), limits.days)).toEqual({});
        expect(settingsPatch(taken, { ...settingsForm(taken), who: '' }, limits.days)).toEqual({ owner: null, team: null });
    });

    it('un paso vacío no se guarda, y se puede dejar un tipo sin pasos', () => {
        const form = settingsForm(settings);
        form.steps.return.push(stepRow('  '));
        expect(settingsPatch(settings, form, limits.days)).toEqual({});
        form.steps.return.push(stepRow(' Avisarle que ya se pagó '));
        expect(settingsPatch(settings, form, limits.days)).toEqual({ steps: { return: ['Recibimos el producto', 'Lo revisamos', 'Avisarle que ya se pagó'] } });
        expect(settingsPatch(settings, { ...form, steps: { ...form.steps, return: [stepRow()], warranty: form.steps.warranty } }, limits.days)).toEqual({ steps: { return: [] } });
    });

    it('los pasos se mueven sin perder ninguno, y en los extremos no pasa nada', () => {
        const rows = ['a', 'b', 'c'].map(stepRow);
        const order = (r: typeof rows) => r.map((x) => x.label).join('');
        expect(order(moveStep(rows, 0, 1))).toBe('bac');
        expect(order(moveStep(rows, 2, -1))).toBe('acb');
        expect(order(moveStep(rows, 0, -1))).toBe('abc');
        expect(order(moveStep(rows, 2, 1))).toBe('abc');
        expect(moveStep(rows, 0, 1)[1]?.id).toBe(rows[0]?.id);
    });

    it('unos días que no sirven no se guardan callados, salvo que ese tipo esté apagado', () => {
        expect([daysOf('5', 60), daysOf(' 60 ', 60), daysOf('61', 60), daysOf('0', 60), daysOf('', 60), daysOf('2.5', 60)]).toEqual([5, 60, null, null, null, null]);
        const form = settingsForm(settings);
        form.kinds.claim.days = '';
        expect(settingsPatch(settings, form, limits.days)).toEqual({ kinds: { claim: { on: true, days: 15 } } });
        expect(settingsProblems(form, limits.days)).toEqual({ none: false, days: ['claim'] });
        form.kinds.claim.on = false;
        expect(settingsProblems(form, limits.days).days).toEqual([]);
        for (const kind of Object.values(form.kinds)) kind.on = false;
        expect(settingsProblems(form, limits.days).none).toBe(true);
    });

    it('avisa de los que quedaron con más días de los que da la ley, solo en los que reclaman', () => {
        const form = settingsForm(settings);
        expect(overLegal(form, { legal: 15, limits })).toEqual([]);
        form.kinds.warranty.days = '20';
        form.kinds.suggestion.days = '30';
        expect(overLegal(form, { legal: 15, limits })).toEqual(['warranty']);
        expect(overLegal(form, { legal: null, limits })).toEqual([]);
        form.kinds.warranty.on = false;
        expect(overLegal(form, { legal: 15, limits })).toEqual([]);
    });
});
