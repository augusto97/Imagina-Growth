import type { MomentKey } from './types';

/*
 * Qué clase de fecha es cada momento del calendario comercial (0.61.0): las de ofertas (Hot Sale, Buen Fin, Black
 * Friday…), las celebraciones (Día de la Madre, Amor y Amistad…), las temporadas (vacaciones, regreso a clases) y las
 * fechas de negocio (primas, declaraciones). Cada clase con su color y su ícono, para leer el calendario de un vistazo.
 */

export type MomentKind = 'sale' | 'celebration' | 'season' | 'money';

const KIND: Record<MomentKey, MomentKind> = {
    hot_sale: 'sale',
    buen_fin: 'sale',
    black_friday: 'sale',
    cyberlunes: 'sale',
    ano_nuevo: 'celebration',
    san_valentin: 'celebration',
    dia_nino_co: 'celebration',
    dia_nino_mx: 'celebration',
    dia_nino_ve: 'celebration',
    dia_madre: 'celebration',
    dia_madre_mx: 'celebration',
    dia_padre: 'celebration',
    amor_amistad: 'celebration',
    halloween: 'celebration',
    navidad: 'celebration',
    inscripciones_enero: 'season',
    regreso_clases_a: 'season',
    semana_santa: 'season',
    vacaciones_mitad_ano_co: 'season',
    vacaciones_verano_mx: 'season',
    vacaciones_escolares_ve: 'season',
    regreso_clases_mx: 'season',
    regreso_clases_ve: 'season',
    vacaciones_fin_ano: 'season',
    prima_junio: 'money',
    prima_diciembre: 'money',
    declaracion_renta_co: 'money',
    declaracion_anual_mx: 'money',
    declaracion_islr_ve: 'money',
    cierre_ano_b2b: 'money',
};

export const MOMENT_KINDS: readonly MomentKind[] = ['sale', 'celebration', 'season', 'money'];

/** La clase de un momento; uno nuevo que la app aún no conoce cuenta como celebración. */
export function momentKind(key: string): MomentKind {
    return Object.hasOwn(KIND, key) ? KIND[key as MomentKey] : 'celebration';
}

/** Los colores de cada clase (fondo suave y punto, en la vista por mes), con las mismas fichas del sistema de diseño. */
export const KIND_STYLE: Record<MomentKind, { soft: string; dot: string; days: string }> = {
    sale: { soft: 'igr:bg-warning-soft', dot: 'igr:bg-warning-icon', days: 'igr:bg-warning-soft/40' },
    celebration: { soft: 'igr:bg-rose-500/10', dot: 'igr:bg-rose-500', days: 'igr:bg-rose-500/5' },
    season: { soft: 'igr:bg-info-soft', dot: 'igr:bg-info-icon', days: 'igr:bg-info-soft/40' },
    money: { soft: 'igr:bg-success-soft', dot: 'igr:bg-success-icon', days: 'igr:bg-success-soft/40' },
};

/** El día y el mes de una fecha Y-m-d para la ficha de la fecha: { day: '25', month: 'dic', weekday: 'vie' }. */
export function dateParts(ymd: string, locale: string): { day: string; month: string; weekday: string } {
    const [y, m, d] = ymd.split('-').map(Number);
    const date = new Date(Date.UTC(y ?? 2026, (m ?? 1) - 1, d ?? 1, 12));
    const part = (opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(locale, { ...opts, timeZone: 'UTC' }).format(date).replace('.', '');
    return { day: String(d ?? 1), month: part({ month: 'short' }), weekday: part({ weekday: 'short' }) };
}

/** Los festivos de un mes (`YYYY-MM`) por día, para marcarlos en la cuadrícula. */
export function holidaysByDay(holidays: readonly { date: string; name: string }[] | undefined, month: string): Map<string, string> {
    const out = new Map<string, string>();
    for (const h of holidays ?? []) {
        if (h.date.startsWith(`${month}-`)) out.set(h.date, h.name);
    }
    return out;
}
