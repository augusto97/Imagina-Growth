import { ArrowDownRight, ArrowRight, ArrowUpRight, LayoutGrid, Minus, Target } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { changeTone } from '@/components/ui/stat-card';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatPercent } from '@/lib/format';
import { GOAL_STYLE, statusBadge } from './presentation';
import { LazyStrategyShowcase } from './showcase/lazy';
import type { StrategyCatalog, StrategyGoal, StrategyRequirement, StrategySummary } from './types';

/*
 * Piezas del catálogo de Estrategias (0.61.0): la cifra del mes con su contexto, por dónde empezar cuando todavía no hay
 * ninguna prendida, lo que frena a varias dicho una sola vez y la columna de objetivos del escritorio grande.
 */

/** «Generaron este mes» como cifra principal, con el cambio, y debajo cuántas trabajan y cuántas están listas. */
export function MonthSummary({ revenue, change, on, ready, className }: { revenue: string; change: number | null; on: number; ready: number; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tone = changeTone(change);
    const Arrow = tone === 'flat' ? Minus : (change ?? 0) > 0 ? ArrowUpRight : ArrowDownRight;
    return (
        <Card className={cn('igr:hero-surface igr:flex igr:flex-col igr:p-5', className)}>
            <div className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium igr:text-muted-foreground">
                {t('strategies.page.generated')}
                <HelpTip content={t('strategies.page.generatedHelp')} label={t('strategies.page.generated')} />
            </div>
            <p className="igr:mt-2 igr:truncate igr:text-hero igr:font-semibold igr:tracking-tight igr:text-foreground igr:tabular-nums" title={revenue}>
                {revenue}
            </p>
            <p className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-0.5 igr:text-caption igr:text-muted-foreground">
                {change !== null ? (
                    <>
                        <span
                            className={cn(
                                'igr:inline-flex igr:items-center igr:gap-0.5 igr:rounded-full igr:px-1.5 igr:py-0.5 igr:font-medium igr:tabular-nums',
                                tone === 'good' && 'igr:bg-success/10 igr:text-success',
                                tone === 'bad' && 'igr:bg-destructive/10 igr:text-destructive',
                                tone === 'flat' && 'igr:bg-muted igr:text-muted-foreground',
                            )}
                        >
                            <Arrow className="igr:size-3.5" aria-hidden />
                            {`${change > 0 ? '+' : ''}${formatPercent(change, workspace.locale)}`}
                        </span>
                        <span>{t('strategies.page.vsPrevious')}</span>
                    </>
                ) : (
                    <span>{t('strategies.page.generatedHint')}</span>
                )}
            </p>
            <dl className="igr:mt-auto igr:grid igr:grid-cols-2 igr:gap-3 igr:border-t igr:border-border/70 igr:pt-4 igr:max-xl:mt-5">
                <div className="igr:min-w-0">
                    <dt className="igr:text-caption igr:text-muted-foreground">{t('strategies.page.on')}</dt>
                    <dd className="igr:mt-0.5 igr:flex igr:items-baseline igr:gap-1.5">
                        <span className="igr:text-figure igr:font-semibold igr:text-foreground igr:tabular-nums">{formatNumber(on, workspace.locale)}</span>
                        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-success">
                            <span aria-hidden className="igr:size-1.5 igr:rounded-full igr:bg-success" />
                            {t('strategies.page.working')}
                        </span>
                    </dd>
                </div>
                <div className="igr:min-w-0">
                    <dt className="igr:text-caption igr:text-muted-foreground">{t('strategies.page.ready')}</dt>
                    <dd className="igr:mt-0.5 igr:flex igr:items-baseline igr:gap-1.5">
                        <span className="igr:text-figure igr:font-semibold igr:text-foreground igr:tabular-nums">{formatNumber(ready, workspace.locale)}</span>
                        <span className="igr:truncate igr:text-caption igr:text-muted-foreground">{t('strategies.page.oneClick')}</span>
                    </dd>
                </div>
            </dl>
        </Card>
    );
}

/** Sin ninguna prendida: la primera recomendada, con su maqueta, lo que se gana y el botón (en lugar de una tabla vacía). */
export function StartHere({ strategy, to }: { strategy: StrategySummary; to: string }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:grid igr:min-w-0 igr:overflow-hidden igr:md:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
            <div className="igr:border-b igr:md:order-2 igr:md:border-b-0 igr:md:border-l">
                <LazyStrategyShowcase strategy={strategy} className="igr:h-full" />
            </div>
            <div className="igr:flex igr:min-w-0 igr:flex-col igr:p-5">
                <p className="igr:text-caption igr:font-semibold igr:tracking-wide igr:text-brand-soft-foreground igr:uppercase">{t('strategies.start.kicker')}</p>
                <h2 className="igr:mt-1 igr:text-section igr:font-semibold igr:tracking-tight igr:text-foreground">{strategy.name}</h2>
                <div className="igr:mt-1.5">
                    <Badge variant={statusBadge(strategy.status)}>{t(`strategies.status.${strategy.status}`)}</Badge>
                </div>
                <p className="igr:mt-3 igr:text-support igr:text-muted-foreground">{strategy.promise}</p>
                {strategy.potential ? (
                    <p className="igr:mt-3 igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-brand-soft/70 igr:px-3 igr:py-2 igr:text-support igr:text-foreground">
                        <Target className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                        <span className="igr:min-w-0">{strategy.potential.summary}</span>
                    </p>
                ) : null}
                <div className="igr:mt-auto igr:pt-4">
                    <Button asChild>
                        <Link to={to}>
                            {t('strategies.start.action')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                </div>
            </div>
        </Card>
    );
}

/** Lo que frena a varias estrategias, una sola vez y con el botón que lo resuelve. */
export function BlockerBanner({ blocker, base }: { blocker: { requirement: StrategyRequirement; count: number }; base: string }) {
    const { t } = useTranslation();
    const { requirement, count } = blocker;
    return (
        <section
            aria-label={t('strategies.blocker.label')}
            className="igr:mt-4 igr:flex igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:border-warning/20 igr:bg-warning/7 igr:px-4 igr:py-3 igr:sm:flex-row igr:sm:items-center"
        >
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:items-start igr:gap-3">
                <span className="igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-lg igr:bg-warning/15 igr:text-sm igr:font-semibold igr:text-warning igr:tabular-nums">{count}</span>
                <div className="igr:min-w-0">
                    <p className="igr:text-support igr:font-medium igr:text-foreground">{t('strategies.blocker.title', { count, what: requirement.label })}</p>
                    <p className="igr:text-caption igr:text-muted-foreground">{requirement.hint ?? t('strategies.blocker.body')}</p>
                </div>
            </div>
            {requirement.to && requirement.action ? (
                <Button asChild size="sm" className="igr:shrink-0 igr:max-sm:w-full">
                    <Link to={`${base}/${requirement.to}`}>
                        {requirement.action}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            ) : null}
        </section>
    );
}

/** Los objetivos en una columna (escritorio grande), cada uno con cuántas estrategias tiene con los filtros. */
export function GoalRail({
    goals,
    counts,
    value,
    onChange,
}: {
    goals: StrategyCatalog['goals'];
    counts: Record<StrategyGoal | 'all', number>;
    value: StrategyGoal | 'all';
    onChange: (goal: StrategyGoal | 'all') => void;
}) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const items: { key: StrategyGoal | 'all'; name: string }[] = [{ key: 'all', name: t('strategies.filters.allGoals') }, ...goals.map((g) => ({ key: g.key, name: g.name }))];
    return (
        <nav aria-label={t('strategies.filters.goal')} className="igr:hidden igr:xl:block">
            <ul className="igr:sticky igr:top-4 igr:space-y-0.5">
                {items.map((g) => {
                    const Icon = g.key === 'all' ? LayoutGrid : GOAL_STYLE[g.key].icon;
                    const active = value === g.key;
                    return (
                        <li key={g.key}>
                            <button
                                type="button"
                                aria-current={active ? 'true' : undefined}
                                onClick={() => onChange(g.key)}
                                className={cn(
                                    'igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:rounded-lg igr:px-2.5 igr:py-1.5 igr:text-left igr:text-support igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40',
                                    active ? 'igr:bg-card igr:font-medium igr:text-foreground igr:shadow-xs igr:ring-1 igr:ring-border' : 'igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                                )}
                            >
                                <Icon className={cn('igr:size-4 igr:shrink-0', active ? 'igr:text-primary' : null)} aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1 igr:truncate">{g.name}</span>
                                <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{formatNumber(counts[g.key], locale)}</span>
                            </button>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
