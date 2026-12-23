import { BarChart3, Table2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeading } from '@/components/ui/card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { CategoryBars } from '@/features/analytics/components/charts';
import { useChartTheme } from '@/features/analytics/theme';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import type { Decile, PredictionsOverview } from './api';

/** Las gráficas del modelo completo, solo las que tienen algo que dibujar (`hasModelCharts`). */
export function ModelCharts({ data }: { data: PredictionsOverview }) {
    const clv = data.models.find((m) => m.key === 'clv');
    const deciles = clv?.status === 'completed' ? (clv.metrics.purchases_by_decile ?? []) : [];
    const alive = data.distributions.p_alive.some((b) => b.n > 0);
    return (
        <div className={deciles.length > 0 && alive ? 'igr:grid igr:gap-4 igr:lg:grid-cols-2' : undefined}>
            {deciles.length > 0 ? <CalibrationChart deciles={deciles} days={data.holdout_days} /> : null}
            {alive ? <AliveHistogram data={data} /> : null}
        </div>
    );
}

function CalibrationChart({ deciles, days }: { deciles: Decile[]; days: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const theme = useChartTheme();
    const [asTable, setAsTable] = useState(false);
    const series = [
        { key: 'predicted' as const, label: t('predictions.calibration.predicted'), color: theme.series[0] ?? '#2a78d6' },
        { key: 'actual' as const, label: t('predictions.calibration.actual'), color: theme.series[1] ?? '#eb6834' },
    ];
    const num = (v: number) => formatNumber(Math.round(v * 100) / 100, workspace.locale);

    return (
        <Card>
            <CardHeading
                title={t('predictions.calibration.title')}
                description={t('predictions.calibration.help', { days })}
                action={
                    <Button variant="ghost" size="sm" onClick={() => setAsTable(!asTable)} aria-pressed={asTable}>
                        {asTable ? <BarChart3 aria-hidden /> : <Table2 aria-hidden />}
                        {asTable ? t('predictions.asChart') : t('predictions.asTable')}
                    </Button>
                }
            />
            <CardContent>
                {asTable ? (
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('predictions.calibration.decile')}</TH>
                                <TH className="igr:text-right">{t('predictions.calibration.customers')}</TH>
                                {series.map((s) => (
                                    <TH key={s.key} className="igr:text-right">
                                        {s.label}
                                    </TH>
                                ))}
                            </TR>
                        </THead>
                        <TBody>
                            {deciles.map((d) => (
                                <TR key={d.decile}>
                                    <TD>{t('predictions.calibration.decileN', { n: d.decile })}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatNumber(d.customers, workspace.locale)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{num(d.predicted)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{num(d.actual)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                ) : (
                    <CategoryBars
                        data={deciles}
                        x="decile"
                        series={series}
                        xTick={(v) => t('predictions.calibration.decileShort', { n: v })}
                        yTick={(v) => num(v)}
                        ariaLabel={t('predictions.calibration.title')}
                        tooltip={(row) => ({
                            title: `${t('predictions.calibration.decileN', { n: row.decile })} · ${t('predictions.calibration.customersN', { count: row.customers })}`,
                            rows: series.map((s) => ({ label: s.label, value: num(row[s.key]), color: s.color })),
                        })}
                    />
                )}
            </CardContent>
        </Card>
    );
}

function AliveHistogram({ data }: { data: PredictionsOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const theme = useChartTheme();
    const rows = data.distributions.p_alive.map((b) => ({ ...b, label: `${Math.round(b.from * 100)}–${Math.round(b.to * 100)}%` }));

    return (
        <Card>
            <CardHeading title={t('predictions.alive.title')} description={t('predictions.alive.help')} />
            <CardContent>
                <CategoryBars
                    data={rows}
                    x="label"
                    series={[{ key: 'n', label: t('predictions.alive.customersLabel'), color: theme.series[0] ?? '#2a78d6' }]}
                    ariaLabel={t('predictions.alive.title')}
                    tooltip={(row) => ({
                        title: t('predictions.alive.bin', { range: row.label }),
                        rows: [{ label: t('predictions.alive.customersLabel'), value: formatNumber(row.n, workspace.locale) }],
                    })}
                />
            </CardContent>
        </Card>
    );
}
