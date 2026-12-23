import { ArrowRight, Lock, Target } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { CARD_LINK } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { nextFix } from './api';
import { cardAction, strategyStyle } from './presentation';
import { LazyStrategyShowcase } from './showcase/lazy';
import type { RequirementKey, StrategySummary } from './types';

/** Lo que logró este mes (dinero o conversiones), o que sigue trabajando si todavía nada. */
export function ResultLine({ strategy, currency }: { strategy: Pick<StrategySummary, 'result'>; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const r = strategy.result;
    if (!r) {
        return null;
    }
    const revenue = Number(r.revenue);
    if (revenue > 0) {
        return <>{t('strategies.card.generated', { amount: formatMoney(revenue, currency, workspace.locale) })}</>;
    }
    if (r.conversions && r.conversions.count > 0) {
        return <>{t(`strategies.conversions.${r.conversions.kind}`, { count: r.conversions.count, formatted: formatNumber(r.conversions.count, workspace.locale) })}</>;
    }
    if (r.messages !== null && r.messages > 0) {
        return <>{t('strategies.card.messages', { count: r.messages, formatted: formatNumber(r.messages, workspace.locale) })}</>;
    }
    return <>{t('strategies.card.waitingResults')}</>;
}

/**
 * Una estrategia recomendada: la maqueta de lo que pone a funcionar, su nombre, lo que promete y, abajo, lo que hay en juego
 * o lo que le falta con su acción; toda la tarjeta abre el detalle (`to`). Ninguna lleva insignia (0.84.0): las recomendadas
 * nunca están prendidas y «Lista para prender» en las seis no decía nada que no dijera ya «Prender». El catálogo completo va
 * en filas (`StrategyList`).
 */
export function StrategyCard({
    strategy,
    to,
    quietFix = null,
    className,
}: {
    strategy: StrategySummary;
    to: string;
    /** El requisito que ya se dijo arriba del catálogo (`sharedBlocker`): si es el que le falta, no se repite. */
    quietFix?: RequirementKey | null;
    className?: string;
}) {
    const { t } = useTranslation();
    const { icon, tone } = strategyStyle(strategy);
    const action = cardAction(strategy);
    const fix = action === 'fix' ? nextFix(strategy) : null;
    const quiet = fix !== null && quietFix !== null && fix.key === quietFix;
    return (
        <Link
            to={to}
            className={cn(
                'igr:group igr:flex igr:min-w-0 igr:flex-col igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:sm:p-5',
                CARD_LINK,
                'igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                className,
            )}
        >
            {/* Lo que pone a funcionar, a la vista antes de abrirla (decorativo: el nombre y la promesa lo dicen en texto). */}
            <div className={cn('igr:-mx-4 igr:-mt-4 igr:mb-4 igr:overflow-hidden igr:border-b igr:sm:-mx-5 igr:sm:-mt-5', action === 'soon' && 'igr:grayscale')}>
                <LazyStrategyShowcase
                    strategy={strategy}
                    className="igr:origin-bottom igr:transition-transform igr:duration-200 igr:ease-out igr:group-hover:scale-[1.025] igr:motion-reduce:transition-none igr:motion-reduce:group-hover:scale-100"
                />
            </div>
            <div className="igr:flex igr:items-center igr:gap-3">
                <IconTile icon={icon} tone={action === 'soon' ? 'slate' : tone} size="sm" />
                <h3 className="igr:min-w-0 igr:flex-1 igr:text-body igr:font-semibold igr:tracking-[-0.01em] igr:text-balance igr:text-foreground">{strategy.name}</h3>
            </div>
            <p className="igr:mt-2.5 igr:line-clamp-3 igr:flex-1 igr:text-support igr:text-muted-foreground">{strategy.promise}</p>
            <div className="igr:mt-4 igr:flex igr:min-h-9 igr:items-end igr:justify-between igr:gap-3 igr:border-t igr:pt-3">
                <p className="igr:min-w-0 igr:flex-1 igr:text-caption igr:text-muted-foreground">
                    {action === 'plan' ? (
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                            <Lock className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            {strategy.plans[0] ? t('strategies.card.inPlan', { plan: strategy.plans[0].name }) : t('strategies.status.not_in_plan')}
                        </span>
                    ) : fix && !quiet ? (
                        <span className="igr:line-clamp-2">{t('strategies.card.needs', { what: fix.label })}</span>
                    ) : strategy.potential ? (
                        // Lo que se gana, con los datos del negocio: la razón para abrirla.
                        <span className="igr:flex igr:items-start igr:gap-1.5 igr:text-foreground">
                            <Target className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />
                            <span className="igr:line-clamp-2">{strategy.potential.summary}</span>
                        </span>
                    ) : action === 'soon' ? (
                        <span>{strategy.unavailable_reason ?? t('strategies.status.coming_soon')}</span>
                    ) : null}
                </p>
                {action === 'soon' ? null : (
                    <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-support igr:font-medium igr:text-primary">
                        {t(`strategies.card.action.${action}`)}
                        <ArrowRight className="igr:size-3.5 igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                    </span>
                )}
            </div>
        </Link>
    );
}
