import { ArrowLeft, CircleAlert, CircleCheck, CircleDashed, CornerDownRight, FlaskConical, Info, Pause, Play } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { CarryNotice } from '@/features/agency-rollout/Carry';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { ActivateSheet, readyToActivate } from '../ActivateSheet';
import { useFlowAnalytics, useFlowStatus, useUpdateFlow } from '../api';
import { metaOf } from '../catalog';
import { useActivateFlow } from '../EntryDialog';
import { failingTexts } from '../filterText';
import { QUICK_HOLDOUT_PCT } from '../FlowsPage';
import { calmText, HealthBadge, HealthStrip } from '../Health';
import { quietResults } from '../runWords';
import { SuggestionStrips } from '../Suggestion';
import type { FlowAnalytics, FlowDetail, FlowOptions, Goal, Graph, GraphNode, Trigger } from '../types';
import { WaitingForMetaBadge } from '../WaitingForMeta';
import { branchText, describeNode } from './describe';
import { CATEGORY_TONE } from './categoryTone';
import { outline, type OutlineItem } from './outline';
import { RunsDialog } from './RunsDialog';
import { TestDialog } from './TestDialog';

/** Lo que puede pedir la dirección en el celular; `?activar=` lo mira `MobileStatus`. */
const ARRIVALS = ['paso', 'probar', 'personas', 'resultados'] as const;

/** Periodos de los resultados en el celular (los mismos del constructor); 0 = desde el inicio. */
export const MOBILE_PERIODS = [7, 30, 90, 0] as const;

/** Lo que le pasa a un paso con la mejora de la semana (0.89.0) y, si cambia, lo que decía antes. */
export interface StepMark {
    kind: 'added' | 'changed' | 'moved' | 'removed';
    was?: string | undefined;
}

interface ListProps {
    graph: Graph;
    options: FlowOptions | undefined;
    trigger: Trigger;
    goal: Goal | null;
    issues: Record<string, string[]>;
    /** Algo debajo de un paso (la vista previa del mensaje en la galería de la biblioteca). */
    renderExtra?: ((node: GraphNode) => ReactNode) | undefined;
    /** Los pasos que cambian, por su ID: se ven resaltados y con la palabra. */
    marks?: Record<string, StepMark> | undefined;
}

/**
 * Vista del celular: cómo va, qué falta para prenderla, sus resultados y sus pasos. Se revisa y se activa desde aquí (0.84.0,
 * revisión U6), con la misma hoja del constructor; los pasos se cambian en una computadora.
 */
