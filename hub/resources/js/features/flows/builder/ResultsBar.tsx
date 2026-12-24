import { CircleCheck, CircleDashed, FlaskConical, Info } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { SegmentedControl } from '@/components/ui/segmented';
import { Tooltip } from '@/components/ui/tooltip';
import { CostNote, formatCost, formatCostPerSale, formatRoi } from '@/features/analytics/cost';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { FlowAnalytics } from '../types';

/** Los periodos de los resultados: 7, 30 y 90 días o desde el inicio (0). */
export const RESULT_DAYS = [7, 30, 90, 0] as const;

/**
 * Resultados del flujo en una franja (0.61.0): el periodo como control segmentado y las cifras en línea, sin cajas
 * (entraron, en curso, convirtieron, ingresos, respuestas, costo) y el incremento frente al control a la derecha. Si
 * nadie entró en el periodo, una sola frase en lugar de una fila de ceros. Con `quiet` (0.93.0, `quietResults`), solo a
 * cuántos les tocó: no le escribe a nadie.
 */
export function ResultsBar({ data, days, onDays, loading, quiet = false }: { data: FlowAnalytics | undefined; days: number; onDays: (d: number) => void; loading: boolean; quiet?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = data?.summary;
    const u = data?.uplift;
    const pct = (v: number | undefined | null) => (v === undefined || v === null ? '—' : formatPercent(v, workspace.locale, 1));
    const points = (v: number | undefined) =>
        v === undefined ? '—' : new Intl.NumberFormat(workspace.locale, { signDisplay: 'exceptZero', minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(v * 100);
    const control = data?.holdout.entered ?? 0;
    const costCurrency = data?.cost_meta.currency ?? workspace.currency;
    const empty = s !== undefined && s.entered === 0 && control === 0;

    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-6 igr:gap-y-2 igr:border-b igr:bg-card igr:px-4 igr:py-2.5" aria-busy={loading}>
            <SegmentedControl
                size="sm"
                label={t('flows.analytics.period')}
                value={String(days)}
                onChange={(v) => onDays(Number(v))}
                options={RESULT_DAYS.map((d) => ({ value: String(d), label: d === 0 ? t('flows.analytics.all') : t('flows.analytics.daysShort', { count: d }) }))}
            />
            {empty ? (
                <p className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-1.5 igr:text-support igr:text-muted-foreground">
                    <Info className="igr:size-4 igr:shrink-0" aria-hidden />
                    {t('flows.analytics.nobody')}
                </p>
            ) : (
                <>
                    <dl className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-5 igr:gap-y-2">
                        <Kpi label={t('flows.analytics.entered')} value={s ? formatNumber(s.entered, workspace.locale) : '—'} sub={control > 0 ? t('flows.analytics.inControl', { count: control }) : undefined} />
                        <Kpi label={t('flows.analytics.live')} value={s ? formatNumber(s.live, workspace.locale) : '—'} />
                        {/* «Cuando algo no pasa» (0.93.0): con quiénes terminó antes de seguir, porque ya no hacía falta. */}
                        {s?.not_needed ? (
                            <Tooltip content={t('flowsWaiting.count.help')}>
                                <div>
                                    <Kpi label={t('flowsWaiting.count.label')} value={formatNumber(s.not_needed, workspace.locale)} />
                                </div>
                            </Tooltip>
                        ) : null}
                        {quiet ? null : (
                            <>
                                {/* También los días de la atribución después de terminar (0.76.0). */}
                                <Tooltip content={t('flows.analytics.convertedHelp', { days: s?.window_days ?? 5 })}>
                                    <div>
                                        <Kpi label={t('flows.analytics.converted')} value={s ? formatNumber(s.converted, workspace.locale) : '—'} sub={s ? `${t('flows.analytics.rate')}: ${pct(s.conversion_rate)}` : undefined} />
                                    </div>
                                </Tooltip>
                                <Kpi label={t('flows.analytics.goalRevenue')} value={s ? formatMoney(s.goal_revenue, workspace.currency, workspace.locale) : '—'} />
                                <Kpi label={t('flows.analytics.attributedRevenue')} value={s ? formatMoney(s.attributed_revenue, workspace.currency, workspace.locale) : '—'} />
                                {/* Quiénes respondieron en su chat y lo que se vendió después ahí (M6). */}
                                <Tooltip content={t('flows.money.repliedHelp', { days: s?.window_days ?? 5 })}>
                                    <div>
                                        <Kpi
                                            label={t('flows.money.tile')}
                                            value={s ? formatNumber(s.replied ?? 0, workspace.locale) : '—'}
                                            sub={
                                                s?.chat_sales && s.chat_sales.orders > 0
                                                    ? `${t('flows.money.chatSales', { count: s.chat_sales.orders, n: formatNumber(s.chat_sales.orders, workspace.locale) })} · ${formatMoney(s.chat_sales.revenue, workspace.currency, workspace.locale)}`
                                                    : undefined
                                            }
                                        />
                                    </div>
                                </Tooltip>
                                <Tooltip content={data ? <CostNote meta={data.cost_meta} locale={workspace.locale} className="igr:text-caption" /> : t('analytics.cost.costHelp')}>
                                    <div>
                                        <Kpi
                                            label={t('analytics.cost.cost')}
                                            value={s ? formatCost(s, costCurrency, workspace.locale) : '—'}
                                            sub={s ? `${t('analytics.cost.roi')}: ${formatRoi(s.roi, workspace.locale)} · ${t('analytics.cost.perSale')}: ${formatCostPerSale(s, costCurrency, workspace.locale)}` : undefined}
                                        />
                                    </div>
                                </Tooltip>
                            </>
                        )}
                    </dl>
                    {/* El incremento frente al grupo de control: la cifra en la franja y la explicación al pasar el mouse. */}
                    {quiet ? null : (
                        <Tooltip
                            content={
                                u?.available
                                    ? t('flows.analytics.upliftValue', { diff: points(u.difference), low: points(u.ci_low), high: points(u.ci_high) })
                                    : u?.reason === 'small_sample'
                                      ? t('flows.analytics.smallSample', { treatment: u.treatment_n ?? 0, holdout: u.holdout_n ?? 0 })
                                      : t('flows.analytics.noHoldout')
                            }
                        >
                            <div className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-1.5">
                                <FlaskConical className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <dl>
                                    <Kpi
                                        label={t('flows.analytics.uplift')}
                                        value={
                                            u?.available ? (
                                                <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                                    {t('flows.analytics.upliftPoints', { diff: points(u.difference) })}
                                                    {u.significant ? <CircleCheck className="igr:size-3.5 igr:text-success-icon" aria-label={t('flows.analytics.significant')} /> : <CircleDashed className="igr:size-3.5 igr:text-muted-foreground" aria-label={t('flows.analytics.notSignificant')} />}
                                                </span>
                                            ) : (
                                                <span className="igr:text-support igr:font-medium igr:text-muted-foreground">
                                                    {u?.reason === 'small_sample' ? t('flows.analytics.smallSampleShort') : t('flows.analytics.noHoldoutShort')}
                                                </span>
                                            )
                                        }
                                    />
                                </dl>
                            </div>
                        </Tooltip>
                    )}
                </>
            )}
        </div>
    );
}

function Kpi({ label, value, sub }: { label: string; value: ReactNode; sub?: string | undefined }) {
    return (
        <div className="igr:min-w-0">
            <dt className="igr:text-caption igr:font-medium igr:text-muted-foreground">{label}</dt>
            <dd className="igr:text-heading igr:font-semibold igr:tabular-nums">{value}</dd>
            {sub ? <dd className="igr:text-caption igr:text-muted-foreground">{sub}</dd> : null}
        </div>
    );
}
