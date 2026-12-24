import { type ReactNode, useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Input, Select } from '@/components/ui/input';
import { todayIn } from '@/features/analytics/params';
import { useWorkspace } from '@/hooks/useWorkspace';
import { lastDays, MAX_METRIC_DAYS, METRIC_DAYS, type MetricsPeriod, periodFrom, rangeProblem, withPeriod } from './metricsPeriod';

/** El periodo de «Métricas», guardado en la dirección: vale para «Resumen» y para «Calidad», y al volver de un chat sigue igual (0.88.0). */
export function useMetricsPeriod(): [MetricsPeriod, (next: MetricsPeriod) => void] {
    const [params, setParams] = useSearchParams();
    const text = params.toString();
    const period = useMemo(() => periodFrom(new URLSearchParams(text)), [text]);
    const setPeriod = useCallback((next: MetricsPeriod) => setParams((now) => withPeriod(now, next), { replace: true }), [setParams]);
    return [period, setPeriod];
}

/**
 * Los últimos días o unas fechas propias (0.81.0). Lo que se escribe se pide cuando las dos fechas sirven; mientras tanto se sigue viendo
 * lo anterior y se dice qué falta. Va en la fila del título; `children` son los botones que siguen.
 */
export function PeriodPicker({ period, onChange, children }: { period: MetricsPeriod; onChange: (next: MetricsPeriod) => void; children?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [dates, setDates] = useState<{ from: string; to: string } | null>('from' in period ? period : null);
    const today = todayIn(workspace.timezone);
    const problem = dates ? rangeProblem(dates.from, dates.to) : null;
    const setDate = (patch: Partial<{ from: string; to: string }>) => {
        if (!dates) return;
        const next = { ...dates, ...patch };
        setDates(next);
        if (rangeProblem(next.from, next.to) === null) onChange(next);
    };
    const pick = (value: string) => {
        if (value !== 'custom') {
            setDates(null);
            onChange({ days: Number(value) });
            return;
        }
        const start = 'days' in period ? lastDays(today, period.days) : period;
        setDates(start);
        onChange(start);
    };
    return (
        <>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:max-sm:w-full">
                <Select aria-label={t('inbox.metrics.period')} className="igr:w-auto igr:max-sm:flex-1" value={'days' in period && !dates ? String(period.days) : 'custom'} onChange={(e) => pick(e.target.value)}>
                    {METRIC_DAYS.map((d) => (
                        <option key={d} value={d}>
                            {t('inbox.metrics.days', { count: d })}
                        </option>
                    ))}
                    <option value="custom">{t('inbox.metrics.custom')}</option>
                </Select>
                {dates ? (
                    <div className="igr:flex igr:items-center igr:gap-1 igr:max-sm:order-last igr:max-sm:w-full">
                        <Input type="date" aria-label={t('inbox.metrics.from')} className="igr:w-auto igr:max-sm:flex-1" value={dates.from} max={today} onChange={(e) => setDate({ from: e.target.value })} />
                        <span className="igr:text-muted-foreground" aria-hidden>
                            –
                        </span>
                        <Input type="date" aria-label={t('inbox.metrics.to')} className="igr:w-auto igr:max-sm:flex-1" value={dates.to} max={today} onChange={(e) => setDate({ to: e.target.value })} />
                    </div>
                ) : null}
                {children}
            </div>
            {problem !== null && problem !== 'missing' ? (
                <p role="alert" className="igr:w-full igr:text-support igr:text-destructive">
                    {t(`inbox.metrics.rangeProblem.${problem}`, { days: MAX_METRIC_DAYS })}
                </p>
            ) : null}
        </>
    );
}
