import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import type { ServicesKpiKey, ServicesResults } from '@/features/services/types';
import { StatTile, TileGrid } from '../components/StatTile';
import type { Formatters } from '../format';

/** Los seis indicadores de un negocio de servicios, en el orden del Resumen. */
export const SERVICES_TILES: readonly ServicesKpiKey[] = ['leads', 'first_response_minutes', 'appointments_booked', 'appointments_attended', 'close_rate', 'won_value'];

/** Los indicadores de servicios con la unidad de cada uno (minutos, porcentaje y dinero). */
export function ServicesTiles({ results, fmt, keys = SERVICES_TILES, className = 'igr:lg:grid-cols-3' }: { results: ServicesResults; fmt: Formatters; keys?: readonly ServicesKpiKey[]; className?: string }) {
    const { t } = useTranslation();
    const k = results.kpis;
    const against = results.period.compare?.mode ?? null;
    const tile = (key: keyof ServicesResults['kpis']): ReactNode => {
        const kpi = k[key];
        const unit = results.units[key];
        const value = kpi.value ?? null;
        const previous = kpi.previous ?? null;
        const label = t(`analytics.summary.services.kpi.${key}`);
        const help = t(`analytics.summary.services.kpiHelp.${key}`);
        if (unit === 'minutes') {
            return (
                <StatTile
                    key={key}
                    label={label}
                    unit="count"
                    value={value}
                    previous={previous}
                    compareMode={previous !== null ? against : null}
                    better="down"
                    fmt={fmt}
                    help={help}
                    display={value === null ? '—' : t('analytics.summary.services.minutes', { count: Math.round(value), formatted: fmt.number(Math.round(value)) })}
                />
            );
        }
        if (unit === 'percent') {
            return (
                <StatTile
                    key={key}
                    label={label}
                    unit="ratio"
                    value={value === null ? null : value / 100}
                    previous={previous === null ? null : previous / 100}
                    compareMode={previous !== null ? against : null}
                    fmt={fmt}
                    help={help}
                    display={value === null ? '—' : fmt.percent(value / 100, 1)}
                />
            );
        }
        return (
            <StatTile
                key={key}
                label={label}
                unit={unit === 'money' ? 'money' : 'count'}
                value={value}
                previous={previous}
                compareMode={previous !== null ? against : null}
                fmt={fmt}
                help={help}
            />
        );
    };
    return (
        <TileGrid className={className}>
            {keys.map((key) => tile(key))}
        </TileGrid>
    );
}
