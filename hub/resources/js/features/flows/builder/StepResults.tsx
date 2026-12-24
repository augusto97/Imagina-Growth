import { X, Zap } from 'lucide-react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/cn';
import { formatNumber, formatPercent } from '@/lib/format';
import { useWorkspace } from '@/hooks/useWorkspace';
import { metaOf } from '../catalog';
import type { FlowAnalytics, FlowOptions, Goal, Graph, Trigger } from '../types';
import { CATEGORY_TONE } from './categoryTone';
import { describeNode } from './describe';
import { stepFunnel } from './stepFunnel';

/**
 * «Paso a paso» de los resultados (0.61.0): al lado del lienzo, cuántos llegaron a cada paso con una barra frente a los
 * que entraron, lo que se envió, los clics y quiénes lograron la meta. Un clic en un paso lo muestra en el lienzo.
 */
export function StepResults({
    graph,
    data,
    loading,
    options,
    trigger,
    goal,
    onFocus,
    onClose,
}: {
    graph: Graph;
    data: FlowAnalytics | undefined;
    loading: boolean;
    options: FlowOptions;
    trigger: Trigger;
    goal: Goal | null;
    onFocus: (id: string) => void;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const entered = data?.summary.entered ?? 0;
    const steps = useMemo(() => stepFunnel(graph, data?.nodes, entered), [graph, data, entered]);
    const n = (v: number) => formatNumber(v, workspace.locale);

    return (
        <aside aria-label={t('flows.analytics.steps.title')} className="igr:flex igr:w-[360px] igr:shrink-0 igr:flex-col igr:border-l igr:bg-background igr:2xl:w-[400px]">
            <div className="igr:flex igr:h-12 igr:shrink-0 igr:items-center igr:justify-between igr:gap-2 igr:border-b igr:pr-1.5 igr:pl-4">
                <span className="igr:truncate igr:text-support igr:font-semibold">{t('flows.analytics.steps.title')}</span>
                <Button variant="ghost" size="icon" className="igr:size-7" aria-label={t('flows.canvas.closePanel')} onClick={onClose}>
                    <X />
                </Button>
            </div>
            <div className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:p-4">
                {loading && !data ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        {Array.from({ length: 4 }, (_, i) => (
                            <Skeleton key={i} className="igr:h-16 igr:rounded-lg" />
                        ))}
                    </div>
                ) : (
                    <ol className="igr:space-y-1">
                        <li className="igr:flex igr:items-start igr:gap-3 igr:rounded-lg igr:px-2 igr:py-2">
                            <span className={cn('igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-lg', CATEGORY_TONE.trigger)}>
                                <Zap className="igr:size-4" aria-hidden />
                            </span>
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-support igr:font-medium">{t('flows.analytics.entered')}</p>
                                <Bar share={entered > 0 ? 1 : 0} />
                                <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('flows.analytics.steps.people', { count: entered, n: n(entered) })}</p>
                            </div>
                        </li>
                        {steps.map((step) => {
                            const node = graph.nodes.find((g) => g.id === step.id);
                            const meta = metaOf(step.type);
                            const Icon = meta.icon;
                            const info = node ? describeNode(t, node, { options, trigger, goal }) : null;
                            const parts = [
                                t('flows.analytics.steps.reached', { count: step.reached, n: n(step.reached) }),
                                step.sent ? `${n(step.sent)} ${t('flows.analytics.node.sent')}` : null,
                                step.notSent ? `${n(step.notSent)} ${t(step.type === 'coupon' ? 'flows.analytics.node.noCoupon' : 'flows.analytics.node.notSent')}` : null,
                                step.spared ? `${n(step.spared)} ${t('flows.analytics.node.spared')}` : null,
                                step.clicked ? `${n(step.clicked)} ${t('flows.analytics.node.clicked')}` : null,
                                step.converted ? `${n(step.converted)} ${t('flows.analytics.node.converted')}` : null,
                            ].filter((p): p is string => p !== null);
                            return (
                                <li key={step.id}>
                                    <button
                                        type="button"
                                        onClick={() => onFocus(step.id)}
                                        className="igr:flex igr:w-full igr:items-start igr:gap-3 igr:rounded-lg igr:px-2 igr:py-2 igr:text-left igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                    >
                                        <span className={cn('igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-lg', CATEGORY_TONE[meta.category])}>
                                            <Icon className="igr:size-4" aria-hidden />
                                        </span>
                                        <span className="igr:min-w-0 igr:flex-1">
                                            <span className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                                <span className="igr:truncate igr:text-support igr:font-medium">{info?.summary ?? step.type}</span>
                                                {step.share !== null ? (
                                                    <span className="igr:shrink-0 igr:text-caption igr:font-medium igr:text-muted-foreground igr:tabular-nums">{formatPercent(step.share, workspace.locale)}</span>
                                                ) : null}
                                            </span>
                                            <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{info?.title}</span>
                                            <Bar share={step.share ?? 0} />
                                            <span className="igr:mt-1 igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">{parts.join(' · ')}</span>
                                        </span>
                                    </button>
                                </li>
                            );
                        })}
                    </ol>
                )}
                {(data?.holdout.entered ?? 0) > 0 ? <p className="igr:mt-4 igr:text-caption igr:text-muted-foreground">{t('flows.analytics.nodeHelp')}</p> : null}
            </div>
        </aside>
    );
}

function Bar({ share }: { share: number }) {
    return (
        <span className="igr:mt-1.5 igr:block igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
            <span className="igr:block igr:h-full igr:rounded-full igr:bg-primary" style={{ width: `${Math.round(Math.max(0, Math.min(1, share)) * 100)}%` }} />
        </span>
    );
}
