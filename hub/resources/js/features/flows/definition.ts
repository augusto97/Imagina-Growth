import { type Group, isGroup } from '@/features/segments/types';

/**
 * Las condiciones con todo lo que el editor y las frases esperan (0.84.0). Una condición de evento puede venir sin filtros ni
 * medida (la biblioteca, el copiloto o la API): para el servidor vale «sin filtros» y «cuántas veces», y aquí también.
 */
export function completeGroup(group: Group): Group {
    return {
        ...group,
        conditions: group.conditions.map((c) => {
            if (isGroup(c)) return completeGroup(c);
            if (c.type !== 'event') return c;
            const raw = c as Partial<typeof c>;
            return { ...c, filters: raw.filters ?? [], measure: raw.measure ?? 'events' };
        }),
    };
}
