import { Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { StatTile, TileGrid, TileGridSkeleton } from '@/features/analytics/components/StatTile';
import { useFormatters } from '@/features/analytics/format';
import { blockedByError } from '@/lib/staleQuery';
import { duration } from './logic';
import { SELLER_SORTS, TEAM_PERIODS, connectedHours, parsePeriod, sortSellers, useTeamReport, type SellerSort } from './team';

const NUM = 'igr:text-right igr:tabular-nums';

/**
 * «Equipo» de Leads (0.54.0, modulos.md M18): por asesor, el dinero ganado, la tasa de cierre, los leads nuevos, lo sin
 * atender, las tareas, la primera respuesta, las ventas en el chat y las horas conectadas del periodo (`?periodo=`). Solo
 * para quien ve todos los contactos. Cada nombre abre su lista de leads.
 */
export function TeamTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const period = parsePeriod(params.get('periodo'));
    const [sort, setSort] = useState<SellerSort>('won_value');
    const report = useTeamReport(workspace.id, period);
    const fmt = useFormatters(report.data?.currency);
    const setPeriod = (value: string) => {
        const p = new URLSearchParams(params);
        if (value === 'month') p.delete('periodo');
        else p.set('periodo', value);
        setParams(p, { replace: true });
    };

    const header = (
        <div className="igr:mb-3 igr:flex igr:flex-wrap igr:items-center igr:gap-3">
            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                <span className="igr:text-muted-foreground">{t('leads.team.period')}</span>
                <Select className="igr:h-8 igr:w-44" value={period} onChange={(e) => setPeriod(e.target.value)}>
                    {TEAM_PERIODS.map((p) => (
                        <option key={p} value={p}>
                            {t(`leads.team.periods.${p}`)}
                        </option>
                    ))}
                </Select>
            </label>
            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                <span className="igr:text-muted-foreground">{t('leads.team.sortBy')}</span>
                <Select className="igr:h-8 igr:w-44" value={sort} onChange={(e) => setSort(e.target.value as SellerSort)}>
                    {SELLER_SORTS.map((s) => (
                        <option key={s} value={s}>
                            {t(`leads.team.sorts.${s}`)}
                        </option>
                    ))}
                </Select>
            </label>
        </div>
    );

    if (blockedByError(report)) return <ErrorState error={report.error} onRetry={() => void report.refetch()} />;
    if (report.isPending) {
        return (
            <>
                {header}
                <TileGridSkeleton count={5} className="igr:md:grid-cols-3 igr:lg:grid-cols-3 igr:xl:grid-cols-5" />
            </>
        );
    }
    const r = report.data;
    const rows = sortSellers(r.sellers, sort);
    const listLink = (owner: string) => `/w/${workspace.id}/leads?tab=lista&status=all&owner=${encodeURIComponent(owner)}`;
    const showUnassigned = r.unassigned.open + r.unassigned.won + r.unassigned.overdue_tasks > 0;

    return (
        <>
            <StaleLine query={report} />
            {header}
            <p className="igr:mb-3 igr:text-support igr:text-muted-foreground">{t('leads.team.range', { from: fmt.date(r.from), to: fmt.date(r.to) })}</p>
            {/* Cinco cifras en una fila desde el escritorio ancho (antes la quinta quedaba sola abajo). */}
            <TileGrid className="igr:md:grid-cols-3 igr:lg:grid-cols-3 igr:xl:grid-cols-5">
                <StatTile label={t('leads.team.tiles.wonValue')} value={Number(r.totals.won_value)} unit="money" fmt={fmt} hint={t('leads.team.tiles.wonCount', { count: r.totals.won })} help={t('leads.team.tiles.wonValueHelp')} />
                <StatTile label={t('leads.team.tiles.closeRate')} value={r.totals.close_rate} unit="ratio" fmt={fmt} help={t('leads.team.tiles.closeRateHelp')} />
                <StatTile label={t('leads.team.tiles.unattended')} value={r.totals.unattended} unit="count" fmt={fmt} better="down" help={t('leads.team.tiles.unattendedHelp')} />
                <StatTile label={t('leads.team.tiles.overdue')} value={r.totals.overdue_tasks} unit="count" fmt={fmt} better="down" />
                <StatTile label={t('leads.team.tiles.chatSales')} value={Number(r.totals.chat_revenue)} unit="money" fmt={fmt} help={t('leads.team.tiles.chatSalesHelp')} />
            </TileGrid>
            {rows.length === 0 && !showUnassigned ? (
                <EmptyState icon={Users} title={t('leads.team.emptyTitle')} description={t('leads.team.emptyHelp')} />
            ) : (
                <Card className="igr:mt-3 igr:overflow-x-auto">
                    <Table>
                        <caption className="igr:sr-only">{t('leads.team.caption')}</caption>
                        <THead>
                            <TR>
                                <TH>{t('leads.team.cols.seller')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.wonValue')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.won')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.closeRate')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.newLeads')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.unattended')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.overdue')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.tasksDone')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.firstResponse')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.chatSales')}</TH>
                                <TH className="igr:text-right">{t('leads.team.cols.connected')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {rows.map((s) => {
                                const d = duration(s.first_response_median);
                                const hours = connectedHours(s.connected_seconds);
                                return (
                                    <TR key={s.id} data-testid="seller-row">
                                        <TD>
                                            <Link to={listLink(s.id)} className="igr:font-medium igr:hover:underline">
                                                {s.name || t('leads.team.noName')}
                                            </Link>
                                            {!s.member ? (
                                                <Badge variant="outline" className="igr:ml-2">
                                                    {t('leads.team.former')}
                                                </Badge>
                                            ) : null}
                                        </TD>
                                        <TD className={NUM}>{fmt.money(s.won_value)}</TD>
                                        <TD className={NUM}>{fmt.number(s.won)}</TD>
                                        <TD className={NUM}>{fmt.percent(s.close_rate, 0)}</TD>
                                        <TD className={NUM}>{fmt.number(s.new_leads)}</TD>
                                        <TD className={cn(NUM, s.unattended > 0 && 'igr:font-medium igr:text-warning')}>{fmt.number(s.unattended)}</TD>
                                        <TD className={cn(NUM, s.overdue_tasks > 0 && 'igr:font-medium igr:text-warning')}>{fmt.number(s.overdue_tasks)}</TD>
                                        <TD className={NUM}>{fmt.number(s.tasks_done)}</TD>
                                        <TD className={NUM}>{d.unit === 'none' ? '—' : t(`leads.kpis.duration.${d.unit}`, { a: d.a, b: d.b })}</TD>
                                        <TD className={NUM}>{s.chat_sales.orders > 0 ? t('leads.team.chatSalesCell', { money: fmt.money(s.chat_sales.revenue), count: s.chat_sales.orders }) : '—'}</TD>
                                        <TD className={NUM}>{hours === null ? '—' : t('leads.team.hours', { h: hours.h, m: hours.m })}</TD>
                                    </TR>
                                );
                            })}
                            {showUnassigned ? (
                                <TR data-testid="unassigned-row">
                                    <TD>
                                        <Link to={listLink('none')} className="igr:text-muted-foreground igr:hover:underline">
                                            {t('leads.team.unassigned')}
                                        </Link>
                                    </TD>
                                    <TD className={NUM}>{fmt.money(r.unassigned.won_value)}</TD>
                                    <TD className={NUM}>{fmt.number(r.unassigned.won)}</TD>
                                    <TD className={NUM}>—</TD>
                                    <TD className={NUM}>—</TD>
                                    <TD className={NUM}>{fmt.number(r.unassigned.unattended)}</TD>
                                    <TD className={NUM}>{fmt.number(r.unassigned.overdue_tasks)}</TD>
                                    <TD className={NUM}>—</TD>
                                    <TD className={NUM}>—</TD>
                                    <TD className={NUM}>—</TD>
                                    <TD className={NUM}>—</TD>
                                </TR>
                            ) : null}
                        </TBody>
                    </Table>
                </Card>
            )}
            <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t('leads.team.note')}</p>
        </>
    );
}
