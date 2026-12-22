import { ArrowLeft, CircleAlert, CircleCheck, CircleDashed, CornerDownRight, FlaskConical, Info, Monitor, Pause, Play } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useFlowAnalytics, useFlowStatus, useUpdateFlow } from '../api';
import { metaOf } from '../catalog';
import { useActivateFlow } from '../EntryDialog';
import { QUICK_HOLDOUT_PCT, StatusBadge } from '../FlowsPage';
import type { FlowAnalytics, FlowDetail, FlowOptions, Goal, Graph, GraphNode, Trigger } from '../types';
import { WaitingForMetaBadge } from '../WaitingForMeta';
import { branchText, describeNode } from './describe';
import { CATEGORY_TONE } from './categoryTone';
import { outline, type OutlineItem } from './outline';

/** Periodos de los resultados en el celular (los mismos del constructor); 0 = desde el inicio. */
export const MOBILE_PERIODS = [7, 30, 90, 0] as const;

interface ListProps {
    graph: Graph;
    options: FlowOptions | undefined;
    trigger: Trigger;
    goal: Goal | null;
    issues: Record<string, string[]>;
    /** Algo debajo de un paso (la vista previa del mensaje en la galería de la biblioteca). */
    renderExtra?: ((node: GraphNode) => ReactNode) | undefined;
}

/**
 * Vista del celular: el flujo como lista de pasos, con aviso de que se edita en la computadora. Desde la 0.34.0 (revisión
 * de módulos M12) también se pausa o se activa y se ven sus resultados, con «Medir con grupo de control» en un toque.
 */
export function MobileFlowView({ flow, options }: { flow: FlowDetail; options: FlowOptions }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const issueCount = Object.values(flow.issues).reduce((acc, list) => acc + list.length, 0);
    return (
        <div className="igr:space-y-4 igr:px-4 igr:py-4">
            <div className="igr:flex igr:items-start igr:gap-2">
                <Button asChild variant="ghost" size="icon" className="igr:-ml-2 igr:shrink-0">
                    <Link to={`/w/${workspace.id}/flujos`} aria-label={t('flows.builder.back')}>
                        <ArrowLeft />
                    </Link>
                </Button>
                <div className="igr:min-w-0 igr:flex-1">
                    <h1 className="igr:text-[17px] igr:leading-snug igr:font-semibold">{flow.name}</h1>
                    <div className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-xs igr:text-muted-foreground">
                        <StatusBadge status={flow.status} />
                        <WaitingForMetaBadge waiting={flow.waiting} />
                        {flow.current_version ? <span>{t('flows.builder.version', { version: flow.current_version.version })}</span> : null}
                        <span className={cn('igr:inline-flex igr:items-center igr:gap-1', issueCount > 0 ? 'igr:text-destructive' : 'igr:text-success')}>
                            {issueCount > 0 ? <CircleAlert className="igr:size-3.5" aria-hidden /> : <CircleCheck className="igr:size-3.5" aria-hidden />}
                            {issueCount > 0 ? t('flows.builder.issues', { count: issueCount }) : t('flows.builder.noIssues')}
                        </span>
                    </div>
                </div>
            </div>
            <div role="note" className="igr:flex igr:gap-3 igr:rounded-lg igr:border igr:bg-muted/50 igr:p-3 igr:text-[13px]">
                <Monitor className="igr:mt-0.5 igr:size-5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <div>
                    <p className="igr:font-medium">{t('flows.canvas.mobileTitle')}</p>
                    <p className="igr:mt-0.5 igr:text-muted-foreground">{t('flows.canvas.mobileHelp')}</p>
                </div>
            </div>
            <MobileStatus flow={flow} />
            <MobileResults flow={flow} />
            {flow.description ? <p className="igr:text-[13px] igr:text-muted-foreground">{flow.description}</p> : null}
            <h2 className="igr:text-[13px] igr:font-semibold">{t('flows.mobile.stepsTitle')}</h2>
            <FlowOutlineList graph={flow.graph} options={options} trigger={flow.trigger} goal={flow.goal} issues={flow.issues} />
        </div>
    );
}

