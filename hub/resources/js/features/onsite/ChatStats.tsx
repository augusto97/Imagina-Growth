import { Bot, Handshake, MessageCircle, Receipt, ShoppingBag, Smile, UserPlus, Users } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TrendChart } from '@/features/analytics/components/charts';
import { Section } from '@/features/analytics/components/Section';
import { makeFormatters } from '@/features/analytics/format';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useWebChatStats } from './api';
import { useAudience } from './audience';
import type { WidgetDetail } from './types';

/**
 * Resultados del chat con tu agente (0.26.0, docs/diseno/chat-web.md §7.6; skill dataviz): cuántos chats hubo, cuántos
 * resolvió la IA sola, cuántos pasaron a tu equipo, cuántos dejaron cómo escribirles, cómo los calificaron y, con tienda,
 * cuánto vendieron. Los chats por día van con su tabla. Las cifras salen de `GET onsite/widgets/{id}/stats` (`WebChatStats`).
 */
export function ChatStats({ widget }: { widget: WidgetDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { store } = useAudience();
    const [days, setDays] = useState<'7' | '30' | '90'>('30');
    const stats = useWebChatStats(workspace.id, widget.id, Number(days));
    const fmt = useMemo(() => makeFormatters(workspace.locale, stats.data?.currency ?? workspace.currency), [workspace.locale, workspace.currency, stats.data?.currency]);
    const header = (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
            <p className="igr:min-w-0 igr:flex-1 igr:text-caption igr:text-muted-foreground">{t(store ? 'onsite.chatStats.about' : 'onsite.chatStats.aboutServices')}</p>
            <SegmentedControl
                size="sm"
                label={t('onsite.stats.range')}
                value={days}
                onChange={setDays}
                options={(['7', '30', '90'] as const).map((d) => ({ value: d, label: t('onsite.stats.days', { count: Number(d) }) }))}
            />
        </div>
    );

    if (stats.isError) return <ErrorState error={stats.error} onRetry={() => void stats.refetch()} />;
    if (stats.isPending) {
        return (
            <div className="igr:space-y-4">
                {header}
                <StatGrid className="igr:lg:grid-cols-3">
                    {Array.from({ length: store ? 6 : 4 }, (_, i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
            </div>
        );
    }
    const tot = stats.data.chat.totals;
    const daily = stats.data.chat.daily;

    if (tot.chats === 0 && tot.ratings === 0) {
        return (
            <div className="igr:space-y-4">
                {header}
                <EmptyState
                    illustration="conversations"
                    title={t('onsite.chatStats.empty.title')}
                    description={t(widget.status === 'active' ? 'onsite.chatStats.empty.active' : 'onsite.chatStats.empty.paused')}
                    action={
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/bandeja`}>{t('onsite.chatStats.openInbox')}</Link>
                        </Button>
                    }
                />
            </div>
        );
    }

    return (
        <div className="igr:space-y-4">
            {header}
            <StatGrid className="igr:lg:grid-cols-3">
                <StatCard label={t('onsite.chatStats.chats')} value={fmt.number(tot.chats)} help={t('onsite.chatStats.chatsHelp')} icon={MessageCircle} tone="indigo" />
                <StatCard
                    label={t('onsite.chatStats.aiOnly')}
                    value={fmt.percent(tot.ai_rate, 0)}
                    hint={t('onsite.chatStats.aiOnlyHint', { value: fmt.number(tot.ai_only), total: fmt.number(tot.chats) })}
                    help={t('onsite.chatStats.aiOnlyHelp')}
                    icon={Bot}
                    tone="violet"
                />
                <StatCard
                    label={t('onsite.chatStats.withTeam')}
                    value={fmt.number(tot.with_team)}
                    hint={t('onsite.chatStats.handoffs', { count: tot.handoffs, value: fmt.number(tot.handoffs) })}
                    help={t('onsite.chatStats.withTeamHelp')}
                    icon={Users}
                    tone="sky"
                />
                <StatCard
                    label={t('onsite.chatStats.contacts')}
                    value={fmt.number(tot.contacts)}
                    hint={tot.contact_rate === null ? undefined : t('onsite.chatStats.contactRate', { value: fmt.percent(tot.contact_rate, 0) })}
                    help={t('onsite.chatStats.contactsHelp')}
                    icon={UserPlus}
                    tone="emerald"
                />
                <StatCard
                    label={t('onsite.chatStats.rating')}
                    value={tot.rating_avg === null ? '—' : t('onsite.chatStats.ratingValue', { value: fmt.number(tot.rating_avg) })}
                    hint={
                        tot.ratings === 0
                            ? t('onsite.chatStats.noRatings')
                            : t('onsite.chatStats.ratingHint', { count: tot.ratings, happy: fmt.percent(tot.rating_happy, 0), value: fmt.number(tot.ratings) })
                    }
                    help={t('onsite.chatStats.ratingHelp')}
                    icon={Smile}
                    tone="amber"
                />
                {store ? (
                    <StatCard
                        label={t('onsite.chatStats.revenue')}
                        value={fmt.money(Number(tot.revenue))}
                        hint={t('onsite.chatStats.orders', { count: tot.orders, value: fmt.number(tot.orders) })}
                        help={t('onsite.chatStats.revenueHelp')}
                        icon={ShoppingBag}
                        tone="rose"
                    />
                ) : (
                    <StatCard label={t('onsite.chatStats.handoffsTitle')} value={fmt.number(tot.handoffs)} help={t('onsite.chatStats.handoffsHelp')} icon={Handshake} tone="rose" />
                )}
            </StatGrid>

            <Section
                title={t('onsite.chatStats.daily')}
                description={t('onsite.chatStats.dailyHelp')}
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

            {store && tot.orders > 0 ? (
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                    <Receipt className="igr:size-3.5" aria-hidden />
                    {t('onsite.chatStats.salesNote')}
                </p>
            ) : null}
        </div>
    );
}
