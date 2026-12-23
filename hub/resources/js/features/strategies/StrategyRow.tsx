import { ArrowRight, CircleAlert, Clock, Lock, Target } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { CARD_ROW, CARD_ROW_LINK, CARD_ROWS } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { cn } from '@/lib/cn';
import { isOn, nextFix } from './api';
import { cardAction, hasAchieved, statusBadge, strategyStyle } from './presentation';
import { ResultLine } from './StrategyCard';
import type { RequirementKey, StrategyKey, StrategySummary } from './types';

/*
 * «Todas las estrategias» en filas (0.84.0, rediseño v5 §5): una tarjeta por objetivo y una fila por estrategia, en lugar de una
 * caja con borde por cada una (en el celular eran más de cinco pantallas). Cada fila dice qué hace, lo que hay en juego o lo
 * que le falta y su acción. La insignia queda para la que es distinta (prendida, por revisar, en pausa): «Lista para prender»
 * en catorce filas no decía nada que no dijera ya «Prender».
 */
export function StrategyList({
    strategies,
    currency,
    open,
    quietFix = null,
    showResults = false,
}: {
    strategies: StrategySummary[];
    currency: string;
    open: (key: StrategyKey) => string;
    /** El requisito que ya se dijo arriba del catálogo (`sharedBlocker`): si es el que le falta, no se repite. */
    quietFix?: RequirementKey | null;
    /** Con los filtros puestos, «Tus estrategias» no está arriba: lo que logró cada una se dice en su fila. */
    showResults?: boolean;
}) {
    return (
        <ul className={CARD_ROWS}>
            {strategies.map((s) => (
                <StrategyRow key={s.key} strategy={s} currency={currency} to={open(s.key)} quietFix={quietFix} showResults={showResults} />
            ))}
        </ul>
    );
}

function StrategyRow({ strategy, currency, to, quietFix, showResults }: { strategy: StrategySummary; currency: string; to: string; quietFix: RequirementKey | null; showResults: boolean }) {
    const { t } = useTranslation();
    const { icon, tone } = strategyStyle(strategy);
    const action = cardAction(strategy);
    const on = isOn(strategy.status);
    const detail = useRowDetail(strategy, currency, quietFix, showResults);
    return (
        <li>
            <Link to={to} className={cn('igr:group', CARD_ROW, CARD_ROW_LINK, 'igr:items-start igr:lg:items-center')}>
                <IconTile icon={icon} tone={action === 'soon' ? 'slate' : tone} size="sm" />
                <span className={cn('igr:grid igr:min-w-0 igr:flex-1 igr:gap-x-6 igr:gap-y-1 igr:lg:items-center', detail && 'igr:lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]')}>
                    <span className="igr:min-w-0">
                        <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-0.5">
                            <span className="igr:text-support igr:font-medium igr:text-foreground">{strategy.name}</span>
                            {on || strategy.status === 'paused' || action === 'soon' ? (
                                <Badge variant={statusBadge(strategy.status)}>{t(`strategies.status.${strategy.status}`)}</Badge>
                            ) : null}
                        </span>
                        <span className="igr:mt-0.5 igr:line-clamp-2 igr:text-support igr:text-muted-foreground">{strategy.promise}</span>
                    </span>
                    {detail ? <span className="igr:min-w-0 igr:text-caption igr:text-foreground">{detail}</span> : null}
                </span>
                {action === 'soon' ? null : (
                    <span className="igr:flex igr:shrink-0 igr:items-center igr:justify-end igr:gap-1 igr:text-support igr:font-medium igr:text-primary igr:lg:w-28">
                        {/* Las prendidas ya lo dicen con su insignia; en el celular basta la flecha (el texto queda para el lector). */}
                        {on ? null : <span className="igr:max-sm:sr-only">{t(`strategies.card.action.${action}`)}</span>}
                        <ArrowRight className="igr:size-3.5 igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                    </span>
                )}
            </Link>
        </li>
    );
}

/** Lo que dice la fila además de para qué sirve: el problema, lo que falta, lo que hay en juego o, con filtros, lo que logró. */
function useRowDetail(strategy: StrategySummary, currency: string, quietFix: RequirementKey | null, showResults: boolean): ReactNode {
    const { t } = useTranslation();
    const line = (icon: ReactNode, text: ReactNode) => (
        <span className="igr:flex igr:items-start igr:gap-1.5">
            {icon}
            <span className="igr:line-clamp-2 igr:min-w-0">{text}</span>
        </span>
    );
    const potential = strategy.potential ? line(<Target className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />, strategy.potential.summary) : null;
    switch (cardAction(strategy)) {
        case 'review':
            return strategy.problems[0] ? line(<CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />, strategy.problems[0].message) : null;
        case 'view':
            if (strategy.status === 'waiting') {
                return line(<Clock className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-info-icon" aria-hidden />, t('strategies.waTemplates.waitingLine'));
            }
            return showResults && hasAchieved(strategy) ? <ResultLine strategy={strategy} currency={currency} /> : null;
        case 'plan':
            return line(
                <Lock className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />,
                strategy.plans[0] ? t('strategies.card.inPlan', { plan: strategy.plans[0].name }) : t('strategies.status.not_in_plan'),
            );
        case 'fix': {
            const fix = nextFix(strategy);
            return fix && fix.key !== quietFix ? <span className="igr:line-clamp-2 igr:text-muted-foreground">{t('strategies.card.needs', { what: fix.label })}</span> : potential;
        }
        case 'soon':
            return null;
        default:
            return potential;
    }
}
