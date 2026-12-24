import { dateTimeFormat } from '@/lib/intlCache';

/** El día de hoy en el negocio: «2027-01-04». */
export function today(timeZone: string, now: Date = new Date()): string {
    return dateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
}

/** Tantos días después: las fechas de una cotización son días del calendario, sin hora. */
export function addDays(day: string, days: number): string {
    const date = new Date(`${day}T12:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
}

/** «19 de enero», con el año solo si es otro. */
export function dayName(day: string, locale: string, now: Date = new Date()): string {
    const date = new Date(`${day}T12:00:00Z`);
    const other = date.getUTCFullYear() !== now.getUTCFullYear();
    return dateTimeFormat(locale, { day: 'numeric', month: 'long', timeZone: 'UTC', ...(other ? { year: 'numeric' as const } : {}) }).format(date);
}

/** Cuántos días faltan: 0 es hoy, 1 mañana y un negativo ya pasó. */
export function daysTo(day: string, timeZone: string, now: Date = new Date()): number {
    return Math.round((Date.parse(`${day}T12:00:00Z`) - Date.parse(`${today(timeZone, now)}T12:00:00Z`)) / 86_400_000);
}
