import { ArrowRight, Lightbulb, Mail, Megaphone, MessageCircle, MessagesSquare, Workflow } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { IconTile } from '@/components/ui/icon-tile';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Sparkline } from '@/components/ui/stat-card';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber, formatRelative } from '@/lib/format';
import { useSegmentMembers } from './api';
import { isComputing, isSlow } from './computing';
import { explain, lookOf } from './look';
import { ComputingLabel, TrendChange, type UseMode } from './SegmentList';
import type { SegmentSummary } from './types';

/** Cuántas personas se ven en la vista previa del panel. */
const PEEK_PEOPLE = 5;

/**
 * El panel de al lado de la lista de grupos (0.61.0, a lo Klaviyo): el grupo elegido en grande, qué hacer con él, su
 * alcance por canal, quiénes entran (las primeras personas) y las acciones. Así se entiende un grupo sin abrirlo.
 */
export function SegmentPeek({
    segment,
    showValue,
    onUse,
    canManage,
    canOneByOne,
    now,
}: {
    segment: SegmentSummary;
    showValue: boolean;
    onUse: ((segment: SegmentSummary, mode: UseMode) => void) | null;
    canManage: boolean;
    canOneByOne: boolean;
    now: number;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const look = lookOf(segment);
    const { what, todo } = explain(t, segment);
    const pending = isComputing(segment);
    const members = useSegmentMembers(workspace.id, segment.id, 1, segment.last_computed_at);
    const people = (members.data?.data ?? []).slice(0, PEEK_PEOPLE);
    const total = segment.member_count;
    const empty = !pending && total === 0;
    const detail = `/w/${workspace.id}/segmentos/${segment.id}`;
    const share = (n: number | undefined) => (total > 0 ? Math.round(((n ?? 0) / total) * 100) : 0);

    return (
        <Card className="igr:overflow-hidden" aria-label={t('segments.peek.label', { name: segment.name })} role="region">
            <div className="igr:space-y-4 igr:p-5">
                <div className="igr:flex igr:items-start igr:gap-3">
                    <IconTile icon={look.icon} tone={look.tone} />
                    <div className="igr:min-w-0 igr:flex-1">
                        <h2 className="igr:text-section igr:leading-6 igr:font-semibold igr:tracking-tight">
                            <Link to={detail} className="igr:outline-none igr:hover:underline igr:focus-visible:underline">
                                {segment.name}
                            </Link>
                        </h2>
                        {what ? <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{what}</p> : null}
                    </div>
                    {segment.kind === 'static' ? <Badge variant="outline">{t('segments.badges.static')}</Badge> : null}
                </div>

                <div className="igr:flex igr:items-end igr:justify-between igr:gap-3">
                    <div>
                        {pending ? (
                            <>
                                <Skeleton className="igr:h-9 igr:w-24" />
                                <ComputingLabel slow={isSlow(segment, now)} className="igr:mt-2" />
                            </>
                        ) : (
                            <>
                                <p className="igr:text-figure igr:leading-none igr:font-semibold igr:tabular-nums">{formatNumber(total, workspace.locale)}</p>
                                <p className="igr:mt-1.5 igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                                    {t('segments.list.people', { count: total })}
                                    <TrendChange segment={segment} />
                                </p>
                            </>
                        )}
                    </div>
                    {!pending && (segment.trend?.points.length ?? 0) > 1 ? <Sparkline values={segment.trend?.points ?? []} className="igr:h-10 igr:w-32" /> : null}
                </div>
                {pending && isSlow(segment, now) ? <p className="igr:text-caption igr:text-muted-foreground">{t('segments.computingSlow')}</p> : null}

                {todo ? (
                    <p className="igr:flex igr:gap-2 igr:rounded-lg igr:bg-brand-soft/60 igr:px-3 igr:py-2.5 igr:text-support igr:text-brand-soft-foreground">
                        <Lightbulb className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                        <span>{t('segments.list.todo', { action: todo })}</span>
                    </p>
                ) : null}

                {!pending ? (
                    <dl className="igr:space-y-2.5">
                        <ReachBar icon={MessageCircle} tone="igr:bg-success-icon" label={t('segments.peek.whatsapp')} value={segment.channel_counts.whatsapp ?? 0} share={share(segment.channel_counts.whatsapp)} />
                        <ReachBar icon={Mail} tone="igr:bg-info-icon" label={t('segments.peek.email')} value={segment.channel_counts.email ?? 0} share={share(segment.channel_counts.email)} />
                        {showValue ? (
                            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:pt-1 igr:text-support">
                                <dt className="igr:text-muted-foreground">{t('segments.peek.value')}</dt>
                                <dd className="igr:font-medium igr:tabular-nums">{formatMoney(segment.revenue_ws, workspace.currency, workspace.locale)}</dd>
                            </div>
                        ) : null}
                    </dl>
                ) : null}
            </div>

            <div className="igr:border-t igr:px-5 igr:py-4">
                <div className="igr:mb-2 igr:flex igr:items-center igr:justify-between igr:gap-2">
                    <h3 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('segments.peek.who')}</h3>
                    {!pending && total > 0 ? (
                        <Link to={detail} className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-primary igr:hover:underline">
                            {t('segments.peek.seeAll', { count: total, formatted: formatNumber(total, workspace.locale) })}
                            <ArrowRight className="igr:size-3.5" aria-hidden />
                        </Link>
                    ) : null}
                </div>
                {pending || members.isPending ? (
                    <div className="igr:space-y-2">
                        {Array.from({ length: 3 }, (_, i) => (
                            <Skeleton key={i} className="igr:h-9" />
                        ))}
                    </div>
                ) : people.length === 0 ? (
                    <p className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-3 igr:text-support igr:text-muted-foreground">{t(empty ? 'segments.peek.nobody' : 'segments.peek.noPeople')}</p>
                ) : (
                    <ul className="igr:-mx-2 igr:space-y-0.5">
                        {people.map((c) => (
                            <li key={c.id}>
                                <Link
                                    to={`/w/${workspace.id}/contactos/${c.id}`}
                                    className="igr:flex igr:items-center igr:gap-2.5 igr:rounded-lg igr:px-2 igr:py-1.5 igr:outline-none igr:hover:bg-accent igr:focus-visible:bg-accent"
                                >
                                    <Avatar name={c.name} seed={c.id} size="sm" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:truncate igr:text-support igr:font-medium">{c.name}</span>
                                        <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">
                                            {[c.city, c.last_seen_at ? t('segments.peek.seen', { when: formatRelative(c.last_seen_at, workspace.locale) }) : null].filter(Boolean).join(' · ') || '—'}
                                        </span>
                                    </span>
                                    {showValue && c.orders_count > 0 ? (
                                        <span className="igr:shrink-0 igr:text-caption igr:tabular-nums igr:text-muted-foreground">{formatMoney(c.revenue_total_ws, workspace.currency, workspace.locale)}</span>
                                    ) : null}
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            {onUse && (canManage || (canOneByOne && !empty)) ? (
                // Una acción llena y las demás en «…» (0.84.0); con el grupo vacío, solo lo que sí se puede.
                <div className="igr:flex igr:items-center igr:gap-2 igr:border-t igr:px-5 igr:py-3">
                    {!canManage ? (
                        <Button size="sm" onClick={() => onUse(segment, 'oneByOne')} disabled={pending}>
                            <MessagesSquare />
                            {t('segments.peek.oneByOne')}
                        </Button>
                    ) : empty ? (
                        <Button size="sm" variant="outline" onClick={() => onUse(segment, 'flow')}>
                            <Workflow />
                            {t('segments.list.automate')}
                        </Button>
                    ) : (
                        <>
                            <Button size="sm" onClick={() => onUse(segment, 'campaign')} disabled={pending}>
                                <Megaphone />
                                {t('segments.list.sendCampaign')}
                            </Button>
                            <MoreMenu label={t('segments.table.use', { name: segment.name })} size="sm">
                                <DropdownMenuItem onSelect={() => onUse(segment, 'flow')}>
                                    <Workflow />
                                    {t('segments.list.automate')}
                                </DropdownMenuItem>
                                {canOneByOne ? (
                                    <DropdownMenuItem onSelect={() => onUse(segment, 'oneByOne')} disabled={pending}>
                                        <MessagesSquare />
                                        {t('segments.peek.oneByOne')}
                                    </DropdownMenuItem>
                                ) : null}
                            </MoreMenu>
                        </>
                    )}
                </div>
            ) : null}
        </Card>
    );
}

export function ReachBar({ icon: Icon, tone, label, value, share }: { icon: typeof Mail; tone: string; label: string; value: number; share: number }) {
    const { workspace } = useWorkspace();
    return (
        <div className="igr:grid igr:grid-cols-[1fr_auto] igr:items-center igr:gap-x-2 igr:text-support">
            <dt className="igr:flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                <Icon className="igr:size-3.5" aria-hidden />
                {label}
            </dt>
            <dd className="igr:tabular-nums">
                <span className="igr:font-medium">{formatNumber(value, workspace.locale)}</span>
                <span className="igr:ml-1.5 igr:text-caption igr:text-muted-foreground">{share}%</span>
            </dd>
            <dd className="igr:col-span-2 igr:mt-1 igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                <div className={`igr:h-full igr:rounded-full ${tone}`} style={{ width: `${Math.min(100, share)}%` }} />
            </dd>
        </div>
    );
}
