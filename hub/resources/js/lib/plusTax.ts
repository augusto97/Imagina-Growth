import i18n from 'i18next';

/**
 * El precio con «+ IVA» al final si lleva IVA (0.98.0, como `Support\\Money\\PlusTax` del hub). Es solo lo que se lee: se cobra el
 * precio que puso el negocio, sin sumarle nada. Un precio en cero o sin escribir no lo lleva.
 */
export function plusTax(price: string, marked: boolean | null | undefined, amount: string | number | null | undefined = 1): string {
    return marked === true && Number(amount ?? 0) > 0 ? `${price} ${i18n.t('ui.plusTax')}` : price;
}
