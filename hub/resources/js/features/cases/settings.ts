import { type CaseKind, CASE_KINDS, type CaseSettings, type CaseSettingsData } from './types';
import type { CaseSettingsPatch } from './api';

/*
 * Los ajustes de los casos como se editan (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.7): los días como se escriben, el responsable en un solo valor
 * (`usr_…`, `itm_…` o vacío: quien lo abre) y cada paso con su clave, para moverlo sin perder el cursor. Al guardar solo va lo que cambió.
 */

export type StepKind = keyof CaseSettings['steps'];
export const STEP_KINDS: readonly StepKind[] = ['return', 'warranty'];

/** Los que reclaman: los que la ley pide responder en un plazo y los que dejan de recibir promociones. */
export const UPSET_KINDS: readonly CaseKind[] = ['complaint', 'claim', 'return', 'warranty'];

export interface StepRow {
    id: number;
    label: string;
}

export interface SettingsForm {
    kinds: Record<CaseKind, { on: boolean; days: string }>;
    who: string;
    steps: Record<StepKind, StepRow[]>;
    quiet: boolean;
    menu: boolean;
}

let last = 0;
/** Un paso más en la lista. */
export const stepRow = (label = ''): StepRow => ({ id: ++last, label });

export function settingsForm(s: CaseSettings): SettingsForm {
    return {
        kinds: Object.fromEntries(CASE_KINDS.map((k) => [k, { on: s.kinds[k].on, days: String(s.kinds[k].days) }])) as SettingsForm['kinds'],
        who: s.owner?.id ?? s.team?.id ?? '',
        steps: { return: s.steps.return.map(stepRow), warranty: s.steps.warranty.map(stepRow) },
        quiet: s.quiet,
        menu: s.menu,
    };
}

/** Los días de un tipo, o null si lo escrito no sirve. */
export function daysOf(text: string, max: number): number | null {
    const days = Number(text.trim());
    return text.trim() !== '' && Number.isInteger(days) && days >= 1 && days <= max ? days : null;
}

/** Los pasos que quedan: un renglón vacío no es un paso. */
export const stepLabels = (rows: readonly StepRow[]): string[] => rows.map((r) => r.label.trim()).filter((label) => label !== '');

/** Lo que cambió, como lo recibe el hub. Vacío: no hay nada que guardar. Unos días que no sirven cuentan como cambio: hay que corregirlos. */
export function settingsPatch(s: CaseSettings, form: SettingsForm, max: number): CaseSettingsPatch {
    const patch: CaseSettingsPatch = {};
    const kinds: NonNullable<CaseSettingsPatch['kinds']> = {};
    for (const kind of CASE_KINDS) {
        const days = daysOf(form.kinds[kind].days, max);
        if (form.kinds[kind].on !== s.kinds[kind].on || days !== s.kinds[kind].days) kinds[kind] = { on: form.kinds[kind].on, days: days ?? s.kinds[kind].days };
    }
    if (Object.keys(kinds).length > 0) patch.kinds = kinds;
    if (form.who !== (s.owner?.id ?? s.team?.id ?? '')) {
        patch.owner = form.who.startsWith('usr_') ? form.who : null;
        patch.team = form.who.startsWith('itm_') ? form.who : null;
    }
    const steps: NonNullable<CaseSettingsPatch['steps']> = {};
    for (const kind of STEP_KINDS) {
        const labels = stepLabels(form.steps[kind]);
        if (JSON.stringify(labels) !== JSON.stringify(s.steps[kind])) steps[kind] = labels;
    }
    if (Object.keys(steps).length > 0) patch.steps = steps;
    if (form.quiet !== s.quiet) patch.quiet = form.quiet;
    if (form.menu !== s.menu) patch.menu = form.menu;
    return patch;
}

/** Lo que hay que corregir antes de guardar: ninguno prendido, o unos días que no son un número de la lista. */
export function settingsProblems(form: SettingsForm, max: number): { none: boolean; days: CaseKind[] } {
    return {
        none: !CASE_KINDS.some((k) => form.kinds[k].on),
        // Los días de uno apagado no se ven: no pueden impedir guardar lo demás.
        days: CASE_KINDS.filter((k) => form.kinds[k].on && daysOf(form.kinds[k].days, max) === null),
    };
}

/** Los que quedaron con más días de los que da la ley para responder un reclamo. */
export function overLegal(form: SettingsForm, { legal, limits }: Pick<CaseSettingsData, 'legal' | 'limits'>): CaseKind[] {
    return legal === null ? [] : UPSET_KINDS.filter((k) => form.kinds[k].on && (daysOf(form.kinds[k].days, limits.days) ?? 0) > legal);
}

export function moveStep(rows: readonly StepRow[], index: number, delta: -1 | 1): StepRow[] {
    const to = index + delta;
    const out = [...rows];
    const [row] = out.splice(index, 1);
    if (row === undefined || to < 0 || to > out.length) return [...rows];
    out.splice(to, 0, row);
    return out;
}
