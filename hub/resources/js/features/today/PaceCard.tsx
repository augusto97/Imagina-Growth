import { ChevronDown, TrendingUp } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ErrorState } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { TrendChart } from '@/features/analytics/components/charts';
import { StatTile, TileGrid, TileGridSkeleton } from '@/features/analytics/components/StatTile';
import { useFormatters } from '@/features/analytics/format';
import { paceSeries, useSalesPace } from '@/features/leads/team';
import { blockedByError } from '@/lib/staleQuery';

/**
 * «Tu ritmo» (0.54.0, modulos.md M18): arriba de «Hoy», cómo va la persona en el mes frente al mismo tramo del mes pasado
 * (dinero ganado, tasa de cierre, leads atendidos y ventas en el chat), lo que tiene pendiente ahora y, al abrirlo, el
 * dinero ganado acumulado día a día. `user` es `me` o el ID de la persona elegida (solo quien ve todos los contactos).
 */
export function PaceCard({ user, name }: { user: string; name?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const pace = useSalesPace(workspace.id, user);
    const fmt = useFormatters(pace.data?.currency);
    const [open, setOpen] = useState(false);
    const title = user === 'me' || !name ? t('today.pace.title') : t('today.pace.titleOf', { name });

    if (blockedByError(pace)) return <ErrorState error={pace.error} onRetry={() => void pace.refetch()} />;
    if (pace.isPending) {
        return (
            <section aria-label={title} className="igr:space-y-2">
                <h2 className="igr:text-body igr:font-medium">{title}</h2>
                <TileGridSkeleton count={4} />
            </section>
        );
    }
    const p = pace.data;
    const series = paceSeries(p);
    const leadsLink = `/w/${workspace.id}/leads?tab=lista&owner=${encodeURIComponent(user === 'me' ? 'me' : p.user)}`;

    return (
        <section aria-label={title} className="igr:space-y-2" data-testid="pace">
            <StaleLine query={pace} />
            <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-2">
                <h2 className="igr:flex igr:items-center igr:gap-1.5 igr:text-body igr:font-medium">
                    <TrendingUp className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                    {title}
                </h2>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {t('today.pace.range', { from: fmt.date(p.from), to: fmt.date(p.to), prevFrom: fmt.date(p.previous_from), prevTo: fmt.date(p.previous_to) })}
                </p>
            </div>
            <TileGrid>
                <StatTile
                    label={t('today.pace.wonValue')}
                    value={Number(p.current.won_value)}
                    previous={Number(p.previous.won_value)}
                    compareMode="previous"
                    unit="money"
                    fmt={fmt}
                    hint={t('today.pace.wonCount', { count: p.current.won })}
                    help={t('today.pace.wonValueHelp')}
                />
                <StatTile label={t('today.pace.closeRate')} value={p.current.close_rate} previous={p.previous.close_rate} compareMode="previous" unit="ratio" fmt={fmt} help={t('today.pace.closeRateHelp')} />
                <StatTile
                    label={t('today.pace.attended')}
                    value={p.current.attended}
                    previous={p.previous.attended}
                    compareMode="previous"
                    unit="count"
                    fmt={fmt}
                    hint={t('today.pace.tasksDone', { count: p.current.tasks_done })}
                />
                <StatTile
                    label={t('today.pace.chatSales')}
                    value={Number(p.current.chat_sales.revenue)}
                    previous={Number(p.previous.chat_sales.revenue)}
                    compareMode="previous"
                    unit="money"
                    fmt={fmt}
                    hint={t('today.pace.chatOrders', { count: p.current.chat_sales.orders })}
                    help={t('today.pace.chatSalesHelp')}
                />
            </TileGrid>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className={cn('igr:text-support', p.now.unattended + p.now.overdue_tasks > 0 ? 'igr:text-foreground' : 'igr:text-muted-foreground')} data-testid="pace-now">
                    {p.now.unattended + p.now.overdue_tasks > 0 ? (
                        <Link to={leadsLink} className="igr:hover:underline">
                            {t('today.pace.now', { unattended: p.now.unattended, overdue: p.now.overdue_tasks, open: p.now.open })}
                        </Link>
                    ) : (
                        t('today.pace.nowClear', { count: p.now.open })
                    )}
                </p>
                <Button variant="ghost" size="sm" onClick={() => setOpen((v) => !v)} aria-expanded={open}>
                    {open ? t('today.pace.hideDays') : t('today.pace.showDays')}
                    <ChevronDown className={cn('igr:transition-transform', open && 'igr:rotate-180')} aria-hidden />
                </Button>
            </div>
            {open ? (
                <Card className="igr:p-4">
                    <TrendChart
                        data={series.data}
                        previous={series.previous}
                        previousLabel={t('today.pace.lastMonth')}
                        metric="value"
                        label={t('today.pace.cumulative')}
                        unit="money"
                        granularity="day"
                        variant="line"
                        fmt={fmt}
                        height={200}
                    />
                </Card>
            ) : null}
        </section>
    );
}