/** Pausar o activar: lo único que se cambia desde el celular. Solo para quien administra el marketing y nunca en una archivada. */
function MobileStatus({ flow }: { flow: FlowDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const status = useFlowStatus(workspace.id, flow.id);
    const failed = (e: unknown) => toast.error(isApiError(e) && e.message !== '' ? e.message : t('flows.builder.saveFailed'));
    const activation = useActivateFlow(flow.id, { onDone: () => toast.success(t('flows.builder.activated')), onError: failed });
    if (!canManage || flow.status === 'archived') {
        return null;
    }
    const pause = () => status.mutate({ action: 'pause' }, { onSuccess: () => toast.success(t('flows.builder.paused')), onError: failed });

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
    } else if (flow.current_version === null) {
        // Sin versión publicada no hay qué activar, y publicar se hace en la computadora (con el lienzo a la vista).
        help = t('flows.mobile.publishFirst');
    } else if (flow.waiting) {
        // Se activa sola cuando Meta apruebe sus mensajes; si rechazó uno, el motivo.
        help = flow.waiting.reason !== null && flow.waiting.reason !== '' ? flow.waiting.reason : t('flows.library.waitingHint');
    } else {
        help = t(flow.status === 'paused' ? 'flows.mobile.resumeHelp' : 'flows.mobile.activateHelp');
        action = (
            <Button className="igr:w-full" loading={activation.pending} onClick={activation.start}>
                <Play />
                {t('flows.builder.activate')}
            </Button>
        );
    }
    return (
        <section aria-label={t('flows.mobile.statusTitle')} className="igr:space-y-2 igr:rounded-lg igr:border igr:bg-card igr:p-3">
            <p className="igr:text-[13px] igr:text-muted-foreground" data-testid="mobile-status-help">
                {help}
            </p>
            {action}
            {activation.dialog}
        </section>
    );
}