export function MobileFlowView({ flow, options }: { flow: FlowDetail; options: FlowOptions }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const [params, setParams] = useSearchParams();
    const [dialog, setDialog] = useState<'test' | 'runs' | null>(null);
    const view = useRef<HTMLDivElement>(null);

    // Un aviso o la franja piden abrir algo (0.89.0): la prueba, las personas, los resultados o un paso. Después se quita de la dirección.
    const arrived = ARRIVALS.some((key) => params.has(key));
    const [answered, setAnswered] = useState<URLSearchParams | null>(null);
    if (arrived && answered !== params) {
        setAnswered(params);
        setDialog(params.has('probar') && canManage ? 'test' : params.has('personas') ? 'runs' : null);
    }
    useEffect(() => {
        if (!arrived) {
            return;
        }
        const place = params.has('resultados') ? '[data-results]' : params.has('paso') ? `[data-step="${CSS.escape(params.get('paso') ?? '')}"]` : null;
        if (place !== null) {
            view.current?.querySelector(place)?.scrollIntoView({ block: 'center' });
        }
        setParams(
            (p) => {
                ARRIVALS.forEach((key) => p.delete(key));
                return p;
            },
            { replace: true },
        );
    }, [arrived, params, setParams]);

    return (
        <div ref={view} className="igr:space-y-5 igr:px-4 igr:py-4">
            <div className="igr:flex igr:items-start igr:gap-2">
                <Button asChild variant="ghost" size="icon" className="igr:-ml-2 igr:shrink-0">
                    <Link to={`/w/${workspace.id}/flujos`} aria-label={t('flows.builder.back')}>
                        <ArrowLeft />
                    </Link>
                </Button>
                <div className="igr:min-w-0 igr:flex-1">
                    <h1 className="igr:text-section igr:font-semibold">{flow.name}</h1>
                    <div className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                        <HealthBadge flow={flow} />
                        <WaitingForMetaBadge waiting={flow.waiting} />
                        {calmText(flow) !== null ? <span>{calmText(flow)}</span> : null}
                        {flow.current_version ? <span>{t('flows.builder.version', { version: flow.current_version.version })}</span> : null}
                    </div>
                </div>
            </div>
            <HealthStrip flow={flow} card />
            <SuggestionStrips flow={flow} card />
            {flow.status === 'archived' ? null : (
                <CarryNotice kind="flow" id={flow.id} saved={[flow.name, flow.description, flow.trigger, flow.goal, flow.reentry_policy, flow.holdout_pct, flow.graph]} />
            )}
            <MobileStatus flow={flow} options={options} />
            {flow.current_version !== null ? <MobileResults flow={flow} /> : null}
            <section className="igr:space-y-3">
                <div>
                    <h2 className="igr:text-body igr:font-semibold">{t('flows.mobile.stepsTitle')}</h2>
                    <p className="igr:text-support igr:text-muted-foreground">{t('flows.mobile.editElsewhere')}</p>
                </div>
                <FlowOutlineList
                    graph={flow.graph}
                    options={options}
                    trigger={flow.trigger}
                    goal={flow.goal}
                    issues={flow.waits_for_meta ? {} : flow.issues}
                    renderExtra={(node) => (node.type === 'trigger' ? <TriggerConditions trigger={flow.trigger} options={options} /> : null)}
                />
            </section>
            {canManage ? <TestDialog flowId={flow.id} open={dialog === 'test'} onOpenChange={(o) => setDialog(o ? 'test' : null)} nodes={flow.graph.nodes} /> : null}
            <RunsDialog flowId={flow.id} open={dialog === 'runs'} onOpenChange={(o) => setDialog(o ? 'runs' : null)} nodes={flow.graph.nodes} options={options} />
        </div>
    );
}

/** Las condiciones para entrar, en palabras: en el celular no hay ajustes donde leerlas (0.89.0). */
function TriggerConditions({ trigger, options }: { trigger: Trigger; options: FlowOptions }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const all = failingTexts(t, trigger, [...Array(10).keys()], { options, currency: workspace.currency, locale: workspace.locale });
    return all.length > 0 ? <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('flowsHealth.only', { list: all.join(' · ') })}</p> : null;
}

