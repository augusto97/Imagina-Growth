import { ArrowDownRight, ArrowRight, ArrowUpRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatPercent } from '@/lib/format';
import { nextFix } from '@/features/strategies/api';
import { statusBadge, strategyStyle, workLine } from '@/features/strategies/presentation';
import { ResultLine } from '@/features/strategies/StrategyCard';
import type { Home } from './types';

/*
 * «Tus estrategias» (docs/diseno/rediseno-v2.md §5.4): las prendidas con lo que lograron este mes y las 2 o 3 que
 * conviene prender después, cada una a un clic de su detalle. Desde la 0.15.0 (investigación de competencia #14) las
 * activas van de la que más generó a la que menos, con la flecha del cambio frente al mes anterior.
 */

/** La flecha del cambio de una estrategia frente al mes anterior (sin flecha si el mes anterior fue 0). */
export function ChangeArrow({ pct }: { pct: number | null | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (pct === null || pct === undefined || pct === 0) {
        return null;
    }
    const up = pct > 0;
    const Arrow = up ? ArrowUpRight : ArrowDownRight;
    const value = formatPercent(Math.abs(pct) / 100, workspace.locale, 0);
    return (
        <span
            className={
                up
                    ? 'igr:inline-flex igr:shrink-0 igr:items-center igr:text-caption igr:font-medium igr:text-success igr:tabular-nums'
                    : 'igr:inline-flex igr:shrink-0 igr:items-center igr:text-caption igr:font-medium igr:text-destructive igr:tabular-nums'
            }
        >
            <Arrow className="igr:size-3.5" aria-hidden />
            <span aria-hidden>{value}</span>
            <span className="igr:sr-only">{t(up ? 'home.strategies.changeUp' : 'home.strategies.changeDown', { pct: value })}</span>
        </span>
    );
}

const ACTIVE_ROWS = 5;

export function HomeStrategies({ home, base }: { home: Pick<Home, 'strategies' | 'workspace'>; base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { active, suggested } = home.strategies;
    const currency = home.workspace.currency;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                className="igr:sm:pb-4"
                title={t('home.strategies.title')}
                description={workLine(active, t, workspace.locale) || t('home.strategies.noneActive')}
                action={
                    <Button asChild variant="ghost" size="sm" className="igr:-mr-2">
                        <Link to={`${base}/estrategias`}>
                            {t('home.strategies.all')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                }
            />

            {active.length > 0 ? (
                <ul className={CARD_ROWS}>
                    {active.slice(0, ACTIVE_ROWS).map((s) => {
                        const style = strategyStyle(s);
                        return (
                            <li key={s.key}>
                                <Link to={`${base}/estrategias/${s.key}`} className={cn(CARD_ROW, CARD_ROW_LINK)}>
                                    <IconTile icon={style.icon} tone={style.tone} size="sm" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:text-support igr:font-medium igr:text-foreground">{s.name}</span>
                                        <span className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                            {s.status === 'attention' && s.problems[0] ? s.problems[0].message : <ResultLine strategy={s} currency={currency} />}
                                        </span>
                                    </span>
                                    <ChangeArrow pct={s.change_pct} />
                                    {/* «Activa» no se repite en cada fila (v5): lo dice el encabezado; la etiqueta queda para lo que pide algo. */}
                                    {s.status === 'active' ? (
                                        <span className="igr:sr-only">{t(`strategies.status.${s.status}`)}</span>
                                    ) : (
                                        <Badge variant={statusBadge(s.status)} className="igr:shrink-0">
                                            {t(`strategies.status.${s.status}`)}
                                        </Badge>
                                    )}
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            ) : null}
            {active.length > ACTIVE_ROWS ? (
                <p className="igr:border-t igr:px-4 igr:py-2.5 igr:text-caption igr:text-muted-foreground igr:sm:px-5">{t('home.strategies.moreActive', { count: active.length - ACTIVE_ROWS })}</p>
            ) : null}

            {suggested.length > 0 ? (
                <>
                    <p className="igr:border-t igr:bg-muted/50 igr:px-4 igr:py-2 igr:text-caption igr:font-medium igr:text-muted-foreground igr:sm:px-5">{t('home.strategies.suggested')}</p>
                    <ul className={CARD_ROWS}>
                        {suggested.map((s) => {
                            const style = strategyStyle(s);
                            const fix = nextFix(s);
                            return (
                                <li key={s.key}>
                                    <Link to={`${base}/estrategias/${s.key}`} className={cn('igr:group', CARD_ROW, CARD_ROW_LINK)}>
                                        <IconTile icon={style.icon} tone={style.tone} size="sm" />
                                        <span className="igr:min-w-0 igr:flex-1">
                                            <span className="igr:block igr:text-support igr:font-medium igr:text-foreground">{s.name}</span>
                                            <span className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{s.potential?.headline ?? s.potential?.summary ?? s.promise}</span>
                                        </span>
                                        <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-primary">
                                            <span className="igr:max-sm:sr-only">{fix ? t('home.strategies.fix') : t('home.strategies.activate')}</span>
                                            <ArrowRight className="igr:size-3.5 igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                                        </span>
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </>
            ) : null}
        </Card>
    );
}
