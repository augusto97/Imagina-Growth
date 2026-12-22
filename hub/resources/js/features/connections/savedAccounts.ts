import type { Destination } from '../measurement/api';
import type { Connection, MeasurementChoice } from './api';

/** Lo que ya usa Medición con una conexión (0.80.0): los IDs públicos de su destino; los secretos no hacen falta. */
export type SavedAccounts = Partial<Record<string, string | null>>;

/** El mismo destino que actualiza el hub (UseConnectionForMeasurement): el de la conexión y, si no, el primero de la plataforma. */
export function savedAccounts(destinations: Destination[] | undefined, connection: Pick<Connection, 'id' | 'provider'>): SavedAccounts {
    const same = (destinations ?? []).filter((d) => d.platform === connection.provider);
    return (same.find((d) => d.connection?.id === connection.id) ?? same[0])?.credentials ?? {};
}

/** «123-456-7890» y «act_998877» como los devuelve cada plataforma en sus listas: solo números. */
export const digits = (id: string | null | undefined): string => (id ?? '').replace(/\D/g, '');

interface Choice {
    value: string;
    label: string;
}

/** Lo elegido sigue en la lista aunque la conexión ya no lo muestre: abrir y guardar no lo cambia sin querer. */
export function withSaved(options: Choice[], value: string, label: (id: string) => string): Choice[] {
    return value === '' || options.some((o) => o.value === value) ? options : [...options, { value, label: label(value) }];
}

/**
 * Lo que se manda al guardar: null quita la cuenta («No usar»). Si no se supo qué había guardado, lo vacío no se manda:
 * nada se quita sin que la persona lo haya visto.
 */
export function choiceBody(choice: MeasurementChoice, known: boolean): MeasurementChoice {
    return known ? choice : Object.fromEntries(Object.entries(choice).filter(([, value]) => value !== null));
}
