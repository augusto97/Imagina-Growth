/* «Hoy» de la tienda (0.27.0, K4): las listas, con las mismas claves que `OneByOneSource::STORE_KEYS` del hub. */

export const STORE_LISTS = ['next_purchase', 'vip_risk'] as const;

export type StoreList = (typeof STORE_LISTS)[number];

/** La lista de `?lista=`; una que no existe, la primera. */
export function storeList(value: string | null): StoreList {
    return (STORE_LISTS as readonly string[]).includes(value ?? '') ? (value as StoreList) : 'next_purchase';
}

/**
 * La lista que se abre sin `?lista=` (0.81.0): la primera que tenga a alguien, para no abrir una vacía cuando la otra tiene
 * gente. Null mientras no se sepa.
 */
export function firstWithPeople(totals: Record<StoreList, number | undefined>): StoreList | null {
    for (const key of STORE_LISTS) {
        const total = totals[key];
        if (total === undefined) {
            return null;
        }
        if (total > 0) {
            return key;
        }
    }
    return STORE_LISTS[0];
}