/** Cómo está y lo que se puede hacer: activarla, pausarla o qué le falta. Solo para quien administra el marketing y nunca en una archivada. */
function MobileStatus({ flow, options }: { flow: FlowDetail; options: FlowOptions }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const status = useFlowStatus(workspace.id, flow.id);
    const [params, setParams] = useSearchParams();
    const [reviewing, setReviewing] = useState(() => params.get('activar') !== null && flow.status === 'draft' && readyToActivate(flow));
    const failed = (e: unknown) => toast.error(isApiError(e) && e.message !== '' ? e.message : t('flows.builder.saveFailed'));
    const activation = useActivateFlow(flow.id, { onDone: () => toast.success(t('flows.builder.activated')), onError: failed });
    if (!canManage || flow.status === 'archived') {
        return null;
    }
    const pause = () => status.mutate({ action: 'pause' }, { onSuccess: () => toast.success(t(flow.current_version === null ? 'flows.activate.notYet' : 'flows.builder.paused')), onError: failed });
    const close = () => {
        setReviewing(false);
        if (params.get('activar') !== null) setParams({}, { replace: true });
    };
    const issueCount = Object.values(flow.issues).reduce((acc, list) => acc + list.length, 0);
    const pending = flow.has_draft || flow.current_version === null;
    const firstTime = pending || flow.status === 'draft';

    let help: string;
    let action: ReactNode = null;
    if (flow.status === 'active') {
        help = t('flows.mobile.pauseHelp');
        action = (
            <Button variant="outline" className="igr:w-full" loading={status.isPending} onClick={pause}>
                <Pause />
                {t('flows.builder.pause')}
            </Button>
        );
    } else if (flow.waiting && !flow.waiting.reason) {
        // Se activa sola cuando Meta apruebe sus mensajes.
        help = t('flows.library.waitingHint');
        action = (
            <Button variant="outline" className="igr:w-full" loading={status.isPending} onClick={pause}>
                <Pause />
                {t('flows.activate.stopWaiting')}
            </Button>
        );
    } else if (pending && !readyToActivate(flow)) {
        help = `${flow.waiting?.reason ? `${flow.waiting.reason} ` : ''}${t('flows.mobile.missing', { count: issueCount })}`;
    } else {
        help = t(flow.status === 'paused' ? 'flows.mobile.resumeHelp' : 'flows.mobile.activateHelp');
        action = (
            <Button className="igr:w-full" loading={activation.pending} onClick={firstTime ? () => setReviewing(true) : activation.start}>
                <Play />
                {t(firstTime ? 'flows.activate.review' : 'flows.builder.activate')}
            </Button>
        );
    }
    return (
        <section aria-label={t('flows.mobile.statusTitle')} className="igr:space-y-3 igr:rounded-xl igr:bg-muted/60 igr:p-4">
            <p data-testid="mobile-status-help">{help}</p>
            {action}
            {activation.dialog}
            {reviewing ? (
                <ActivateSheet
                    flow={flow}
                    options={options}
                    onClose={close}
                    onDone={(next) => {
                        close();
                        toast.success(t(next.activated ? 'flows.builder.activated' : 'flows.activate.waiting'), next.activated ? undefined : t('flows.library.waitingHint'));
                    }}
                    onError={(e) => {
                        close();
                        failed(e);
                    }}
                />
            ) : null}
        </section>
    );
}

