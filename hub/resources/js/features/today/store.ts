/* «Hoy» de la tienda (0.27.0, K4): las listas, con las mismas claves que `OneByOneSource::STORE_KEYS` del hub. */

export const STORE_LISTS = ['next_purchase', 'vip_risk'] as const;

export type StoreList = (typeof STORE_LISTS)[number];

/** La lista de `?lista=`; una que no existe, la primera. */
export function storeList(value: string | null): StoreList {
    return (STORE_LISTS as readonly string[]).includes(value ?? '') ? (value as StoreList) : 'next_purchase';
}
