import { ChevronRight, SlidersHorizontal } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { AsOf } from '@/components/AsOf';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Select } from '@/components/ui/input';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { FilterTabs } from '@/components/ui/tabs';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { CATEGORIES, type Insight, type InsightCategory, LIST_STATUSES, useInsights } from './api';
import type { InsightListStatus } from './api';
import { InsightActionButton, InsightOutcome, InsightTriage, actionedHint, useInsightFormatters } from './components';
import { daysLeft } from './facts';
import { InsightsEmpty } from './InsightsEmpty';
import { needsAttention, SEVERITIES, SeverityBadge } from './severity';
import { showSummary } from './watch';

/*
 * Recomendaciones (antes «hallazgos», inteligencia.md §5): cada una con el dinero en juego, por qué (la cuenta) y el
 * botón de su acción; posponer y descartar a la mano. Las pospuestas vuelven solas en la fecha elegida.
 */
export function InsightsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useInsightFormatters();
    const [search, setSearch] = useSearchParams();
    const raw = search.get('estado');
    const status: InsightListStatus = LIST_STATUSES.includes(raw as InsightListStatus) ? (raw as InsightListStatus) : 'open';
    const rawCategory = search.get('categoria') ?? '';
    const category = (CATEGORIES as readonly string[]).includes(rawCategory) ? (rawCategory as InsightCategory) : '';
    const severity = (SEVERITIES as readonly string[]).includes(search.get('severidad') ?? '') ? (search.get('severidad') ?? '') : '';
    const insights = useInsights(workspace.id, { status, category, severity });
    const base = `/w/${workspace.id}`;
    const setParam = (key: string, value: string) => {
        const next = new URLSearchParams(search);
        if (value === '' || (key === 'estado' && value === 'open')) next.delete(key);
        else next.set(key, value);
        setSearch(next, { replace: true });
    };
    const list = insights.data?.data ?? [];
    const summary = insights.data?.meta;

    return (
        <>
            <PageHeader
                title={t('insights.title')}
                description={
                    <>
                        {t('insights.description')} <AsOf at={summary?.checked_at} of="review" nightly />
                    </>
                }
                actions={
                    <Button asChild variant="outline">
                        <Link to={`${base}/hallazgos/ajustes`}>
                            <SlidersHorizontal />
                            {t('insights.settings.link')}
                        </Link>
                    </Button>
                }
            />
            {summary && showSummary(summary, status, list.length) ? (
                <Card className="igr:mb-5 igr:overflow-hidden">
                    <FigureStrip bleed className="igr:border-t-0">
                        <FigureItem
                            label={t('insights.summary.impactOpen')}
                            help={t('insights.summary.impactOpenHelp')}
                            value={summary.impact_open > 0 ? t('common.aboutStart', { amount: fmt.estimate(summary.impact_open) }) : fmt.money(summary.impact_open)}
                        />
                        <FigureItem
                            label={t('insights.summary.open')}
                            value={fmt.number(summary.open)}
                            hint={
                                CATEGORIES.filter((c) => summary.by_category[c] > 0)
                                    .map((c) => `${t(`insights.category.${c}`)} ${fmt.number(summary.by_category[c])}`)
                                    .join(' · ') || undefined
                            }
                        />
                        <FigureItem label={t('insights.summary.actionedMonth')} value={fmt.number(summary.actioned_month)} hint={actionedHint(summary, fmt.money, t)} />
                    </FigureStrip>
                </Card>
            ) : insights.isPending ? (
                <Skeleton className="igr:mb-5 igr:h-24 igr:rounded-xl" />
            ) : null}
            <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <FilterTabs
                    label={t('insights.filters.status')}
                    value={status}
                    onChange={(v) => setParam('estado', v)}
                    options={LIST_STATUSES.map((s) => ({
                        value: s,
                        label: t(`insights.tabs.${s}`),
                        count: s === 'snoozed' && summary?.snoozed ? fmt.number(summary.snoozed) : undefined,
                    }))}
                    className="igr:max-w-full"
                />
                <div className="igr:flex igr:w-full igr:gap-2 igr:sm:ml-auto igr:sm:w-auto">
                    <Select aria-label={t('insights.filters.category')} value={category} onChange={(e) => setParam('categoria', e.target.value)} className="igr:min-w-0 igr:flex-1 igr:sm:w-48 igr:sm:flex-none">
                        <option value="">{t('insights.filters.allCategories')}</option>
                        {CATEGORIES.map((c) => (
                            <option key={c} value={c}>
                                {t(`insights.category.${c}`)}
                            </option>
                        ))}
                    </Select>
                    <Select aria-label={t('insights.filters.severity')} value={severity} onChange={(e) => setParam('severidad', e.target.value)} className="igr:min-w-0 igr:flex-1 igr:sm:w-52 igr:sm:flex-none">
                        <option value="">{t('insights.filters.allSeverities')}</option>
                        {SEVERITIES.map((s) => (
                            <option key={s} value={s}>
                                {t(`insights.severity.${s}`)}
                            </option>
                        ))}
                    </Select>
                </div>
            </div>
            <StaleLine query={insights} />
            {blockedByError(insights) ? (
                <ErrorState error={insights.error} onRetry={() => void insights.refetch()} />
            ) : insights.isPending ? (
                <div className="igr:space-y-3">
                    {Array.from({ length: 4 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-36 igr:rounded-xl" />
                    ))}
                </div>
            ) : list.length === 0 && status === 'open' && category === '' && severity === '' ? (
                <InsightsEmpty base={base} />
            ) : list.length === 0 ? (
                <EmptyState
                    illustration="search"
                    title={t(`insights.empty.${status}`)}
                    description={status === 'open' ? t('insights.emptyFiltered') : undefined}
                    size="compact"
                />
            ) : (
                <ul className="igr:space-y-3">
                    {list.map((i) => (
                        <InsightCard key={i.id} insight={i} base={base} markNew={list.some((x) => x.status !== 'new')} />
                    ))}
                </ul>
            )}
        </>
    );
}

