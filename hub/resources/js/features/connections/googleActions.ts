/**
 * Qué acción de conversión de Google Ads sirve para cada evento (0.69.8). La Data Manager API rechaza una de otro tipo
 * (INVALID_CONVERSION_ACTION_TYPE): lo que pasa en el sitio va a una acción «Sitio web» (`WEBPAGE`), y el lead calificado y
 * el ganado, que se suben después, a una de «Importar» → clics (`UPLOAD_CLICKS`).
 * https://developers.google.com/data-manager/api/devguides/events
 */
export type GoogleActionSlot = 'purchase' | 'lead' | 'lead_qualified' | 'lead_won' | 'contact';

export type GoogleAction = { id: string; name: string; category: string | null; type?: string | null };

export const ACTION_TYPES: Record<GoogleActionSlot, readonly string[]> = {
    purchase: ['WEBPAGE'],
    lead: ['WEBPAGE'],
    contact: ['WEBPAGE'],
    lead_qualified: ['UPLOAD_CLICKS'],
    lead_won: ['UPLOAD_CLICKS'],
};

/**
 * Las acciones que se ofrecen para un evento: solo las del tipo que sirve. Si Google no dio el tipo, todas (no se
 * esconde lo que no se sabe); si ninguna es del tipo, `missing` para decir cuál crear.
 */
export function actionsFor(slot: GoogleActionSlot, actions: GoogleAction[]): { options: GoogleAction[]; missing: boolean } {
    if (actions.length === 0 || actions.every((a) => !a.type)) {
        return { options: actions, missing: false };
    }
    const fits = actions.filter((a) => !a.type || ACTION_TYPES[slot].includes(a.type));
    return { options: fits, missing: fits.length === 0 };
}
