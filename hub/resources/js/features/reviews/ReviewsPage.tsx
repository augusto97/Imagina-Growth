import { ArrowRight, Camera, Check, CircleAlert, Inbox, Search, Send, Star, X, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { IconTile } from '@/components/ui/icon-tile';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useFormatters } from '@/features/analytics/format';
import { useModeration, useReviewSummary, useReviews } from './api';
import { ImportTab } from './ImportTab';
import { useAudience } from '@/features/onsite/audience';
import { GoogleReviews } from './GoogleReviews';
import { RequestsTab } from './RequestsTab';
import { filtersFromParams, hasFilters, nothingYet, ratingRows, ratio } from './overview';
import { ReviewCard, ReviewCardSkeleton, Stars } from './ReviewCard';
import { SettingsTab } from './SettingsTab';
import { ReviewsWidgetAside, useExampleWidget } from './StorePreview';
import { QuestionsTab } from './QuestionsTab';
import { SurveysTab } from './SurveysTab';
import { REJECT_REASONS, type RejectReason, type ReviewFilters, type ReviewSource } from './types';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { blockedByError } from '@/lib/staleQuery';

const TABS = ['moderacion', 'todas', 'preguntas', 'solicitudes', 'nps', 'ajustes', 'importar'] as const;
type Tab = (typeof TABS)[number];

/**
 * Reseñas (modulos.md M15): moderación, todas las reseñas, preguntas de la ficha (0.56.0), solicitudes, NPS/CSAT, ajustes
 * e importación. Un negocio sin
 * tienda, o con una que no manda sus pedidos (0.95.0), no tiene pedidos que disparen la solicitud: ve las reseñas de Google (su enlace
 * y cómo pedirlas) y las encuestas.
 */
export function ReviewsPage() {
    const audience = useAudience();
    return audience.orders ? <StoreReviews /> : <ServicesReviews />;
}

/** Google y las encuestas (0.78.0): un negocio de servicios pregunta después de una cita cumplida o de ganar un lead. */
function ServicesReviews() {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    const tab = params.get('tab') === 'nps' ? 'nps' : 'google';
    return (
        <>
            <PageHeader title={t('reviews.title')} description={t('reviews.descriptionServices')} />
            <StrategyPendingSteps screen="reviews" />
            <Tabs value={tab} onValueChange={(v) => setParams(v === 'nps' ? { tab: v } : {}, { replace: true })}>
                <TabsList>
                    <TabsTrigger value="google">{t('reviews.tabs.google')}</TabsTrigger>
                    <TabsTrigger value="nps">{t('reviews.tabs.nps')}</TabsTrigger>
                </TabsList>
                <TabsContent value="google" className="igr:mt-4">
                    <GoogleReviews />
                </TabsContent>
                <TabsContent value="nps" className="igr:mt-4">
                    <SurveysTab />
                </TabsContent>
            </Tabs>
        </>
    );
}