/**
 * Una recomendación: qué pasa, cuánto hay en juego, por qué (la cuenta), la acción y posponer o descartar. Lo que casi todas comparten no
 * se repite en cada una (0.84.0): cuándo se revisó va arriba, «Oportunidad» es lo normal y «Nueva» solo sale si hay otras que ya viste.
 */
function InsightCard({ insight: i, base, markNew }: { insight: Insight; base: string; markNew: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useInsightFormatters();
    const phone = useMedia(PHONE_QUERY);
    const open = i.status === 'new' || i.status === 'seen' || i.status === 'snoozed';
    const impact = i.impact !== null && Number(i.impact) > 0 ? Number(i.impact) : null;
    const left = open ? daysLeft(i, workspace.timezone) : null;
    return (
        <li>
            <Card className="igr:p-4 igr:sm:p-5">
                <div className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-4 igr:gap-y-3">
                    <div className="igr:min-w-0 igr:flex-1 igr:basis-72">
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            {needsAttention(i.severity) ? <SeverityBadge severity={i.severity} /> : null}
                            <span>{[t(`insights.category.${i.category}`), open ? '' : formatRelative(i.updated_at, workspace.locale)].filter(Boolean).join(' · ')}</span>
                            {i.status === 'new' && markNew ? <Badge variant="brand">{t('insights.new')}</Badge> : null}
                            {left !== null ? <Badge variant="outline">{t('insights.daysLeft', { count: left })}</Badge> : null}
                            {i.status === 'snoozed' && i.snoozed_until ? <Badge variant="outline">{t('insights.snoozedUntil', { date: formatDate(i.snoozed_until, workspace.locale, workspace.timezone) })}</Badge> : null}
                        </div>
                        <Link to={`${base}/hallazgos/${i.id}`} className="igr:mt-1.5 igr:block igr:text-body igr:font-semibold igr:text-foreground igr:outline-none igr:hover:text-primary igr:focus-visible:underline">
                            {i.title}
                        </Link>
                        {i.formula && open ? (
                            <p className="igr:mt-1 igr:line-clamp-2 igr:text-support igr:text-muted-foreground">
                                <span className="igr:font-medium igr:text-foreground/80">{t('insights.why')}</span> {i.formula.text}
                            </p>
                        ) : null}
                        <InsightOutcome insight={i} className="igr:mt-1 igr:text-support igr:text-muted-foreground" />
                    </div>
                    {impact !== null ? (
                        <div className="igr:shrink-0 igr:text-left igr:sm:text-right">
                            <p className="igr:text-caption igr:text-muted-foreground">{t('insights.impactShort')}</p>
                            <p className="igr:text-section igr:font-semibold igr:tabular-nums">{t('common.about', { amount: fmt.estimate(impact) })}</p>
                        </div>
                    ) : null}
                </div>
                <div className="igr:mt-4 igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:pt-3">
                    {/* En el celular la acción lleva su renglón: posponer, descartar y el detalle van juntos debajo, no repartidos. */}
                    {open ? (
                        <div className="igr:flex igr:w-full igr:flex-wrap igr:gap-2 igr:empty:hidden igr:sm:contents">
                            <InsightActionButton insight={i} className="igr:max-w-full igr:sm:max-w-md" />
                        </div>
                    ) : null}
                    <InsightTriage insight={i} compact={phone} />
                    <Button asChild size="sm" variant="ghost" className="igr:ml-auto">
                        <Link to={`${base}/hallazgos/${i.id}`}>
                            {t('insights.details')}
                            <ChevronRight />
                        </Link>
                    </Button>
                </div>
            </Card>
        </li>
    );
}
