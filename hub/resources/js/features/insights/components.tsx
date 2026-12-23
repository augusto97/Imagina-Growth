import { AlarmClock, ArrowRight, Check, ChevronDown, ExternalLink, EyeOff, Pencil, RotateCcw, X, Zap } from 'lucide-react';
import { useMemo, useState } from 'react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { DiscountDialog } from '@/features/discount/DiscountDialog';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { makeFormatters } from '@/features/analytics/format';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ImpactTerm, type Insight, type InsightsSummary, ONE_CLICK_KINDS, PENDING_RESULTS, SNOOZE_DAYS, useRunInsightAction, useUpdateAssumption, useUpdateInsight } from './api';

export function useInsightFormatters() {
    const { workspace } = useWorkspace();
    return useMemo(() => makeFormatters(workspace.locale, workspace.currency, workspace.timezone), [workspace.locale, workspace.currency, workspace.timezone]);
}

/** Un factor de la fórmula con su unidad (las tasas en porcentaje). */
export function useTermFormat() {
    const fmt = useInsightFormatters();
    return (term: Pick<ImpactTerm, 'unit' | 'value'>) => {
        switch (term.unit) {
            case 'money':
                return fmt.money(term.value);
            case 'rate':
                return fmt.percent(term.value, Number.isInteger(Math.round(term.value * 10000) / 100) ? 0 : 1);
            case 'count':
                return fmt.decimal(term.value, 1);
            default:
                return fmt.decimal(term.value, 2);
        }
    };
}

const ONE_CLICK: readonly string[] = ONE_CLICK_KINDS;

export function isOneClick(insight: Pick<Insight, 'action' | 'status'>): boolean {
    return ONE_CLICK.includes(insight.action?.kind ?? 'link') && (insight.status === 'new' || insight.status === 'seen' || insight.status === 'snoozed');
}

/** Solo se abre una página de afuera con http o https (el admin de la tienda, PageSpeed). */
export function safeExternalUrl(url: string | undefined): string | null {
    return url !== undefined && /^https?:\/\//i.test(url) ? url : null;
}

/**
 * Lo que vendió una recomendación atendida (R11): la clave del texto y sus valores. `measured` si su acción dejó una
 * automatización o una campaña funcionando; si no (un enlace, un grupo, el límite de mensajes), no se mide en ventas.
 */
export function outcomeText(insight: Pick<Insight, 'status' | 'outcome'>): { key: 'sold' | 'noSalesYet' | 'notMeasured'; revenue: number; orders: number; since: string | null } | null {
    if (insight.status !== 'actioned') return null;
    const outcome = insight.outcome ?? null;
    if (outcome === null) return { key: 'notMeasured', revenue: 0, orders: 0, since: null };
    const revenue = Number(outcome.revenue);
    return { key: revenue > 0 ? 'sold' : 'noSalesYet', revenue, orders: outcome.orders, since: outcome.since };
}

/**
 * La pista de «Atendidas este mes»: lo que vendieron desde que se atendieron (sin contar dos veces una misma
 * automatización) y, si ninguna se mide en ventas, el dinero que estaba en juego.
 */
export function actionedHint(summary: Pick<InsightsSummary, 'actioned_sales' | 'impact_actioned_month'>, money: (n: number) => string, t: TFunction): string | undefined {
    const sales = summary.actioned_sales;
    if (sales && sales.measured > 0) {
        const revenue = Number(sales.revenue);
        return revenue > 0 ? t('insights.summary.actionedSales', { value: money(revenue), count: sales.orders }) : t('insights.summary.actionedNoSales');
    }
    return summary.impact_actioned_month > 0 ? t('insights.summary.actionedImpact', { value: money(summary.impact_actioned_month) }) : undefined;
}

