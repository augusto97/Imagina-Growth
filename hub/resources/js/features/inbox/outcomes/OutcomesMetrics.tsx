import { Flag } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Card } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { SkeletonCard } from '@/components/ui/skeleton';
import { TOUCH_TALL } from '@/components/ui/touch';
import { COLOR_DOT } from '@/features/boards/logic';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { daySpan, formatNumber, formatPercent } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { type ListFilters, useInboxSettings } from '../api';
import type { MetricsPeriod } from '../metricsPeriod';
import { useOutcomeStats } from './api';
import { OUTCOMES_CARD } from './OutcomesCard';
import { OutcomeDot } from './OutcomeDot';
import { type OutcomeBar, type StatsBy, statFilters, statRows } from './outcomes';
import type { OutcomeStats } from './types';

const TOUCHED = 'igr:rounded-md igr:outline-none igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring';

/**
 * «Cómo terminaron los chats» en Métricas (0.88.0, docs/diseno/equipo-en-orden.md §4): cuántos y qué parte, juntos, por quién los cerró o por
 * canal. Cada cifra abre esos mismos chats en la lista (`onShow`): las dos salen de la misma consulta del hub.
 */
export function OutcomesMetrics({ period, onShow }: { period: MetricsPeriod; onShow: (filters: Partial<ListFilters>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const stats = useOutcomeStats(workspace.id, period);
    const mode = useInboxSettings(workspace.id).data?.close?.mode;
    const seesAll = useCan('viewAllContacts');
    const canManage = useCan('manageInbox');
    const [picked, setPicked] = useState<StatsBy>('all');

    const data = stats.data;
    // Con uno solo no hay nada que comparar.
    const sides = { people: data?.people.length ?? 0, channels: data?.channels.length ?? 0 };
    const views = (['all', 'people', 'channels'] as const).filter((v) => v === 'all' || sides[v] > 1);
    const by = views.includes(picked) ? picked : 'all';
    const late = data?.since && data.since > data.from ? t('closeChat.stats.since', { day: daySpan(data.since, data.since, workspace.locale).to }) : null;

    return (
        <section className="igr:space-y-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2">
                <h3 className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                    <Flag className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                    {t('closeChat.stats.title')}
                    <HelpTip content={t('closeChat.stats.help')} label={t('closeChat.stats.title')} />
                    {data?.total ? <span className="igr:font-normal igr:text-muted-foreground igr:tabular-nums">{t('closeChat.stats.chats', { count: data.total, formatted: formatNumber(data.total, workspace.locale) })}</span> : null}
                </h3>
                {views.length > 1 ? <SegmentedControl size="sm" label={t('closeChat.stats.view')} value={by} onChange={setPicked} options={views.map((v) => ({ value: v, label: t(`closeChat.stats.by.${v}`) }))} /> : null}
            </div>
            {blockedByError(stats) ? (
                <ErrorState error={stats.error} onRetry={() => void stats.refetch()} />
            ) : data === undefined ? (
                <SkeletonCard lines={5} />
            ) : (
                <>
                    <StaleLine query={stats} />
                    <Card className="igr:overflow-hidden">
                        {data.total === 0 ? (
                            // Antes de la 0.88.0 nadie decía cómo terminaba un chat: ahí «no se cerró ninguno» sería mentira.
                            <p className="igr:p-4 igr:text-support igr:text-muted-foreground igr:sm:p-5">{t(data.since === null || data.since > data.to ? 'closeChat.stats.starting' : 'closeChat.stats.empty')}</p>
                        ) : by === 'all' ? (
                            <Everyone stats={data} onShow={onShow} />
                        ) : (
                            <Compared stats={data} by={by} onShow={onShow} />
                        )}
                    </Card>
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {[seesAll ? null : t('closeChat.stats.mine'), by === 'people' ? t('closeChat.stats.peopleHelp') : null, late, data.total > 0 ? t('closeChat.stats.notSales') : null].filter(Boolean).join(' ')}
                        {mode === 'skip' && canManage ? (
                            <>
                                {' '}
                                {t('closeChat.stats.skipped')}{' '}
                                <Link to={`/w/${workspace.id}/bandeja?tab=ajustes#${OUTCOMES_CARD}`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                    {t('closeChat.stats.skippedLink')}
                                </Link>
                            </>
                        ) : null}
                    </p>
                </>
            )}
        </section>
    );
}

function useWords(stats: OutcomeStats) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const nameOf = (outcome: string | null) => (outcome === null ? t('closeChat.noResult') : (stats.outcomes.find((o) => o.key === outcome)?.name ?? outcome));
    return {
        n: (v: number) => formatNumber(v, workspace.locale),
        share: (v: number) => formatPercent(v, workspace.locale),
        nameOf,
        /** Para el lector de pantalla: «Cotizado: 12 chats, 27 %. Ver esos chats». */
        spoken: (b: OutcomeBar, whose = '') => t('closeChat.stats.see', { what: whose ? `${whose}, ${nameOf(b.outcome)}` : nameOf(b.outcome), count: b.chats, formatted: formatNumber(b.chats, workspace.locale), share: formatPercent(b.share, workspace.locale) }),
        /** Los que no dicen cómo terminaron van en gris claro, sin parecer uno más de la lista. */
        fill: (outcome: string | null) => (outcome === null ? 'igr:bg-border-strong' : COLOR_DOT[stats.outcomes.find((o) => o.key === outcome)?.color ?? 'gray']),
    };
}

function Dot({ stats, outcome }: { stats: OutcomeStats; outcome: string | null }) {
    if (outcome === null) return <span aria-hidden className="igr:size-2 igr:shrink-0 igr:rounded-full igr:border igr:border-muted-foreground/60" />;
    return <OutcomeDot color={stats.outcomes.find((o) => o.key === outcome)?.color ?? 'gray'} />;
}

/** Todos juntos: una fila por resultado, en el orden de la lista del negocio. */
function Everyone({ stats, onShow }: { stats: OutcomeStats; onShow: (filters: Partial<ListFilters>) => void }) {
    const { n, share, nameOf, spoken, fill } = useWords(stats);
    const [row] = statRows(stats, 'all');
    if (!row) return null;
    return (
        <ul className="igr:p-1.5">
            {row.bars.map((b) => (
                <li key={b.outcome ?? '-'}>
                    <button
                        type="button"
                        onClick={() => onShow(statFilters(stats, 'all', '', b.outcome))}
                        aria-label={spoken(b)}
                        className={cn(
                            TOUCHED,
                            TOUCH_TALL,
                            'igr:grid igr:w-full igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-3 igr:gap-y-1.5 igr:px-2.5 igr:py-2 igr:text-left igr:text-support igr:sm:grid-cols-[minmax(0,12rem)_minmax(0,1fr)_7rem] igr:sm:gap-x-4 igr:sm:px-3.5',
                        )}
                    >
                        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2.5">
                            <Dot stats={stats} outcome={b.outcome} />
                            <span className={cn('igr:truncate', b.outcome === null && 'igr:text-muted-foreground')}>{nameOf(b.outcome)}</span>
                        </span>
                        <span className="igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted igr:max-sm:order-last igr:max-sm:col-span-2">
                            <span className={cn('igr:block igr:h-full igr:rounded-full', fill(b.outcome))} style={{ width: `max(${b.share * 100}%, 0.375rem)` }} />
                        </span>
                        <span className="igr:text-right igr:tabular-nums">
                            <span className="igr:font-semibold">{n(b.chats)}</span> <span className="igr:text-muted-foreground">· {share(b.share)}</span>
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}

/** Por persona o por canal: una fila de cada uno con su barra y sus resultados. */
function Compared({ stats, by, onShow }: { stats: OutcomeStats; by: 'people' | 'channels'; onShow: (filters: Partial<ListFilters>) => void }) {
    const { t } = useTranslation();
    const { n, share, nameOf, spoken, fill } = useWords(stats);
    const label = (id: string) =>
        by === 'channels' ? t(`inbox.channel.${id}`) : ['ai', 'system', 'flow'].includes(id) ? t(`closeChat.stats.${id}`) : (stats.people.find((p) => p.id === id)?.name ?? t('closeChat.stats.gone'));
    return (
        <ul className="igr:divide-y">
            {statRows(stats, by).map((row) => (
                <li key={row.id} className="igr:px-4 igr:py-3 igr:sm:px-5">
                    <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                        <span className="igr:min-w-0 igr:truncate igr:text-support igr:font-medium">{label(row.id)}</span>
                        <button type="button" onClick={() => onShow(statFilters(stats, by, row.id))} className={cn(TOUCHED, TOUCH_TALL, 'igr:-mr-1.5 igr:shrink-0 igr:px-1.5 igr:py-0.5 igr:text-support igr:tabular-nums')} aria-label={t('closeChat.stats.seeAll', { what: label(row.id), count: row.chats, formatted: n(row.chats) })}>
                            {t('closeChat.stats.chats', { count: row.chats, formatted: n(row.chats) })}
                        </button>
                    </div>
                    <div aria-hidden className="igr:mt-2 igr:flex igr:h-2 igr:gap-0.5 igr:overflow-hidden igr:rounded-full">
                        {row.bars.map((b) => (
                            <span key={b.outcome ?? '-'} className={cn('igr:h-full igr:min-w-1', fill(b.outcome))} style={{ flexGrow: b.chats, flexBasis: 0 }} />
                        ))}
                    </div>
                    <ul className="igr:-mx-1.5 igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-x-1">
                        {row.bars.map((b) => (
                            <li key={b.outcome ?? '-'}>
                                <button
                                    type="button"
                                    onClick={() => onShow(statFilters(stats, by, row.id, b.outcome))}
                                    aria-label={spoken(b, label(row.id))}
                                    className={cn(TOUCHED, TOUCH_TALL, 'igr:flex igr:items-center igr:gap-1.5 igr:px-1.5 igr:py-1 igr:text-caption')}
                                >
                                    <Dot stats={stats} outcome={b.outcome} />
                                    <span className="igr:text-muted-foreground">{nameOf(b.outcome)}</span>
                                    <span className="igr:font-medium igr:tabular-nums">
                                        {n(b.chats)} <span className="igr:font-normal igr:text-muted-foreground">({share(b.share)})</span>
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                </li>
            ))}
        </ul>
    );
}
