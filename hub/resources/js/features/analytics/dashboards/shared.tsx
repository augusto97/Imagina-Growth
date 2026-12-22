import { useTranslation } from 'react-i18next';
import type { CompareMode, DashboardDataMap, DashboardResponse, DashboardSlug, MetricDefinition } from '../api';
import type { Conclusion } from '../conclusions';
import { csvFilename, downloadCsv } from '../csv';
import type { Formatters } from '../format';
import { csvColumns } from '../components/DataTable';
import type { Column } from '../components/DataTable';

export interface DashboardProps<S extends DashboardSlug> {
    response: DashboardResponse<DashboardDataMap[S]>;
    data: DashboardDataMap[S];
    fmt: Formatters;
    /** Ruta base del espacio de trabajo: /w/:workspaceId */
    base: string;
    catalog: Record<string, MetricDefinition> | undefined;
    /** Algún sitio conectado no envía visitas del navegador (R13): las cifras de visitas dicen «—» y por qué. */
    noTracking?: boolean;
}

export function compareModeOf(response: DashboardResponse<unknown>): CompareMode | null {
    return response.period.compare?.mode ?? null;
}

/** Nombres de canales, dispositivos y métricas (con el valor crudo si no hay texto). */
export function useLabels() {
    const { t } = useTranslation();
    return {
        channel: (key: string) => t(`analytics.channel.${key || 'unknown'}`, { defaultValue: key || t('analytics.channel.unknown') }),
        device: (key: string) => t(`analytics.device.${key || 'unknown'}`, { defaultValue: key }),
        metric: (key: string) => t(`analytics.metric.${key}`, { defaultValue: key }),
        orNone: (value: string) => (value === '' ? t('analytics.none') : value),
    };
}

/** La columna «Tienda» de las tablas de productos, solo si el negocio tiene más de una (0.76.0). */
export function useStoreColumn() {
    const { t } = useTranslation();
    return <T extends { store?: string | null }>(rows: T[]): Column<T>[] =>
        rows.some((r) => r.store) ? [{ key: 'store', label: t('analytics.col.store'), render: (r) => r.store ?? '—', value: (r) => r.store ?? '' }] : [];
}

/** Exporta una tabla con el nombre del tablero y el rango de fechas. */
export function useExporter(response: DashboardResponse<unknown>) {
    const { t } = useTranslation();
    return <T,>(name: string, columns: Column<T>[], rows: T[]) => () =>
        downloadCsv(csvFilename([t(`analytics.dashboards.${response.dashboard}`), name, response.period.from, response.period.to]), csvColumns(columns), rows);
}

/** El título de una gráfica: su conclusión (conclusions.ts) o, si no hay de qué concluir, el nombre del dato. */
export function useConclusion() {
    const { t } = useTranslation();
    return (conclusion: Conclusion | null, fallback: string): string => (conclusion ? t(`analytics.conclusion.${conclusion.key}`, conclusion.values) : fallback);
}
