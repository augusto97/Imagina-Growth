import type { GalleryEntry } from './types';

/** ¿Es el WhatsApp de una fecha comercial grande (`wa_date_navidad`, 0.85.0)? */
const isDate = (e: Pick<GalleryEntry, 'key'>) => e.key.startsWith('wa_date_');

/** Para ordenar la galería: los quince de fechas especiales van al final, para no tapar a los demás. */
export const datesLast = (a: GalleryEntry, b: GalleryEntry) => Number(isDate(a)) - Number(isDate(b));
