import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { MeterStatus } from '@/features/billing/UsageMeter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { lagState, usePlatformHealth } from './api';

/**
 * Plataforma → Salud: si los datos de los sitios entran al día y qué falló en las últimas 24 horas. Lo que gasta cada negocio en IA
 * está en la pestaña «IA».
 */
export function HealthTab() {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const health = usePlatformHealth(true);
    const n = (v: number) => formatNumber(v, locale);
    if (blockedByError(health)) return <ErrorState error={health.error} onRetry={() => void health.refetch()} />;
    if (health.isPending) return <Skeleton className="igr:h-64" />;
    const h = health.data;

    return (
        <div className="igr:space-y-6">
            <StaleLine query={health} />
            <Card className="igr:overflow-hidden">
                <CardHeading title={t('platform.health.ingest')} description={t('platform.health.ingestHelp')} />
                {h.ingest === null ? (
                    <p className="igr:border-t igr:px-4 igr:py-4 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('platform.health.unavailable')}</p>
                ) : (
                    <Table className="igr:border-t">
                        <THead>
                            <TR>
                                <TH>{t('platform.health.shard')}</TH>
                                <TH className="igr:text-right">{t('platform.health.pending')}</TH>
                                <TH className="igr:text-right">{t('platform.health.lag')}</TH>
                                <TH>{t('platform.health.state')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {h.ingest.map((s) => {
                                const state = lagState(s.lag_seconds);
                                const label = t(`platform.health.lagState.${state}`);
                                return (
                                    <TR key={s.shard}>
                                        <TD>{s.shard + 1}</TD>
                                        <TD className="igr:text-right igr:tabular-nums">{n(s.pending)}</TD>
                                        <TD className="igr:text-right igr:tabular-nums">{t('platform.health.seconds', { n: n(s.lag_seconds) })}</TD>
                                        <TD>{state === 'ok' ? <span className="igr:text-muted-foreground">{label}</span> : <MeterStatus state={state} label={label} />}</TD>
                                    </TR>
                                );
                            })}
                        </TBody>
                    </Table>
                )}
            </Card>
            <section aria-labelledby="health-24h" className="igr:space-y-3">
                <h2 id="health-24h" className="igr:text-section igr:font-semibold">
                    {t('platform.health.last24h')}
                </h2>
                <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-3">
                    <CountCard
                        title={t('platform.health.rejections')}
                        rows={h.rejections_24h.map((r) => ({ key: r.reason, label: t(`platform.health.reasons.${r.reason}`, { defaultValue: r.reason }), count: r.count }))}
                    />
                    <CountCard
                        title={t('platform.health.failedDeliveries')}
                        rows={h.failed_deliveries_24h.map((r) => ({
                            key: `${r.channel}-${r.provider ?? ''}`,
                            label: r.provider ? t(`channels.provider.${r.provider}`, { defaultValue: r.provider }) : `${t(`channels.tabs.${r.channel}`, { defaultValue: r.channel })} (${t('platform.health.noProvider')})`,
                            count: r.count,
                        }))}
                    />
                    <CountCard
                        title={t('platform.health.conversionFailures')}
                        unavailable={h.conversion_failures_24h === null}
                        rows={(h.conversion_failures_24h ?? []).map((r) => ({
                            key: `${r.platform}-${r.workspace_id ?? ''}`,
                            label: r.workspace ?? '—',
                            hint: t(`platform.health.destinations.${r.platform}`, { defaultValue: r.platform }),
                            count: r.count,
                        }))}
                    />
                </div>
            </section>
        </div>
    );
}

/** Lo que falló, de más a menos, o que no hubo nada. */
function CountCard({ title, rows, unavailable = false }: { title: string; rows: { key: string; label: string; hint?: string; count: number }[]; unavailable?: boolean }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={title} as="h3" description={rows.length > 0 ? undefined : t(unavailable ? 'platform.health.unavailable' : 'platform.health.none')} />
            {rows.length > 0 ? (
                <ul className={CARD_ROWS}>
                    {rows.map((r) => (
                        <li key={r.key} className={CARD_ROW}>
                            <span className="igr:min-w-0 igr:flex-1 igr:break-words">
                                {r.label}
                                {r.hint ? <span className="igr:text-muted-foreground"> · {r.hint}</span> : null}
                            </span>
                            <span className="igr:font-medium igr:tabular-nums">{formatNumber(r.count, locale)}</span>
                        </li>
                    ))}
                </ul>
            ) : null}
        </Card>
    );
}