/** Los resultados: entraron, lograron el objetivo, vendido y respondieron, más el grupo de control. */
function MobileResults({ flow }: { flow: FlowDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [days, setDays] = useState(30);
    const analytics = useFlowAnalytics(workspace.id, flow.id, days, true);
    const titleId = `mobile-results-${flow.id}`;

    return (
        <section aria-labelledby={titleId} data-results="" className="igr:space-y-3" aria-busy={analytics.isFetching}>
            <StaleLine query={analytics} />
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h2 id={titleId} className="igr:text-body igr:font-semibold">
                    {t('flows.mobile.resultsTitle')}
                </h2>
                <Select aria-label={t('flows.analytics.period')} className="igr:w-40" value={days} onChange={(e) => setDays(Number(e.target.value))}>
                    {MOBILE_PERIODS.map((d) => (
                        <option key={d} value={d}>
                            {d === 0 ? t('flows.analytics.all') : t('flows.analytics.days', { count: d })}
                        </option>
                    ))}
                </Select>
            </div>
            {analytics.isPending ? (
                <Skeleton className="igr:h-32 igr:rounded-lg" />
            ) : blockedByError(analytics) ? (
                <ErrorState error={analytics.error} onRetry={() => void analytics.refetch()} />
            ) : (
                <ResultFigures data={analytics.data} flow={flow} />
            )}
        </section>
    );
}

function ResultFigures({ data, flow }: { data: FlowAnalytics; flow: FlowDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = data.summary;
    const control = data.holdout.entered;
    const chatSales = s.chat_sales && s.chat_sales.orders > 0 ? s.chat_sales : null;
    const quiet = quietResults(flow, s);
    const n = (value: number) => formatNumber(value, workspace.locale);
    return (
        <div className="igr:space-y-3">
            <FigureStrip label={t('flows.mobile.resultsTitle')}>
                <FigureItem label={t('flows.analytics.entered')} value={<span data-testid="mobile-entered">{n(s.entered)}</span>} hint={control > 0 ? t('flows.analytics.inControl', { count: control }) : undefined} />
                {s.not_needed || quiet ? <FigureItem label={t('flowsWaiting.count.label')} value={n(s.not_needed ?? 0)} /> : null}
                {quiet ? null : (
                    <>
                        <FigureItem
                            label={t('flows.analytics.converted')}
                            value={<span data-testid="mobile-converted">{n(s.converted)}</span>}
                            hint={s.conversion_rate === null ? undefined : `${t('flows.analytics.rate')}: ${formatPercent(s.conversion_rate, workspace.locale, 1)}`}
                        />
                        <FigureItem label={t('flows.analytics.attributedRevenue')} value={<span data-testid="mobile-revenue">{formatMoney(s.attributed_revenue, workspace.currency, workspace.locale)}</span>} />
                        <FigureItem
                            label={t('flows.money.tile')}
                            value={<span data-testid="mobile-replied">{n(s.replied ?? 0)}</span>}
                            hint={chatSales ? `${t('flows.money.chatSales', { count: chatSales.orders, n: n(chatSales.orders) })} · ${formatMoney(chatSales.revenue, workspace.currency, workspace.locale)}` : undefined}
                        />
                    </>
                )}
            </FigureStrip>
            {quiet ? null : <ControlLine data={data} flow={flow} />}
        </div>
    );
}

/** El grupo de control: sin él (con «Medir con grupo de control» para quien administra), midiendo o el incremento. */
function ControlLine({ data, flow }: { data: FlowAnalytics; flow: FlowDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const update = useUpdateFlow(workspace.id, flow.id);
    const u = data.uplift;
    if (flow.holdout_pct === 0) {
        return (
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:text-support" data-testid="mobile-control">
                <p className="igr:text-muted-foreground">{t('flows.list.control.none')}</p>
                {canManage && flow.status !== 'archived' ? (
                    <Button
                        variant="outline"
                        size="sm"
                        loading={update.isPending}
                        onClick={() =>
                            update.mutate(
                                { holdout_pct: QUICK_HOLDOUT_PCT },
                                {
                                    onSuccess: () => toast.success(t('flows.list.control.started', { pct: QUICK_HOLDOUT_PCT })),
                                    onError: (err) => toast.error(isApiError(err) && err.message !== '' ? err.message : t('flows.builder.saveFailed')),
                                },
                            )
                        }
                    >
                        <FlaskConical />
                        {t('flows.list.control.measure')}
                    </Button>
                ) : null}
            </div>
        );
    }
    const points = (v: number | null | undefined) =>
        v === null || v === undefined
            ? '—'
            : new Intl.NumberFormat(workspace.locale, { signDisplay: 'exceptZero', minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(v * 100);
    return (
        <div className="igr:text-support" data-testid="mobile-control">
            <p className="igr:text-caption igr:text-muted-foreground">{t('flows.analytics.uplift')}</p>
            {u.available ? (
                <p>
                    <span className="igr:font-semibold igr:tabular-nums">{t('flows.analytics.upliftValue', { diff: points(u.difference), low: points(u.ci_low), high: points(u.ci_high) })}</span>
                    <span className="igr:mt-0.5 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                        {u.significant ? <CircleCheck className="igr:size-3.5 igr:text-success-icon" aria-hidden /> : <CircleDashed className="igr:size-3.5" aria-hidden />}
                        {u.significant ? t('flows.analytics.significant') : t('flows.analytics.notSignificant')}
                    </span>
                </p>
            ) : (
                <p className="igr:flex igr:items-start igr:gap-1 igr:text-caption igr:text-muted-foreground">
                    <Info className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                    {u.reason === 'small_sample'
                        ? t('flows.analytics.smallSample', { treatment: u.treatment_n ?? 0, holdout: u.holdout_n ?? 0 })
                        : t('flows.mobile.measuring', { pct: flow.holdout_pct })}
                </p>
            )}
        </div>
    );
}

/** Los pasos numerados; las ramas abren una sublista con su nombre. */
export function FlowOutlineList(props: ListProps) {
    const { t } = useTranslation();
    const { items, orphans } = outline(props.graph);
    return (
        <div className="igr:space-y-4">
            <Items items={items} props={props} />
            {orphans.length > 0 ? (
                <section className="igr:space-y-2">
                    <h2 className="igr:text-support igr:font-semibold">{t('flows.canvas.orphans')}</h2>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('flows.canvas.orphansHelp')}</p>
                    <Items items={orphans} props={props} />
                </section>
            ) : null}
        </div>
    );
}

function Items({ items, props }: { items: OutlineItem[]; props: ListProps }) {
    const { t } = useTranslation();
    return (
        <ol className="igr:space-y-2">
            {items.map((item) => {
                if (item.kind === 'goto') {
                    return (
                        <li key={`goto-${item.id}`} className="igr:flex igr:items-center igr:gap-1.5 igr:pl-1 igr:text-support igr:text-muted-foreground">
                            <CornerDownRight className="igr:size-3.5" aria-hidden />
                            {t('flows.canvas.gotoStep', { number: item.number })}
                        </li>
                    );
                }
                const { step } = item;
                const meta = metaOf(step.node.type);
                const Icon = meta.icon;
                const info = describeNode(t, step.node, { options: props.options, trigger: props.trigger, goal: props.goal });
                const problems = props.issues[step.id] ?? [];
                const mark = props.marks?.[step.id];
                const extra = props.renderExtra?.(step.node);
                return (
                    <li key={step.id} data-step={step.id}>
                        <div className={cn('igr:flex igr:gap-3 igr:rounded-lg igr:border igr:bg-card igr:p-3', problems.length > 0 && 'igr:border-destructive', mark && 'igr:border-primary/50 igr:bg-brand-soft/50')}>
                            <span className={cn('igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-lg', CATEGORY_TONE[meta.category])}>
                                <Icon className="igr:size-4" aria-hidden />
                            </span>
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">
                                    {t('flows.canvas.stepNumber', { number: step.number })} · {info.title}
                                    {mark ? (
                                        <Badge variant={mark.kind === 'removed' ? 'outline' : 'brand'} className="igr:ml-2">
                                            {t(`flowSuggestion.mark.${mark.kind}`)}
                                        </Badge>
                                    ) : null}
                                </p>
                                <p className={cn('igr:text-body igr:font-medium igr:leading-snug', info.incomplete && 'igr:text-warning', mark?.kind === 'removed' && 'igr:text-muted-foreground igr:line-through')}>{info.summary}</p>
                                {mark?.was !== undefined ? <p className="igr:text-support igr:text-muted-foreground">{t('flowSuggestion.today', { text: mark.was })}</p> : null}
                                {/* Con el mensaje completo debajo, el comienzo sobra. */}
                                {info.message && !(mark && extra) ? (
                                    <p className="igr:mt-1 igr:line-clamp-3 igr:rounded-md igr:bg-muted/60 igr:px-2 igr:py-1 igr:text-support igr:leading-snug igr:text-foreground/80" data-step-message="">
                                        {info.message}
                                    </p>
                                ) : null}
                                {info.details.length > 0 ? <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{info.details.join(' · ')}</p> : null}
                                {problems.map((p) => (
                                    <p key={p} className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-destructive">
                                        <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                                        {p}
                                    </p>
                                ))}
                                {extra}
                            </div>
                        </div>
                        {step.branches.length > 0 ? (
                            <div className="igr:mt-2 igr:space-y-3 igr:border-l-2 igr:pl-3 igr:ml-4">
                                {step.branches.map((b) => (
                                    <section key={b.branch ?? 'next'} aria-label={branchText(t, step.node, b.branch)}>
                                        <h3 className="igr:mb-1.5 igr:text-caption igr:font-semibold igr:text-muted-foreground">{branchText(t, step.node, b.branch)}</h3>
                                        {b.items.length > 0 ? (
                                            <Items items={b.items} props={props} />
                                        ) : (
                                            <p className="igr:text-support igr:text-muted-foreground">{t('flows.canvas.branchEnds')}</p>
                                        )}
                                    </section>
                                ))}
                            </div>
                        ) : null}
                    </li>
                );
            })}
        </ol>
    );
}