/** «Vendió $1.250.000 en 9 pedidos desde que la atendiste» o, sin ventas, desde cuándo se mide. */
export function InsightOutcome({ insight, className }: { insight: Insight; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useInsightFormatters();
    const line = outcomeText(insight);
    if (line === null) return null;
    const since = line.since ? formatDate(line.since, workspace.locale, workspace.timezone) : '';
    return (
        <p className={className ?? 'igr:text-support igr:text-muted-foreground'}>
            {line.key === 'sold' ? (
                <span className="igr:font-medium igr:text-foreground">{t('insights.outcome.sold', { value: fmt.money(line.revenue), count: line.orders })}</span>
            ) : (
                t(`insights.outcome.${line.key}`, { date: since })
            )}
        </p>
    );
}

/**
 * El botón de la acción, con lo que hace («Prende «Avísame cuando llegue» antes de que se agoten», «Crea el grupo de
 * Cali…»): con 1 clic activa el flujo de la biblioteca, prende la estrategia, crea la campaña o el grupo o baja el límite
 * de mensajes y lleva allí; las demás enlazan a la pantalla indicada o abren la página de afuera (el admin de la tienda,
 * PageSpeed). `also` es un segundo enlace al lado para revisar antes de hacer.
 */
export function InsightActionButton({ insight, size = 'sm', className }: { insight: Insight; size?: 'sm' | 'md'; className?: string }) {
    const action = insight.action;
    const { workspace } = useWorkspace();
    const base = `/w/${workspace.id}`;
    if (!action) return null;
    const also = action.also && (insight.status === 'new' || insight.status === 'seen' || insight.status === 'snoozed') ? action.also : null;
    return (
        <>
            <InsightMainAction insight={insight} size={size} className={className} />
            {also ? (
                <Button asChild size={size} variant="ghost" className="igr:max-w-full">
                    <Link to={`${base}/${also.to}`} onClick={(e) => e.stopPropagation()}>
                        <span className="igr:truncate">{also.label}</span>
                    </Link>
                </Button>
            ) : null}
        </>
    );
}

/** El texto de la acción se lee entero: si no cabe en un renglón, ocupa dos (antes se cortaba con «…» y en el celular no se sabía qué hacía). */
const WHOLE = 'igr:h-auto igr:min-h-8 igr:max-w-full igr:py-1.5';
const LABEL = 'igr:min-w-0 igr:text-left igr:whitespace-normal';

function InsightMainAction({ insight, size, className }: { insight: Insight; size: 'sm' | 'md'; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const run = useRunInsightAction(workspace.id);
    const navigate = useNavigate();
    const [asking, setAsking] = useState(false);
    const action = insight.action;
    const base = `/w/${workspace.id}`;
    if (!action) return null;

    if (isOneClick(insight) && canManage) {
        // Lo que da un cupón dice antes de cuánto es y deja cambiarlo (0.84.0).
        const offer = action.discount?.editable ? action.discount : null;
        const act = (discount: number | null) =>
            run.mutate(
                { id: insight.id, discount },
                {
                    onSettled: () => setAsking(false),
                    onSuccess: (res) => {
                        const text = t(`insights.actionResult.${res.result}`, { defaultValue: t('insights.actionResult.link') });
                        // Todavía no quedó prendido: la recomendación sigue abierta y lleva a completarlo.
                        if (PENDING_RESULTS.includes(res.result)) toast.info(text);
                        else toast.success(text);
                        void navigate(`${base}/${res.to}`);
                    },
                    onError: (err) => toast.error(isApiError(err) ? err.message : t('errors.generic')),
                },
            );
        return (
            <>
                <Button
                    size={size}
                    className={cn(WHOLE, className)}
                    title={action.label}
                    loading={run.isPending}
                    onClick={(e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        if (offer) setAsking(true);
                        else act(null);
                    }}
                >
                    <Zap />
                    <span className={LABEL}>{action.label || t('insights.doNow')}</span>
                </Button>
                {offer ? <DiscountDialog name={offer.name} discount={offer} open={asking} pending={run.isPending} onClose={() => setAsking(false)} onConfirm={act} /> : null}
            </>
        );
    }
    if (action.to) {
        return (
            <Button asChild size={size} variant="outline" className={cn(WHOLE, className)}>
                <Link to={`${base}/${action.to}`} onClick={(e) => e.stopPropagation()} title={action.label}>
                    <span className={LABEL}>{action.label || t('insights.go')}</span>
                    <ArrowRight />
                </Link>
            </Button>
        );
    }
    const url = safeExternalUrl(action.url);
    if (url) {
        return (
            <Button asChild size={size} variant="outline" className={cn(WHOLE, className)}>
                <a href={url} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()} title={action.label}>
                    <span className={LABEL}>{action.label || t('insights.open')}</span>
                    <ExternalLink />
                </a>
            </Button>
        );
    }
    return null;
}

/**
 * Posponer (vuelve sola en 1, 3, 7 o 30 días) y descartar (no vuelve en 30 días salvo que empeore), juntos y con
 * nombre claro. Solo con permiso de marketing y en las abiertas o pospuestas.
 */
export function InsightTriage({ insight, compact = false }: { insight: Insight; compact?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const update = useUpdateInsight(workspace.id);
    if (!canManage || !(insight.status === 'new' || insight.status === 'seen' || insight.status === 'snoozed')) {
        return null;
    }
    const done = (status: 'dismissed' | 'snoozed', days?: number) =>
        update.mutate(
            { id: insight.id, status, days },
            {
                onSuccess: () => toast.success(status === 'snoozed' ? t('insights.toast.snoozed', { count: days ?? 1 }) : t('insights.toast.dismissed')),
                onError: (err) => toast.error(isApiError(err) ? err.message : t('errors.generic')),
            },
        );
    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button size="sm" variant="ghost" loading={update.isPending && update.variables.status === 'snoozed'} aria-label={compact ? t('insights.snooze') : undefined}>
                        <AlarmClock />
                        {compact ? null : t('insights.snooze')}
                        <ChevronDown className="igr:size-3.5" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuLabel>{t('insights.snoozeFor')}</DropdownMenuLabel>
                    {SNOOZE_DAYS.map((days) => (
                        <DropdownMenuItem key={days} onSelect={() => done('snoozed', days)}>
                            {t('insights.snoozeDays', { count: days })}
                        </DropdownMenuItem>
                    ))}
                </DropdownMenuContent>
            </DropdownMenu>
            <Button size="sm" variant="ghost" loading={update.isPending && update.variables.status === 'dismissed'} onClick={() => done('dismissed')} aria-label={compact ? t('insights.dismiss') : undefined}>
                <EyeOff />
                {compact ? null : t('insights.dismiss')}
            </Button>
        </>
    );
}

/**
 * La fórmula del impacto, factor por factor (inteligencia.md §5.2). Los supuestos se
 * editan aquí mismo: al guardar se recalculan todos los hallazgos abiertos que lo usan.
 */
export function ImpactFormula({ insight }: { insight: Insight }) {
    const { t } = useTranslation();
    const fmt = useInsightFormatters();
    const format = useTermFormat();
    const canManage = useCan('manageMarketing');
    const formula = insight.formula;
    if (!formula) return null;

    return (
        <div className="igr:space-y-2">
            <ul className="igr:space-y-1.5 igr:text-support" aria-label={t('insights.formula.title')}>
                {formula.terms.map((term, i) => (
                    <li key={i} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        {i > 0 ? (
                            <span className="igr:text-muted-foreground" aria-hidden>
                                ×
                            </span>
                        ) : null}
                        {term.assumption && canManage ? (
                            <AssumptionTerm term={term} />
                        ) : (
                            <span className="igr:font-medium igr:tabular-nums">{format(term)}</span>
                        )}
                        <span className="igr:text-muted-foreground">{term.label}</span>
                        {term.assumption ? <span className="igr:rounded igr:bg-muted igr:px-1 igr:py-px igr:text-caption igr:text-muted-foreground">{t('insights.formula.assumption')}</span> : null}
                    </li>
                ))}
            </ul>
            <p className="igr:border-t igr:pt-2 igr:text-support">
                = <span className="igr:font-semibold igr:tabular-nums">{fmt.money(formula.total)}</span>
            </p>
        </div>
    );
}

function AssumptionTerm({ term }: { term: ImpactTerm }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateAssumption(workspace.id);
    const format = useTermFormat();
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState(String(Math.round(term.value * 1000) / 10));
    const key = term.assumption ?? '';

    const save = (value: number | null) =>
        update.mutate(
            { key, value },
            {
                onSuccess: (res) => {
                    toast.success(t('insights.formula.saved', { count: res.updated }));
                    setEditing(false);
                },
                onError: (err) => toast.error(isApiError(err) ? err.message : t('errors.generic')),
            },
        );

    if (!editing) {
        return (
            <button
                type="button"
                onClick={() => setEditing(true)}
                className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded igr:border igr:border-dashed igr:px-1.5 igr:py-0.5 igr:font-medium igr:tabular-nums igr:hover:bg-muted/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:outline-none"
                aria-label={t('insights.formula.edit', { name: t(`insights.assumption.${key}`, { defaultValue: term.label }) })}
            >
                {format(term)}
                <Pencil className="igr:size-3 igr:text-muted-foreground" aria-hidden />
            </button>
        );
    }
    return (
        <form
            className="igr:inline-flex igr:items-center igr:gap-1"
            onSubmit={(e) => {
                e.preventDefault();
                const pct = Number(draft.replace(',', '.'));
                if (Number.isFinite(pct)) save(pct / 100);
            }}
        >
            <Input
                autoFocus
                inputMode="decimal"
                value={draft}
                onChange={(e) => setDraft(e.target.value)}
                className="igr:h-7 igr:w-20 igr:text-right igr:tabular-nums"
                aria-label={t(`insights.assumption.${key}`, { defaultValue: term.label })}
            />
            <span className="igr:text-muted-foreground">%</span>
            <Button type="submit" size="icon" variant="ghost" className="igr:size-7" loading={update.isPending} aria-label={t('insights.formula.save')}>
                <Check />
            </Button>
            <Button type="button" size="icon" variant="ghost" className="igr:size-7" onClick={() => save(null)} aria-label={t('insights.formula.reset')}>
                <RotateCcw />
            </Button>
            <Button type="button" size="icon" variant="ghost" className="igr:size-7" onClick={() => setEditing(false)} aria-label={t('insights.formula.cancel')}>
                <X />
            </Button>
        </form>
    );
}
