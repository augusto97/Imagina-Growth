import type { TFunction } from 'i18next';
import { type Decisions, isOn, planOf } from './model';
import type { ClientUnit, RolloutAction, RolloutClient } from './types';

/* Qué va a pasar en cada cliente, en palabras (0.94.0). Cambia con lo que se elige, antes de tocar nada. */

const ORDER: RolloutAction[] = ['update', 'merge', 'replace', 'add'];

/** Para seguir la frase: «Sin «Bienvenida»: no tiene WhatsApp conectado». */
export const low = (text: string): string => text.charAt(0).toLowerCase() + text.slice(1);

/** Lo que no depende de lo que se elija. */
function still(t: TFunction, u: ClientUnit): string {
    if (u.state === 'blocked') return u.why ?? '';
    if (u.state === 'lookalike') return t('agencyRollout.happens.lookalike', { name: u.maybe?.name || u.name });
    if (u.state === 'current') return t(u.changed ? 'agencyRollout.happens.currentChanged' : 'agencyRollout.happens.current');
    return t(`agencyRollout.happens.${u.state}`);
}

/** Con una sola pieza, una línea; con un kit, qué pasa con cada parte. */
export function happens(t: TFunction, c: RolloutClient, decisions: Decisions): string[] {
    const on = isOn(c, decisions);
    const plan = planOf(c, decisions);
    const [only] = c.units;
    if (c.units.length === 1 && only) {
        const choice = plan[0]?.choice;
        if (choice === undefined) return [still(t, only)];
        if (!on || choice === 'leave') return [t(only.state === 'missing' ? (only.deleted ? 'agencyRollout.happens.offDeleted' : 'agencyRollout.happens.offMissing') : 'agencyRollout.happens.off')];
        return [t(choice === 'merge' && only.own ? 'agencyRollout.happens.mergeOwn' : choice === 'add' && only.deleted ? 'agencyRollout.happens.addAgain' : `agencyRollout.happens.${choice}`)];
    }
    if (!on && plan.length > 0) {
        return [t(c.has ? 'agencyRollout.happens.off' : 'agencyRollout.happens.offMissing')];
    }
    // El kit completo está en lo mismo: se dice una vez, no pieza por pieza.
    if (only && c.units.every((u) => u.state === only.state && u.why === only.why && u.maybe === null)) {
        return [still(t, c.units.find((u) => u.changed) ?? only)];
    }
    const names = (units: ClientUnit[]): string => units.map((u) => u.name).join(', ');
    const lines = ORDER.flatMap((action) => {
        const list = plan.filter((p) => p.choice === action).map((p) => p.unit);
        return list.length > 0 ? [t(`agencyRollout.kit.${action}`, { names: names(list) })] : [];
    });
    // Lo que se queda por fuera se dice con el porqué: si no, parece que el kit llegó completo.
    for (const { unit, choice } of plan) {
        if (choice === 'leave' && unit.state === 'missing') lines.push(t(unit.deleted ? 'agencyRollout.kit.withoutDeleted' : unit.maybe ? 'agencyRollout.kit.withoutLike' : 'agencyRollout.kit.without', { name: unit.name }));
        else if (choice === 'leave') lines.push(t('agencyRollout.kit.leave', { name: unit.name }));
    }
    for (const unit of c.units) {
        if (unit.state === 'blocked') lines.push(t('agencyRollout.kit.blocked', { name: unit.name, why: low(unit.why ?? '') }));
        else if (unit.state === 'lookalike') lines.push(t('agencyRollout.kit.lookalike', { name: unit.maybe?.name || unit.name }));
        else if (unit.state !== 'current' && !plan.some((p) => p.unit === unit)) lines.push(t('agencyRollout.kit.other', { name: unit.name, what: low(still(t, unit)) }));
    }
    return lines.length > 0 ? lines : [t('agencyRollout.happens.current')];
}

/** El resumen de lo elegido: «5 se ponen al día · 2 suman lo nuevo». */
export function tallyText(t: TFunction, by: Record<RolloutAction, number>): string {
    return ORDER.filter((action) => by[action] > 0)
        .map((action) => t(`agencyRollout.tally.${action}`, { count: by[action] }))
        .join(' · ');
}
