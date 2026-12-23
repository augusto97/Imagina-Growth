/** Lo que responde el hub (`GivesDiscount`): el cupón que ya da (`to`: dónde se cambia) o el recomendado (`editable`). */
export interface Discount {
    /** null si no es un porcentaje: un valor fijo, el envío gratis o los premios de la ruleta. */
    percent: number | null;
    /** «un cupón del 10 %», ya en palabras. */
    label: string;
    /** 0 si cada premio tiene el suyo. */
    expires_in_days: number;
    /** false si sin el cupón no queda ningún mensaje por enviar. */
    removable: boolean;
    editable: boolean;
    to: string | null;
}
