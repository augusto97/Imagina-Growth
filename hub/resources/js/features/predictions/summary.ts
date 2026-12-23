import type { Workspace } from '@/api/types';
import { formatDateTime } from '@/lib/format';
import { dateTimeFormat, numberFormat } from '@/lib/intlCache';
import type { ModelRun, Readiness } from './api';

/** Valores del resumen de un modelo; la hora de cada canal en palabras («10 a. m.» o «sin datos aún»), nunca «— h». */
export function summaryValues(run: ModelRun, hourText: (hour: number | string | null) => string): Record<string, number | string> {
    const m = run.metrics;
    const channels = run.params?.channels ?? {};
    return {
        contacts: m.contacts ?? m.contacts_with_hour ?? 0,
        transitions: m.transitions ?? 0,
        withChannel: m.contacts_with_channel ?? 0,
        whatsapp: hourText(channels.whatsapp ?? null),
        email: hourText(channels.email ?? null),
    };
}

/** La hora del día como se dice en el país: 15 → «3 p. m.». */
export function hourName(hour: number | string, locale: string): string {
    return dateTimeFormat(locale, { hour: 'numeric', hour12: true, timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 1, Number(hour))));
}

/** Los valores de un texto con el formato del país: miles con punto, máximo un decimal y, en `date`, el día y la hora del negocio. */
export function localValues(values: Record<string, number | string>, workspace: Pick<Workspace, 'locale' | 'timezone'>): Record<string, string> {
    const number = numberFormat(workspace.locale, { maximumFractionDigits: 1 });
    return Object.fromEntries(
        Object.entries(values).map(([k, v]) => [k, typeof v === 'number' ? number.format(v) : k === 'date' ? formatDateTime(v, workspace.locale, workspace.timezone) : v]),
    );
}

/** Lo que se muestra de la lista: la probabilidad a 30 días todavía no se calcula en ningún negocio (inteligencia.md §4.4). */
export function shownModels(models: ModelRun[]): ModelRun[] {
    return models.filter((m) => m.key !== 'propensity' || m.status === 'completed');
}

/** Cuándo estarán, si es lo mismo para casi todas: se dice una vez arriba y no en cada fila. Null si cada una va por su lado. */
export function sharedReady(models: ModelRun[]): Readiness | null {
    const same = new Map<string, Readiness[]>();
    for (const { ready } of models) {
        if (ready && ['after_import', 'soon', 'at'].includes(ready.when)) {
            const key = `${ready.when}|${ready.at ?? ''}`;
            same.set(key, [...(same.get(key) ?? []), ready]);
        }
    }
    const most = [...same.values()].sort((a, b) => b.length - a.length)[0];
    return most && most.length > 2 && most.length * 2 > models.length ? (most[0] ?? null) : null;
}

/** El último cálculo que salió bien, de cualquiera; null si nunca ha corrido ninguno. */
export function lastRun(models: ModelRun[]): string | null {
    return models.reduce<string | null>((last, m) => (m.trained_at !== null && (last === null || m.trained_at > last) ? m.trained_at : last), null);
}
