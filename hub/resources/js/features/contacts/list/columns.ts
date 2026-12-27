import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import type { Business } from '../business';

/*
 * Columnas de la lista de personas (0.61.0, a lo Attio): cada quien elige cuáles ver y se recuerda en este navegador
 * (solo la preferencia, nunca datos de clientes). Una tienda y un negocio de servicios tienen columnas distintas, así
 * que se guarda una elección por modo. Lógica pura probada en columns.test.ts.
 */

export type ColumnKey =
    | 'group'
    | 'orders'
    | 'revenue'
    | 'lastOrder'
    | 'lead'
    | 'temperature'
    | 'value'
    | 'nextAppointment'
    | 'lastMessage'
    | 'lastSeen'
    | 'channels'
    | 'tags'
    | 'city';

export type ColumnMode = 'store' | 'services';

export function columnMode(business: Pick<Business, 'servicesOnly'>): ColumnMode {
    return business.servicesOnly ? 'services' : 'store';
}

/** Las columnas que se pueden elegir, en el orden en que se muestran. */
export function availableColumns(business: Pick<Business, 'servicesOnly' | 'services' | 'byChat'>): ColumnKey[] {
    if (business.servicesOnly) {
        return ['lead', 'temperature', 'value', ...(business.byChat ? [] : (['nextAppointment'] as ColumnKey[])), 'lastMessage', 'lastSeen', 'channels', 'tags', 'city'];
    }
    return ['group', 'orders', 'revenue', 'lastOrder', ...(business.services ? (['lead'] as ColumnKey[]) : []), 'lastMessage', 'lastSeen', 'channels', 'tags', 'city'];
}

/** Las de fábrica: las que estaban antes de poder elegir (sin «Última visita» ni «Etiquetas»). */
export function defaultColumns(business: Pick<Business, 'servicesOnly' | 'services' | 'byChat'>): ColumnKey[] {
    return availableColumns(business).filter((key) => key !== 'lastSeen' && key !== 'tags');
}

/** Lo guardado, limpio: solo columnas que existen para el negocio y en su orden; sin nada válido, las de fábrica. */
export function visibleColumns(business: Pick<Business, 'servicesOnly' | 'services' | 'byChat'>, saved: readonly string[] | null | undefined): ColumnKey[] {
    if (!saved) {
        return defaultColumns(business);
    }
    const shown = availableColumns(business).filter((key) => saved.includes(key));
    return shown.length > 0 ? shown : defaultColumns(business);
}

/** Prende o apaga una columna; la última que queda no se apaga (la tabla nunca queda solo con el nombre). */
export function toggleColumn(business: Pick<Business, 'servicesOnly' | 'services' | 'byChat'>, current: readonly ColumnKey[], key: ColumnKey): ColumnKey[] {
    if (current.includes(key)) {
        return current.length > 1 ? current.filter((k) => k !== key) : [...current];
    }
    return availableColumns(business).filter((k) => k === key || current.includes(k));
}

interface ColumnsState {
    store: ColumnKey[] | null;
    services: ColumnKey[] | null;
    set: (mode: ColumnMode, columns: ColumnKey[] | null) => void;
}

export const useContactColumns = create<ColumnsState>()(
    persist(
        (set) => ({
            store: null,
            services: null,
            set: (mode, columns) => set(mode === 'store' ? { store: columns } : { services: columns }),
        }),
        { name: 'igr-contact-columns', version: 1, partialize: (s) => ({ store: s.store, services: s.services }) },
    ),
);