function StoreReviews() {
    const { t } = useTranslation();
    const canManage = useCan('manageMarketing');
    const [params, setParams] = useSearchParams();
    const tabs = TABS.filter((k) => canManage || (k !== 'ajustes' && k !== 'importar'));
    const raw = params.get('tab');
    const tab: Tab = (tabs as readonly string[]).includes(raw ?? '') ? (raw as Tab) : 'moderacion';
    const setTab = (next: string, extra?: Record<string, string>) => {
        const p = new URLSearchParams();
        if (next !== 'moderacion') p.set('tab', next);
        for (const [k, v] of Object.entries(extra ?? {})) p.set(k, v);
        setParams(p, { replace: true });
    };
    // El resumen (promedio, distribución y lo que falta) va con las reseñas; las otras pestañas traen sus propias cifras.
    const withSummary = tab === 'moderacion' || tab === 'todas';

    return (
        <>
            <PageHeader title={t('reviews.title')} description={t('reviews.description')} />
            <StrategyPendingSteps screen="reviews" />
            {withSummary ? (
                <Summary
                    onSettings={canManage ? () => setTab('ajustes') : undefined}
                    onModerate={tab === 'moderacion' ? undefined : () => setTab('moderacion')}
                    onStars={(stars) => setTab('todas', { estado: 'published', estrellas: String(stars) })}
                    onMedia={() => setTab('todas', { estado: 'published', fotos: '1' })}
                    onRequests={() => setTab('solicitudes')}
                />
            ) : null}
            <Tabs value={tab} onValueChange={(v) => setTab(v)} className={withSummary ? 'igr:mt-6' : undefined}>
                <TabsList>
                    {tabs.map((k) => (
                        <TabsTrigger key={k} value={k}>
                            {t(`reviews.tabs.${k}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                <TabsContent value="moderacion" className="igr:mt-4">
                    <ModerationQueue onAll={() => setTab('todas')} />
                </TabsContent>
                <TabsContent value="todas" className="igr:mt-4">
                    <AllReviews key={params.toString()} />
                </TabsContent>
                <TabsContent value="preguntas" className="igr:mt-4">
                    <QuestionsTab />
                </TabsContent>
                <TabsContent value="solicitudes" className="igr:mt-4">
                    <RequestsTab onSettings={canManage ? () => setTab('ajustes') : undefined} />
                </TabsContent>
                <TabsContent value="nps" className="igr:mt-4">
                    <SurveysTab />
                </TabsContent>
                {canManage ? (
                    <>
                        <TabsContent value="ajustes" className="igr:mt-4">
                            <SettingsTab />
                        </TabsContent>
                        <TabsContent value="importar" className="igr:mt-4">
                            <ImportTab />
                        </TabsContent>
                    </>
                ) : null}
            </Tabs>
        </>
    );
}

interface SummaryActions {
    onSettings?: () => void;
    onModerate?: () => void;
    onStars: (stars: number) => void;
    onMedia: () => void;
    onRequests: () => void;
}

/**
 * El resumen de las reseñas (0.61.0): el promedio con sus estrellas, la distribución (cada fila lleva a esas reseñas) y
 * lo que pide atención (por moderar, con foto y las solicitudes respondidas). Sin nada todavía, el primer paso con la
 * vista previa de la tienda.
 */
function Summary({ onSettings, onModerate, onStars, onMedia, onRequests }: SummaryActions) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters();
    const summary = useReviewSummary(workspace.id);
    if (blockedByError(summary)) {
        return <ErrorState error={summary.error} onRetry={() => void summary.refetch()} />;
    }
    if (summary.isPending) {
        return (
            <Card className="igr:grid igr:gap-6 igr:p-5 igr:lg:grid-cols-[13rem_minmax(0,1fr)_17rem]" aria-hidden>
                <div className="igr:space-y-2">
                    <Skeleton className="igr:h-3.5 igr:w-32" />
                    <Skeleton className="igr:h-10 igr:w-20" />
                    <Skeleton className="igr:h-4 igr:w-28" />
                </div>
                <div className="igr:space-y-2.5">
                    {[0, 1, 2, 3, 4].map((i) => (
                        <Skeleton key={i} className="igr:h-4" />
                    ))}
                </div>
                <div className="igr:space-y-3">
                    {[0, 1, 2].map((i) => (
                        <Skeleton key={i} className="igr:h-10" />
                    ))}
                </div>
            </Card>
        );
    }
    const s = summary.data;
    if (nothingYet(s)) return <StartPanel onSettings={onSettings} />;
    const { reviews, requests } = s;
    const rows = ratingRows(reviews.distribution);
    const mediaShare = ratio(reviews.with_media, reviews.published);
    return (
        <>
            <StaleLine query={summary} />
            <Card className="igr:@container igr:overflow-hidden">
                <div className="igr:grid igr:divide-y igr:@3xl:grid-cols-[minmax(0,12rem)_minmax(0,1fr)_minmax(0,19rem)] igr:@3xl:divide-x igr:@3xl:divide-y-0">
                    <div className="igr:p-5">
                        <p className="igr:text-support igr:font-medium igr:text-muted-foreground">{t('reviews.summary.avg')}</p>
                        <p className="igr:mt-2 igr:text-hero igr:leading-none igr:font-semibold igr:tracking-tight igr:tabular-nums">
                            {reviews.avg_rating === null ? '—' : fmt.decimal(reviews.avg_rating, 1)}
                        </p>
                        <Stars rating={reviews.avg_rating ?? 0} className="igr:mt-2 igr:text-xl igr:leading-none" />
                        <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('reviews.summary.published', { count: reviews.published })}</p>
                    </div>
                    <div className="igr:p-5">
                        <p className="igr:mb-2 igr:text-support igr:font-medium igr:text-muted-foreground">{t('reviews.summary.distribution')}</p>
                        {reviews.published === 0 ? (
                            <p className="igr:rounded-lg igr:border igr:border-dashed igr:px-4 igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('reviews.hero.noPublished')}</p>
                        ) : (
                            <ul className="igr:space-y-0.5">
                                {rows.map((r) => (
                                    <li key={r.stars}>
                                        <button
                                            type="button"
                                            onClick={() => onStars(r.stars)}
                                            disabled={r.count === 0}
                                            aria-label={t('reviews.hero.showStars', { count: r.stars, n: r.count })}
                                            className="igr:grid igr:w-full igr:grid-cols-[4.5rem_minmax(0,1fr)_2.5rem_2.75rem] igr:items-center igr:gap-3 igr:rounded-md igr:px-1.5 igr:py-1 igr:text-left igr:text-support igr:transition-colors igr:hover:bg-accent igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40 igr:disabled:pointer-events-none"
                                        >
                                            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:tabular-nums">
                                                {r.stars}
                                                <Star className="igr:size-3.5 igr:fill-amber-500 igr:text-amber-500" aria-hidden />
                                            </span>
                                            <span className="igr:h-2 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                                                <span className="igr:block igr:h-full igr:rounded-full igr:bg-amber-500" style={{ width: `${Math.round(r.share * 100)}%` }} />
                                            </span>
                                            <span className="igr:text-right igr:font-medium igr:tabular-nums">{fmt.number(r.count)}</span>
                                            <span className="igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">{fmt.percent(r.share, 0)}</span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <div className="igr:space-y-4 igr:p-5">
                        <SideMetric
                            icon={Inbox}
                            label={t('reviews.summary.pending')}
                            value={fmt.number(reviews.pending)}
                            hint={
                                reviews.flagged_pending > 0
                                    ? t('reviews.summary.flagged', { count: reviews.flagged_pending })
                                    : reviews.pending === 0
                                      ? t('reviews.hero.upToDate')
                                      : t('reviews.hero.waiting')
                            }
                            warn={reviews.flagged_pending > 0}
                            action={onModerate && reviews.pending > 0 ? { label: t('reviews.hero.moderate'), onClick: onModerate } : undefined}
                        />
                        <SideMetric
                            icon={Camera}
                            label={t('reviews.summary.withMedia')}
                            value={fmt.number(reviews.with_media)}
                            hint={mediaShare === null ? t('reviews.summary.withMediaHelp') : t('reviews.hero.mediaShare', { pct: fmt.percent(mediaShare, 0) })}
                            action={reviews.with_media > 0 ? { label: t('reviews.hero.see'), onClick: onMedia } : undefined}
                        />
                        <SideMetric
                            icon={Send}
                            label={t('reviews.summary.completion')}
                            value={fmt.percent(requests.completion_rate, 0)}
                            hint={requests.sent > 0 ? t('reviews.summary.requests', { count: requests.sent, days: requests.days }) : t('reviews.hero.noRequests')}
                            action={{ label: t('reviews.hero.see'), onClick: onRequests }}
                        />
                    </div>
                </div>
            </Card>
        </>
    );
}

function SideMetric({
    icon: Icon,
    label,
    value,
    hint,
    warn,
    action,
}: {
    icon: LucideIcon;
    label: string;
    value: string;
    hint: string;
    warn?: boolean;
    action?: { label: string; onClick: () => void };
}) {
    return (
        <div className="igr:flex igr:items-start igr:gap-3">
            <span className="igr:mt-0.5 igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted igr:text-muted-foreground">
                <Icon className="igr:size-4" aria-hidden />
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{label}</p>
                <p className="igr:text-section igr:leading-tight igr:font-semibold igr:tabular-nums">{value}</p>
                <p className={cn('igr:truncate igr:text-caption', warn ? 'igr:text-warning' : 'igr:text-muted-foreground')} title={hint}>
                    {hint}
                </p>
            </div>
            {action ? (
                <Button size="icon" variant="ghost" className="igr:shrink-0 igr:text-muted-foreground" onClick={action.onClick} aria-label={`${action.label}: ${label}`} title={action.label}>
                    <ArrowRight aria-hidden />
                </Button>
            ) : null}
        </div>
    );
}

/** Sin reseñas ni solicitudes todavía: los tres pasos, el botón para prender la solicitud y cómo se ve en la tienda. */
function StartPanel({ onSettings }: { onSettings?: () => void }) {
    const { t } = useTranslation();
    const example = useExampleWidget();
    const steps = [t('reviews.startPanel.step1'), t('reviews.startPanel.step2'), t('reviews.startPanel.step3')];
    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_26rem]">
            <Card className="igr:p-5 igr:sm:p-6">
                <IconTile icon={Star} tone="amber" />
                <h2 className="igr:mt-3 igr:text-section igr:font-semibold igr:tracking-tight">{t('reviews.start.title')}</h2>
                <p className="igr:mt-1 igr:max-w-xl igr:text-support igr:text-muted-foreground">{t('reviews.start.body')}</p>
                <ol className="igr:mt-5 igr:space-y-3">
                    {steps.map((step, i) => (
                        <li key={step} className="igr:flex igr:gap-3">
                            <span className="igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-primary igr:tabular-nums">
                                {i + 1}
                            </span>
                            <span className="igr:pt-0.5 igr:text-support">{step}</span>
                        </li>
                    ))}
                </ol>
                {onSettings ? (
                    <div className="igr:mt-6">
                        <Button onClick={onSettings}>
                            <Send aria-hidden />
                            {t('reviews.start.action')}
                        </Button>
                    </div>
                ) : null}
                <p className="igr:mt-4 igr:text-caption igr:text-muted-foreground">{t('reviews.startPanel.footnote')}</p>
            </Card>
            <ReviewsWidgetAside title={t('reviews.preview.title')} description={t('reviews.startPanel.previewHelp')} badge={t('reviews.preview.example')} data={example} aiSummary write />
        </div>
    );
}

function ModerationQueue({ onAll }: { onAll: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canModerate = useCan('manageMarketing');
    const [page, setPage] = useState(1);
    const list = useReviews(workspace.id, { status: 'pending', page });
    const { bulk } = useModeration(workspace.id);
    const [selected, setSelected] = useState<string[]>([]);
    const [reason, setReason] = useState<RejectReason>('spam');

    if (blockedByError(list)) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (list.isPending) return <ListSkeleton />;
    const rows = list.data.data;
    if (rows.length === 0) {
        return (
            <EmptyState
                illustration="reviews"
                size="compact"
                title={t('reviews.queue.emptyTitle')}
                description={t('reviews.queue.emptyDescription')}
                action={
                    <Button variant="outline" onClick={onAll}>
                        {t('reviews.queue.seeAll')}
                    </Button>
                }
            />
        );
    }
    const run = (action: 'approve' | 'reject') =>
        bulk.mutate(
            { action, ids: selected, reason: action === 'reject' ? reason : undefined },
            {
                onSuccess: (r) => {
                    toast.success(t(action === 'approve' ? 'reviews.queue.bulkApproved' : 'reviews.queue.bulkRejected', { count: r.updated }));
                    setSelected([]);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <div className="igr:space-y-3">
            <StaleLine query={list} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2">
                <p className="igr:text-support igr:text-muted-foreground">{t('reviews.queue.hint')}</p>
                {canModerate ? (
                    <div
                        className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-lg igr:border igr:bg-card igr:py-1 igr:pr-1 igr:pl-3"
                        role="toolbar"
                        aria-label={t('reviews.queue.bulk')}
                    >
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:whitespace-nowrap">
                            <input type="checkbox" className="igr:size-4" checked={selected.length === rows.length} onChange={(e) => setSelected(e.target.checked ? rows.map((r) => r.id) : [])} />
                            {t('reviews.queue.selectAll', { count: rows.length })}
                        </label>
                        <span className="igr:h-5 igr:w-px igr:bg-border" aria-hidden />
                        <Button size="sm" disabled={selected.length === 0} loading={bulk.isPending} onClick={() => run('approve')}>
                            <Check aria-hidden />
                            {t('reviews.queue.approveSelected', { count: selected.length })}
                        </Button>
                        <Select aria-label={t('reviews.reject.reason')} className="igr:h-7 igr:w-auto igr:text-caption" value={reason} onChange={(e) => setReason(e.target.value as RejectReason)}>
                            {REJECT_REASONS.map((r) => (
                                <option key={r} value={r}>
                                    {t(`reviews.reasons.${r}`)}
                                </option>
                            ))}
                        </Select>
                        <Button size="sm" variant="outline" disabled={selected.length === 0} loading={bulk.isPending} onClick={() => run('reject')}>
                            <X aria-hidden />
                            {t('reviews.queue.rejectSelected', { count: selected.length })}
                        </Button>
                    </div>
                ) : null}
            </div>
            <CardGrid>
                {rows.map((review) => (
                    <ReviewCard
                        key={review.id}
                        review={review}
                        selected={selected.includes(review.id)}
                        onSelect={canModerate ? (checked) => setSelected((s) => (checked ? [...s, review.id] : s.filter((id) => id !== review.id))) : undefined}
                    />
                ))}
            </CardGrid>
            <Pager page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} />
        </div>
    );
}

/** Las tarjetas en dos columnas cuando hay ancho (en una sola en pantallas angostas). */
function CardGrid({ children }: { children: ReactNode }) {
    return (
        <div className="igr:@container">
            <div className="igr:grid igr:items-stretch igr:gap-3 igr:@4xl:grid-cols-2">{children}</div>
        </div>
    );
}

const STATUS_FILTERS = ['published', 'pending', 'rejected'] as const;

function AllReviews() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const [filters, setFilters] = useState<ReviewFilters>(() => filtersFromParams(params));
    const [q, setQ] = useState('');
    const list = useReviews(workspace.id, filters);
    const set = (patch: Partial<ReviewFilters>) => setFilters({ ...filters, ...patch, page: patch.page ?? 1 });
    const clear = () => {
        setQ('');
        setFilters({ page: 1 });
    };

    return (
        <div className="igr:space-y-3">
            <div className="igr:space-y-2.5" role="search" aria-label={t('reviews.filters.label')}>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    <form
                        className="igr:relative"
                        onSubmit={(e) => {
                            e.preventDefault();
                            set({ q });
                        }}
                    >
                        <Search className="igr:pointer-events-none igr:absolute igr:left-2 igr:top-1/2 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                        <Input className="igr:w-64 igr:pl-8" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('reviews.filters.search')} aria-label={t('reviews.filters.search')} />
                    </form>
                    <Select className="igr:w-auto" aria-label={t('reviews.filters.source')} value={filters.source ?? ''} onChange={(e) => set({ source: e.target.value as ReviewSource | '' })}>
                        <option value="">{t('reviews.filters.anySource')}</option>
                        {(['request', 'widget', 'woocommerce', 'import'] as const).map((src) => (
                            <option key={src} value={src}>
                                {t(`reviews.source.${src}`)}
                            </option>
                        ))}
                    </Select>
                    <div className="igr:ml-auto igr:flex igr:items-center igr:gap-2">
                        {list.data && list.data.data.length > 0 ? (
                            <p className="igr:text-support igr:text-muted-foreground igr:tabular-nums" aria-live="polite">
                                {t('reviews.filters.count', { count: list.data.meta.total })}
                            </p>
                        ) : null}
                        {hasFilters(filters) ? (
                            <Button size="sm" variant="ghost" onClick={clear}>
                                <X aria-hidden />
                                {t('reviews.filters.clear')}
                            </Button>
                        ) : null}
                    </div>
                </div>
                <ChipGroup label={t('reviews.filters.status')} scroll>
                    <Chip pressed={!filters.status} onClick={() => set({ status: '' })}>
                        {t('reviews.filters.anyStatus')}
                    </Chip>
                    {STATUS_FILTERS.map((st) => (
                        <Chip key={st} pressed={filters.status === st} onClick={() => set({ status: filters.status === st ? '' : st })}>
                            {t(`reviews.filters.statuses.${st}`)}
                        </Chip>
                    ))}
                    <span className="igr:mx-1 igr:h-5 igr:w-px igr:shrink-0 igr:self-center igr:bg-border" aria-hidden />
                    {[5, 4, 3, 2, 1].map((r) => (
                        <Chip key={r} pressed={filters.rating === r} onClick={() => set({ rating: filters.rating === r ? '' : r })} aria-label={t('reviews.stars', { count: r })}>
                            {r}
                            <Star className={cn('igr:size-3.5', filters.rating === r ? 'igr:fill-current' : 'igr:fill-amber-500 igr:text-amber-500')} aria-hidden />
                        </Chip>
                    ))}
                    <span className="igr:mx-1 igr:h-5 igr:w-px igr:shrink-0 igr:self-center igr:bg-border" aria-hidden />
                    <Chip pressed={filters.media ?? false} icon={Camera} onClick={() => set({ media: !filters.media })}>
                        {t('reviews.filters.media')}
                    </Chip>
                    <Chip pressed={filters.flagged ?? false} icon={CircleAlert} onClick={() => set({ flagged: !filters.flagged })}>
                        {t('reviews.filters.flagged')}
                    </Chip>
                </ChipGroup>
            </div>
            <StaleLine query={list} />
            {blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <ListSkeleton />
            ) : list.data.data.length === 0 ? (
                <EmptyState
                    icon={Search}
                    title={t('reviews.filters.emptyTitle')}
                    description={t('reviews.filters.emptyDescription')}
                    action={
                        hasFilters(filters) ? (
                            <Button variant="outline" onClick={clear}>
                                {t('reviews.filters.clear')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <>
                    <CardGrid>
                        {list.data.data.map((review) => (
                            <ReviewCard key={review.id} review={review} />
                        ))}
                    </CardGrid>
                    <Pager page={filters.page ?? 1} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={(page) => set({ page })} />
                </>
            )}
        </div>
    );
}

export function Pager({ page, total, perPage, onPage }: { page: number; total: number; perPage: number; onPage: (p: number) => void }) {
    const { t } = useTranslation();
    const pages = Math.max(1, Math.ceil(total / perPage));
    if (pages <= 1) return null;
    return (
        <nav className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-support" aria-label={t('reviews.pager.label')}>
            <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => onPage(page - 1)}>
                {t('common.previous')}
            </Button>
            <span className="igr:tabular-nums igr:text-muted-foreground">{t('reviews.pager.of', { page, pages })}</span>
            <Button size="sm" variant="outline" disabled={page >= pages} onClick={() => onPage(page + 1)}>
                {t('common.next')}
            </Button>
        </nav>
    );
}

function ListSkeleton() {
    return (
        <CardGrid>
            {[0, 1, 2, 3].map((i) => (
                <ReviewCardSkeleton key={i} />
            ))}
        </CardGrid>
    );
}
