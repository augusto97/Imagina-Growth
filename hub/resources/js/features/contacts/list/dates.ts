import { parseApiDate } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';

/**
 * Fecha y hora corta para una columna de la lista («19 dic, 10:15 a. m.»): sin el año si es el de hoy en la zona del
 * negocio, con el año si no. La larga («19 de dic de 2026, 10:15 a. m.») partía la fila en dos.
 */
export function shortDateTime(iso: string | null | undefined, locale = 'es-CO', timeZone?: string, now: Date = new Date()): string {
    if (!iso) return '—';
    const date = parseApiDate(iso);
    if (Number.isNaN(date.getTime())) return '—';
    const year = (d: Date) => new Intl.DateTimeFormat('en-US', { year: 'numeric', timeZone }).format(d);
    const sameYear = year(date) === year(now);
    return dateTimeFormat(locale, { day: 'numeric', month: 'short', ...(sameYear ? {} : { year: 'numeric' }), hour: 'numeric', minute: '2-digit', timeZone }).format(date);
}