/** Los resultados en fichas de dos columnas: entraron, lograron el objetivo, vendido y respondieron, más el grupo de control. */
function MobileResults({ flow }: { flow: FlowDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [days, setDays] = useState(30);
    const started = flow.current_version !== null;
    const analytics = useFlowAnalytics(workspace.id, flow.id, days, started);
    const titleId = `mobile-results-${flow.id}`;

    let body: ReactNode;
    if (!started) {
        body = <p className="igr:text-[13px] igr:text-muted-foreground">{t('flows.mobile.noResultsYet')}</p>;
    } else if (analytics.isPending) {
        body = <Skeleton className="igr:h-32" />;
    } else if (analytics.isError) {
        body = <ErrorState error={analytics.error} onRetry={() => void analytics.refetch()} />;
    } else {
        body = <ResultTiles data={analytics.data} flow={flow} />;
    }
    return (
        <section aria-labelledby={titleId} className="igr:space-y-2" aria-busy={analytics.isFetching}>
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h2 id={titleId} className="igr:text-[13px] igr:font-semibold">
                    {t('flows.mobile.resultsTitle')}
                </h2>
                {started ? (
                    <Select aria-label={t('flows.analytics.period')} className="igr:w-40" value={days} onChange={(e) => setDays(Number(e.target.value))}>
                        {MOBILE_PERIODS.map((d) => (
                            <option key={d} value={d}>
                                {d === 0 ? t('flows.analytics.all') : t('flows.analytics.days', { count: d })}
                            </option>
                        ))}
                    </Select>
                ) : null}
            </div>
            {body}
        </section>
    );
}

function ResultTiles({ data, flow }: { data: FlowAnalytics; flow: FlowDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = data.summary;
    const control = data.holdout.entered;
    const chatSales = s.chat_sales && s.chat_sales.orders > 0 ? s.chat_sales : null;
    return (
        <div className="igr:space-y-2">
            <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                <Tile
                    testId="mobile-entered"
                    label={t('flows.analytics.entered')}
                    value={formatNumber(s.entered, workspace.locale)}
                    sub={control > 0 ? t('flows.analytics.inControl', { count: control }) : undefined}
                />
                <Tile
                    testId="mobile-converted"
                    label={t('flows.analytics.converted')}
                    value={formatNumber(s.converted, workspace.locale)}
                    sub={s.conversion_rate === null ? undefined : `${t('flows.analytics.rate')}: ${formatPercent(s.conversion_rate, workspace.locale, 1)}`}
                />
                <Tile testId="mobile-revenue" label={t('flows.analytics.attributedRevenue')} value={formatMoney(s.attributed_revenue, workspace.currency, workspace.locale)} />
                <Tile
                    testId="mobile-replied"
                    label={t('flows.money.tile')}
                    value={formatNumber(s.replied ?? 0, workspace.locale)}
                    sub={
                        chatSales
                            ? `${t('flows.money.chatSales', { count: chatSales.orders, n: formatNumber(chatSales.orders, workspace.locale) })} · ${formatMoney(chatSales.revenue, workspace.currency, workspace.locale)}`
                            : undefined
                    }
                />
            </div>
            <ControlLine data={data} flow={flow} />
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
    const box = 'igr:rounded-lg igr:border igr:px-3 igr:py-2 igr:text-[13px]';
    if (flow.holdout_pct === 0) {
        return (
            <div className={cn(box, 'igr:space-y-1.5')} data-testid="mobile-control">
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
        <div className={box} data-testid="mobile-control">
            <p className="igr:text-[11.5px] igr:text-muted-foreground">{t('flows.analytics.uplift')}</p>
            {u.available ? (
                <p>
                    <span className="igr:font-semibold igr:tabular-nums">{t('flows.analytics.upliftValue', { diff: points(u.difference), low: points(u.ci_low), high: points(u.ci_high) })}</span>
                    <span className="igr:mt-0.5 igr:flex igr:items-center igr:gap-1 igr:text-xs igr:text-muted-foreground">
                        {u.significant ? <CircleCheck className="igr:size-3.5 igr:text-success" aria-hidden /> : <CircleDashed className="igr:size-3.5" aria-hidden />}
                        {u.significant ? t('flows.analytics.significant') : t('flows.analytics.notSignificant')}
                    </span>
                </p>
            ) : (
                <p className="igr:flex igr:items-start igr:gap-1 igr:text-xs igr:text-muted-foreground">
                    <Info className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                    {u.reason === 'small_sample'
                        ? t('flows.analytics.smallSample', { treatment: u.treatment_n ?? 0, holdout: u.holdout_n ?? 0 })
                        : t('flows.mobile.measuring', { pct: flow.holdout_pct })}
                </p>
            )}
        </div>
    );
}

function Tile({ label, value, sub, testId }: { label: string; value: string; sub?: string | undefined; testId: string }) {
    return (
        <div className="igr:rounded-lg igr:border igr:bg-card igr:px-3 igr:py-2" data-testid={testId}>
            <div className="igr:text-[11.5px] igr:text-muted-foreground">{label}</div>
            <div className="igr:text-[17px] igr:font-semibold igr:tabular-nums">{value}</div>
            {sub ? <div className="igr:text-[11.5px] igr:text-muted-foreground">{sub}</div> : null}
        </div>
    );
}

/** Los pasos numerados; las ramas abren una sublista con su nombre. */
export function FlowOutlineList({ graph, options, trigger, goal, issues, renderExtra }: ListProps) {
    const { t } = useTranslation();
    const { items, orphans } = outline(graph);
    return (
        <div className="igr:space-y-4">
            <Items items={items} props={{ graph, options, trigger, goal, issues, renderExtra }} />
            {orphans.length > 0 ? (
                <section className="igr:space-y-2">
                    <h2 className="igr:text-[13px] igr:font-semibold">{t('flows.canvas.orphans')}</h2>
                    <p className="igr:text-xs igr:text-muted-foreground">{t('flows.canvas.orphansHelp')}</p>
                    <Items items={orphans} props={{ graph, options, trigger, goal, issues, renderExtra }} />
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
                        <li key={`goto-${item.id}`} className="igr:flex igr:items-center igr:gap-1.5 igr:pl-1 igr:text-[12.5px] igr:text-muted-foreground">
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
                return (
                    <li key={step.id}>
                        <div className={cn('igr:flex igr:gap-3 igr:rounded-lg igr:border igr:bg-card igr:p-3', problems.length > 0 && 'igr:border-destructive')}>
                            <span className={cn('igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-lg', CATEGORY_TONE[meta.category])}>
                                <Icon className="igr:size-4" aria-hidden />
                            </span>
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-[11.5px] igr:font-medium igr:text-muted-foreground">
                                    {t('flows.canvas.stepNumber', { number: step.number })} · {info.title}
                                </p>
                                <p className={cn('igr:text-[14px] igr:font-medium igr:leading-snug', info.incomplete && 'igr:text-warning')}>{info.summary}</p>
                                {info.message ? (
                                    <p className="igr:mt-1 igr:line-clamp-3 igr:rounded-md igr:bg-muted/60 igr:px-2 igr:py-1 igr:text-[12.5px] igr:leading-snug igr:text-foreground/80" data-step-message="">
                                        {info.message}
                                    </p>
                                ) : null}
                                {info.details.length > 0 ? <p className="igr:mt-0.5 igr:text-[12px] igr:text-muted-foreground">{info.details.join(' · ')}</p> : null}
                                {problems.map((p) => (
                                    <p key={p} className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-[12px] igr:text-destructive">
                                        <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                                        {p}
                                    </p>
                                ))}
                                {props.renderExtra?.(step.node)}
                            </div>
                        </div>
                        {step.branches.length > 0 ? (
                            <div className="igr:mt-2 igr:space-y-3 igr:border-l-2 igr:pl-3 igr:ml-4">
                                {step.branches.map((b) => (
                                    <section key={b.branch ?? 'next'} aria-label={branchText(t, step.node, b.branch)}>
                                        <h3 className="igr:mb-1.5 igr:text-[12px] igr:font-semibold igr:text-muted-foreground">{branchText(t, step.node, b.branch)}</h3>
                                        {b.items.length > 0 ? (
                                            <Items items={b.items} props={props} />
                                        ) : (
                                            <p className="igr:text-[12.5px] igr:text-muted-foreground">{t('flows.canvas.branchEnds')}</p>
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
