import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TrendChart } from '@/features/analytics/components/charts';
import { Section } from '@/features/analytics/components/Section';
import { makeFormatters } from '@/features/analytics/format';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useWebChatStats } from './api';
import { useAudience } from './audience';
import { ResultsHeader } from './ResultsHeader';
import type { WidgetDetail } from './types';

/**
 * Resultados del chat con tu agente (0.26.0, docs/diseno/chat-web.md §7.6; skill dataviz): cuántos chats hubo, cuántos
 * resolvió la IA sola, cuántos pasaron a tu equipo, cuántos dejaron cómo escribirles, cómo los calificaron y, con tienda,
 * cuánto vendieron. Los chats por día van con su tabla. Las cifras salen de `GET onsite/widgets/{id}/stats` (`WebChatStats`).
 */
export function ChatStats({ widget }: { widget: WidgetDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { orders: store } = useAudience();
    const [days, setDays] = useState<'7' | '30' | '90'>('30');
    const stats = useWebChatStats(workspace.id, widget.id, Number(days));
    const fmt = useMemo(() => makeFormatters(workspace.locale, stats.data?.currency ?? workspace.currency), [workspace.locale, workspace.currency, stats.data?.currency]);
    const header = <ResultsHeader days={days} onDays={setDays} />;

    if (blockedByError(stats)) return <ErrorState error={stats.error} onRetry={() => void stats.refetch()} />;
    if (stats.isPending) {
        return (
            <Card className="igr:overflow-hidden" aria-busy>
                {header}
                <Skeleton className="igr:h-22 igr:rounded-none" />
            </Card>
        );
    }
    const tot = stats.data.chat.totals;
    const daily = stats.data.chat.daily;

    if (tot.chats === 0 && tot.ratings === 0) {
        return (
            <Card className="igr:overflow-hidden">
                {header}
                <div className="igr:border-t">
                    <EmptyState
                        size="compact"
                        illustration="conversations"
                        title={t('onsite.chatStats.empty.title')}
                        description={t(widget.status === 'active' ? 'onsite.chatStats.empty.active' : 'onsite.chatStats.empty.paused')}
                        action={
                            <Button asChild variant="outline" size="sm">
                                <Link to={`/w/${workspace.id}/bandeja`}>{t('onsite.chatStats.openInbox')}</Link>
                            </Button>
                        }
                    />
                </div>
            </Card>
        );
    }

    return (
        <div className="igr:space-y-4">
            <StaleLine query={stats} />
            <Card className="igr:overflow-hidden">
                {header}
                <FigureStrip bleed label={t('onsite.stats.label', { count: Number(days) })}>
                    <FigureItem size="lg" label={t('onsite.chatStats.chats')} value={fmt.number(tot.chats)} help={t('onsite.chatStats.chatsHelp')} />
                    <FigureItem
                        size="lg"
                        label={t('onsite.chatStats.aiOnly')}
                        value={fmt.percent(tot.ai_rate, 0)}
                        hint={t('onsite.chatStats.aiOnlyHint', { value: fmt.number(tot.ai_only), total: fmt.number(tot.chats) })}
                        help={t('onsite.chatStats.aiOnlyHelp')}
                    />
                    <FigureItem
                        size="lg"
                        label={t('onsite.chatStats.withTeam')}
                        value={fmt.number(tot.with_team)}
                        hint={t('onsite.chatStats.handoffs', { count: tot.handoffs, value: fmt.number(tot.handoffs) })}
                        help={t('onsite.chatStats.withTeamHelp')}
                    />
                    <FigureItem
                        size="lg"
                        label={t('onsite.chatStats.contacts')}
                        value={fmt.number(tot.contacts)}
                        hint={tot.contact_rate === null ? undefined : t('onsite.chatStats.contactRate', { value: fmt.percent(tot.contact_rate, 0) })}
                        help={t('onsite.chatStats.contactsHelp')}
                    />
                    {/* Sin calificaciones todavía no hay promedio que mostrar. */}
                    {tot.rating_avg !== null && tot.ratings > 0 ? (
                        <FigureItem
                            size="lg"
                            label={t('onsite.chatStats.rating')}
                            value={t('onsite.chatStats.ratingValue', { value: fmt.number(tot.rating_avg) })}
                            hint={t('onsite.chatStats.ratingHint', { count: tot.ratings, happy: fmt.percent(tot.rating_happy, 0), value: fmt.number(tot.ratings) })}
                            help={t('onsite.chatStats.ratingHelp')}
                        />
                    ) : null}
                    {store ? (
                        <FigureItem
                            size="lg"
                            label={t('onsite.chatStats.revenue')}
                            value={fmt.money(Number(tot.revenue))}
                            hint={t('onsite.chatStats.orders', { count: tot.orders, value: fmt.number(tot.orders) })}
                            help={t('onsite.chatStats.revenueHelp')}
                        />
                    ) : null}
                </FigureStrip>
            </Card>

            <Section
                title={t('onsite.chatStats.daily')}
                chart={<TrendChart data={daily} metric="chats" label={t('onsite.chatStats.chats')} unit="count" granularity="day" fmt={fmt} height={200} />}
                table={
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('onsite.stats.day')}</TH>
                                <TH className="igr:text-right">{t('onsite.chatStats.chats')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {daily.map((d) => (
                                <TR key={d.date}>
                                    <TD>{fmt.date(d.date)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{fmt.number(d.chats)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                }
            />
        </div>
    );
}
