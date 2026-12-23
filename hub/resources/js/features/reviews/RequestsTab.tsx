import { CalendarClock, CheckCircle2, Mail, MessageCircle, MessageSquareText, Send, SkipForward } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { useFormatters } from '@/features/analytics/format';
import { blockedByError } from '@/lib/staleQuery';
import { useReviewRequests, useReviewSummary } from './api';
import { Pager } from './ReviewsPage';
import type { Channel, RequestStatus } from './types';

const STATUSES: RequestStatus[] = ['scheduled', 'sent', 'completed', 'skipped', 'expired'];
const CHANNEL_ICON: Record<Channel, typeof Mail> = { whatsapp: MessageCircle, email: Mail, sms: MessageSquareText };

/**
 * Solicitudes de reseña por pedido (rediseño 0.61.0): arriba cuántas salen, cuántas se respondieron y cuántas se
 * omitieron en el periodo; debajo, cada solicitud con su canal y sus fechas, filtrada por estado con un clic.
 */
export function RequestsTab({ onSettings }: { onSettings?: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters();
    const [status, setStatus] = useState<RequestStatus | ''>('');
    const [page, setPage] = useState(1);
    const summary = useReviewSummary(workspace.id);
    const list = useReviewRequests(workspace.id, status, page);
    const when = (iso: string | null) => (iso ? formatDateTime(iso, workspace.locale, workspace.timezone) : '—');
    const pick = (next: RequestStatus | '') => {
        setStatus(next);
        setPage(1);
    };
    const r = summary.data?.requests;
    // Sin ninguna solicitud todavía, cuatro ceros y los filtros no dicen nada: basta con cómo empezar (0.84.0).
    const never = status === '' && !list.isPlaceholderData && list.data?.data.length === 0;

    return (
        <div className="igr:space-y-4">
            {never ? null : summary.isPending || list.isPending ? (
                <StatGrid>
                    {[0, 1, 2, 3].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
            ) : r ? (
                <StatGrid>
                    <StatCard label={t('reviews.requests.kpi.scheduled')} value={fmt.number(r.scheduled)} hint={t('reviews.requests.kpi.scheduledHint')} icon={CalendarClock} />
                    <StatCard label={t('reviews.requests.kpi.sent')} value={fmt.number(r.sent)} hint={t('reviews.requests.kpi.inDays', { count: r.days })} icon={Send} />
                    <StatCard
                        label={t('reviews.summary.completion')}
                        value={fmt.percent(r.completion_rate, 0)}
                        hint={r.sent > 0 ? t('reviews.requests.kpi.completedOf', { count: r.completed, sent: fmt.number(r.sent) }) : t('reviews.hero.noRequests')}
                        help={t('reviews.summary.completionHelp')}
                        icon={CheckCircle2}
                    />
                    <StatCard label={t('reviews.requests.kpi.skipped')} value={fmt.number(r.skipped)} hint={t('reviews.requests.kpi.skippedHint')} icon={SkipForward} />
                </StatGrid>
            ) : null}
            {never ? null : (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2">
                    <ChipGroup label={t('reviews.requests.status')} scroll className="igr:min-w-0">
                        <Chip pressed={status === ''} onClick={() => pick('')}>
                            {t('reviews.requests.any')}
                        </Chip>
                        {STATUSES.map((s) => (
                            <Chip key={s} pressed={status === s} onClick={() => pick(status === s ? '' : s)}>
                                {t(`reviews.requests.statuses.${s}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                    <p className="igr:max-w-xl igr:text-caption igr:text-muted-foreground">{t('reviews.requests.hint')}</p>
                </div>
            )}
            <StaleLine query={list} />
            {blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <div className="igr:space-y-2" aria-hidden>
                    <Skeleton className="igr:h-9" />
                    {[0, 1, 2, 3, 4, 5].map((i) => (
                        <Skeleton key={i} className="igr:h-11" />
                    ))}
                </div>
            ) : list.data.data.length === 0 ? (
                <EmptyState
                    icon={Send}
                    title={status === '' ? t('reviews.requests.emptyTitle') : t('reviews.requests.emptyStatus', { status: t(`reviews.requests.statuses.${status}`) })}
                    description={status === '' ? t('reviews.requests.emptyDescription') : undefined}
                    action={
                        status === '' && onSettings ? (
                            <Button onClick={onSettings}>{t('reviews.start.action')}</Button>
                        ) : status !== '' ? (
                            <Button variant="outline" onClick={() => pick('')}>
                                {t('reviews.requests.seeAll')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <>
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('reviews.requests.order')}</TH>
                                <TH>{t('reviews.requests.status')}</TH>
                                <TH>{t('reviews.requests.channel')}</TH>
                                <TH>{t('reviews.requests.scheduled')}</TH>
                                <TH>{t('reviews.requests.sent')}</TH>
                                <TH>{t('reviews.requests.completed')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {list.data.data.map((row) => {
                                const Icon = row.channel ? CHANNEL_ICON[row.channel] : null;
                                return (
                                    <TR key={row.id}>
                                        <TD className="igr:whitespace-nowrap">
                                            <Link className="igr:font-medium igr:hover:underline" to={`/w/${workspace.id}/contactos/${row.contact_id}`}>
                                                #{row.order.number}
                                            </Link>
                                            {row.products > 0 ? (
                                                <span className="igr:ml-1 igr:text-caption igr:text-muted-foreground">{t('reviews.requests.products', { count: row.products })}</span>
                                            ) : null}
                                        </TD>
                                        <TD className="igr:whitespace-nowrap">
                                            <Badge
                                                variant={
                                                    row.status === 'completed'
                                                        ? 'success'
                                                        : row.status === 'skipped' || row.status === 'expired'
                                                          ? 'outline'
                                                          : row.status === 'sent'
                                                            ? 'info'
                                                            : 'secondary'
                                                }
                                            >
                                                {t(`reviews.requests.statuses.${row.status}`)}
                                            </Badge>
                                            {row.skip_reason ? (
                                                <span className="igr:ml-1.5 igr:text-caption igr:text-muted-foreground">
                                                    {i18n.exists(`reviews.requests.reasons.${row.skip_reason}`) ? t(`reviews.requests.reasons.${row.skip_reason}`) : t('reviews.requests.reasons.other')}
                                                </span>
                                            ) : null}
                                        </TD>
                                        <TD className="igr:whitespace-nowrap">
                                            {row.channel && Icon ? (
                                                <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                                    <Icon className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                                                    {t(`reviews.channels.${row.channel}`)}
                                                </span>
                                            ) : (
                                                '—'
                                            )}
                                        </TD>
                                        <TD className="igr:whitespace-nowrap igr:tabular-nums">{when(row.scheduled_for)}</TD>
                                        <TD className="igr:whitespace-nowrap igr:tabular-nums">{when(row.sent_at)}</TD>
                                        <TD className="igr:whitespace-nowrap igr:tabular-nums">{when(row.completed_at)}</TD>
                                    </TR>
                                );
                            })}
                        </TBody>
                    </Table>
                    <Pager page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} />
                </>
            )}
        </div>
    );
}
