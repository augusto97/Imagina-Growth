import type { TFunction } from 'i18next';
import { formatMoney, formatNumber } from '@/lib/format';
import { businessValues, eventProps } from './eventProps';
import type { Filter, FlowOptions, Trigger } from './types';

export interface FilterTextContext {
    options: FlowOptions | undefined;
    currency: string;
    locale: string;
}

/** Una condición del comienzo en palabras (0.89.0): «Total del carrito desde $ 500.000», con el dato y el valor como se ven en los ajustes. */
export function filterText(t: TFunction, event: string | null, filter: Filter, { options, currency, locale }: FilterTextContext): string {
    const prop = eventProps(event).find((p) => p.prop === filter.prop);
    const label = t(`flows.eventProps.${filter.prop.replace(/\./g, '_')}`, { defaultValue: filter.prop });
    if (prop?.kind === 'yesno') {
        return t(filter.operator === 'neq' ? 'flowsHealth.filter.no' : 'flowsHealth.filter.yes', { label });
    }
    const say = (value: string | number): string => {
        if (prop?.kind === 'money') return formatMoney(value, currency, locale);
        if (prop?.kind === 'number') return formatNumber(Number(value), locale);
        const known = prop?.from ? businessValues(prop.from, options).find((v) => v.id === String(value))?.name : undefined;
        return known ?? (prop?.values?.includes(String(value)) ? t(`flows.eventValues.${prop.labels ?? prop.prop}.${value}`) : String(value));
    };
    const values = (Array.isArray(filter.value) ? filter.value : filter.value === null || filter.value === undefined ? [] : [filter.value]).map(say);
    return t(`flowsHealth.filter.${filter.operator}`, {
        label,
        value: new Intl.ListFormat(locale, { type: 'disjunction' }).format(values),
        defaultValue: `${label} ${t(`flows.operators.${filter.operator}`)} ${values.join(', ')}`,
    });
}

/** El evento que mira el comienzo: el suyo, o entrar y salir de un grupo. */
export function triggerEvent(trigger: Trigger): string | null {
    if (trigger.type === 'event') return trigger.event;
    return trigger.type === 'segment' ? `segment.${trigger.on === 'exited' ? 'exited' : 'entered'}` : null;
}

/** Las condiciones del comienzo que no se cumplieron, en palabras; las que ya no están (se cambiaron después de revisar) no salen. */
export function failingTexts(t: TFunction, trigger: Trigger, failing: readonly number[], ctx: FilterTextContext): string[] {
    const filters = 'filters' in trigger ? (trigger.filters ?? []) : [];
    return failing.flatMap((i) => (filters[i] ? [filterText(t, triggerEvent(trigger), filters[i], ctx)] : []));
}
