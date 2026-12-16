import { ArrowUpRight, Copy, Eye, Gift, Plus, Send, ShoppingBag, UserPlus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useCreateWidget, useOnsiteOptions, useWidgetActions, useWidgets } from './api';
import { useAudience } from './audience';
import { KIND_ICON, KindGlyph, KindLabel, StatusBadge } from './labels';
import { PushEntry } from './push/PushEntry';
import { TemplateThumb } from './TemplateThumb';
import { filterCounts, filterRows, listRule, type ListFilter } from './list';
import { CONVERSION_KINDS, isConversion } from './store';
import { templatesFor, type TemplateObjective } from './templates';
import type { WidgetKind, WidgetSummary, WidgetTemplate } from './types';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';

const KINDS: WidgetKind[] = ['popup', 'embedded_form', 'bar', 'spin_wheel', 'teaser', 'two_step', 'quiz', 'wa_widget', 'web_chat', 'referral_welcome', 'store_bar', 'sticky_buy', 'cart_suggest', 'popularity'];
/** Los que solo tienen sentido con tienda (cupón, carrito o catálogo); los de conversión (0.55.0) también. */
const STORE_ONLY: WidgetKind[] = ['spin_wheel', 'referral_welcome', 'bar', 'teaser', 'quiz', ...CONVERSION_KINDS];

/**
 * Popups y formularios (modulos.md M12): lo que consiguió cada widget en 30 días, la galería de plantillas por objetivo
 * (se crean con un clic) y la lista. Una tienda ve primero los de cupón; un negocio sin tienda, el formulario de
 * contacto y el botón de WhatsApp, sin cupones ni carrito.
 */
export function OnsitePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const canManage = useCan('manageMarketing');
    const audience = useAudience();
    const [gallery, setGallery] = useState(false);
    const [showArchived, setShowArchived] = useState(false);
    const widgets = useWidgets(workspace.id);
    // Las estrategias enlazan aquí con ?widget=wg_…: se abre ese widget.
    const linked = params.get('widget');
    if (linked) {
        return <Navigate to={`/w/${workspace.id}/en-el-sitio/${encodeURIComponent(linked)}`} replace />;
    }
    const rows = widgets.data ?? [];
    const servicesOnly = audience.services && !audience.store;

    return (
        <>
            <PageHeader
                title={t('onsite.title')}
                description={servicesOnly ? t('onsite.descriptionServices') : t('onsite.description')}
                actions={
                    canManage && rows.length > 0 ? (
                        <Button onClick={() => setGallery(true)}>
                            <Plus aria-hidden />
                            {t('onsite.new')}
                        </Button>
                    ) : null
                }
            />
            <StrategyPendingSteps screen="onsite" />
            {widgets.isError ? (
                <ErrorState error={widgets.error} onRetry={() => void widgets.refetch()} />
            ) : widgets.isPending ? (
                <>
                    <StatGrid className="igr:mb-6">
                        {[0, 1, 2, 3].map((i) => (
                            <StatCardSkeleton key={i} />
                        ))}
                    </StatGrid>
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                </>
            ) : rows.length === 0 ? (
                <Card>
                    <CardHeader>
                        <CardTitle className="igr:text-section">{t('onsite.gallery.emptyTitle')}</CardTitle>
                        <CardDescription>{servicesOnly ? t('onsite.gallery.emptyServices') : t('onsite.gallery.emptyStore')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Gallery canManage={canManage} />
                    </CardContent>
                </Card>
            ) : (
                <>
                    <Totals widgets={rows} store={audience.store} />
                    <WidgetList archived={false} />
                    {canManage ? <MoreIdeas widgets={rows} onAll={() => setGallery(true)} /> : null}
                </>
            )}
            {rows.length > 0 ? (
                <div className="igr:mt-4">
                    <button
                        type="button"
                        className="igr:rounded-sm igr:text-caption igr:font-medium igr:text-muted-foreground igr:underline-offset-2 igr:hover:text-foreground igr:hover:underline"
                        onClick={() => setShowArchived((v) => !v)}
                        aria-expanded={showArchived}
                    >
                        {showArchived ? t('onsite.list.hideArchived') : t('onsite.list.showArchived')}
                    </button>
                    {showArchived ? (
                        <div className="igr:mt-3">
                            <WidgetList archived />
                        </div>
                    ) : null}
                </div>
            ) : null}
            {audience.store ? (
                <div className="igr:mt-6">
                    <PushEntry />
                </div>
            ) : null}
            {gallery ? (
                <Dialog open onOpenChange={(open) => !open && setGallery(false)}>
                    <DialogContent className="igr:top-[6vh] igr:max-h-[88dvh] igr:max-w-4xl igr:overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle>{t('onsite.gallery.title')}</DialogTitle>
                            <DialogDescription>{t('onsite.gallery.description')}</DialogDescription>
                        </DialogHeader>
                        <Gallery canManage={canManage} />
                    </DialogContent>
                </Dialog>
            ) : null}
        </>
    );
}

function Totals({ widgets, store }: { widgets: WidgetSummary[]; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sum = widgets.reduce(
        (acc, w) => ({
            views: acc.views + (w.stats?.views ?? 0),
            // La tasa es de los que piden datos: las vistas de la barra de la tienda o la popularidad no la bajan.
            capViews: acc.capViews + (isConversion(w.kind) ? 0 : (w.stats?.views ?? 0)),
            submissions: acc.submissions + (w.stats?.submissions ?? 0),
            fresh: acc.fresh + (w.stats?.new_contacts ?? 0),
            revenue: acc.revenue + Number(w.stats?.revenue ?? 0),
        }),
        { views: 0, capViews: 0, submissions: 0, fresh: 0, revenue: 0 },
    );
    const active = widgets.filter((w) => w.status === 'active').length;
    const n = (v: number) => formatNumber(v, workspace.locale);
    if (sum.views === 0 && sum.submissions === 0) {
        // Sin vistas todavía: una sola explicación en lugar de cuatro ceros (0.61.0).
        return (
            <p className="igr:mb-6 igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:bg-muted/60 igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                <Eye className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                <span>
                    <span className="igr:font-medium igr:text-foreground">{t('onsite.totals.active', { count: active })}.</span>{' '}
                    {active > 0 ? t('onsite.totals.noViews') : t('onsite.totals.noneActive')}
                </span>
            </p>
        );
    }
    return (
        <StatGrid className="igr:mb-6">
            <StatCard label={t('onsite.totals.views')} value={n(sum.views)} hint={t('onsite.totals.active', { count: active })} icon={Eye} tone="sky" />
            <StatCard
                label={t('onsite.totals.captures')}
                value={n(sum.submissions)}
                hint={t('onsite.totals.window')}
                help={t('onsite.totals.capturesHelp')}
                icon={Send}
                tone="emerald"
            />
            <StatCard
                label={t('onsite.totals.rate')}
                value={sum.capViews > 0 ? formatPercent(sum.submissions / sum.capViews, workspace.locale, 1) : '—'}
                hint={t('onsite.totals.window')}
                help={t('onsite.totals.rateHelp')}
                icon={ArrowUpRight}
                tone="violet"
            />
            {store ? (
                <StatCard
                    label={t('onsite.totals.revenue')}
                    value={formatMoney(sum.revenue, workspace.currency, workspace.locale)}
                    hint={t('onsite.totals.window')}
                    help={t('onsite.totals.revenueHelp')}
                    icon={ShoppingBag}
                    tone="amber"
                />
            ) : (
                <StatCard
                    label={t('onsite.totals.newContacts')}
                    value={n(sum.fresh)}
                    hint={t('onsite.totals.window')}
                    help={t('onsite.totals.newContactsHelp')}
                    icon={UserPlus}
                    tone="amber"
                />
            )}
        </StatGrid>
    );
}

const OBJECTIVES: ('all' | TemplateObjective)[] = ['all', 'capture', 'sell', 'exit', 'quiz', 'survey', 'contact', 'announce'];

/**
 * Galería de plantillas por objetivo: una tarjeta por plantilla con su miniatura real (0.34.0, W11), lo que logra y
 * «Usar», que la crea en borrador.
 */
function Gallery({ canManage }: { canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const audience = useAudience();
    const options = useOnsiteOptions(workspace.id);
    const create = useCreateWidget(workspace.id);
    const [objective, setObjective] = useState<'all' | TemplateObjective>('all');
    const [blank, setBlank] = useState(false);
    if (options.isError) return <ErrorState error={options.error} onRetry={() => void options.refetch()} />;
    if (options.isPending) {
        return (
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-3">
                {[0, 1, 2].map((i) => (
                    <Skeleton key={i} className="igr:h-44 igr:rounded-xl" />
                ))}
            </div>
        );
    }
    const templates = templatesFor(options.data.templates, audience);
    const present = new Set(templates.map((tpl) => tpl.objective));
    const filters = OBJECTIVES.filter((o) => o === 'all' || present.has(o));
    const shown = templates.filter((tpl) => objective === 'all' || tpl.objective === objective);
    const use = (tpl: WidgetTemplate) =>
        create.mutate(
            { name: t(`onsite.templates.${tpl.key}.name`), template: tpl.key, site_id: null },
            {
                onSuccess: (w) => {
                    toast.success(t('onsite.gallery.created'), t('onsite.gallery.createdBody'));
                    void navigate(`/w/${workspace.id}/en-el-sitio/${w.id}`);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <div className="igr:space-y-4">
            {filters.length > 2 ? (
                <SegmentedControl
                    size="sm"
                    label={t('onsite.gallery.objective')}
                    value={objective}
                    onChange={setObjective}
                    options={filters.map((o) => ({ value: o, label: t(`onsite.gallery.objectives.${o}`) }))}
                />
            ) : null}
            <ul className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-3">
                {shown.map((tpl) => {
                    const Icon = KIND_ICON[tpl.kind];
                    const busy = create.isPending && create.variables.template === tpl.key;
                    return (
                        <li
                            key={tpl.key}
                            className="igr:flex igr:min-w-0 igr:flex-col igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:transition-[border-color,box-shadow] igr:hover:border-primary/25 igr:hover:shadow-sm"
                        >
                            <TemplateThumb templateKey={tpl.key} name={t(`onsite.templates.${tpl.key}.name`)} icon={Icon} />
                            <div className="igr:mt-3 igr:flex igr:items-start igr:gap-3">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <h3 className="igr:text-[14px] igr:font-semibold igr:leading-snug">{t(`onsite.templates.${tpl.key}.name`)}</h3>
                                    <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t(`onsite.gallery.objectives.${tpl.objective}`)}</p>
                                </div>
                                {tpl.gives_coupon ? (
                                    <Badge variant="brand" className="igr:shrink-0">
                                        <Gift className="igr:size-3" aria-hidden />
                                        {t('onsite.list.coupon')}
                                    </Badge>
                                ) : null}
                            </div>
                            <p className="igr:mt-3 igr:flex-1 igr:text-support igr:text-muted-foreground">{t(`onsite.templates.${tpl.key}.description`)}</p>
                            <p className="igr:mt-2 igr:text-caption igr:font-medium igr:text-foreground">{t(`onsite.templates.${tpl.key}.result`)}</p>
                            {canManage ? (
                                <Button
                                    className="igr:mt-4 igr:self-start"
                                    size="sm"
                                    variant={tpl === shown[0] ? 'default' : 'outline'}
                                    loading={busy}
                                    disabled={create.isPending && !busy}
                                    onClick={() => use(tpl)}
                                >
                                    {t('onsite.gallery.use')}
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {canManage ? (
                <div className="igr:border-t igr:pt-4">
                    {blank ? (
                        <BlankForm />
                    ) : (
                        <button
                            type="button"
                            onClick={() => setBlank(true)}
                            className="igr:rounded-sm igr:text-support igr:font-medium igr:text-primary igr:underline-offset-2 igr:hover:underline"
                        >
                            {t('onsite.gallery.blank')}
                        </button>
                    )}
                </div>
            ) : null}
        </div>
    );
}

/** Empezar en blanco: el tipo de widget con sus valores por defecto (lo de antes de la galería). */
function BlankForm() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const options = useOnsiteOptions(workspace.id);
    const create = useCreateWidget(workspace.id);
    const audience = useAudience();
    const kinds = KINDS.filter((k) => audience.store || !STORE_ONLY.includes(k));
    const [kind, setKind] = useState<WidgetKind>(kinds[0] ?? 'popup');
    const [name, setName] = useState('');
    const [site, setSite] = useState('');
    const sites = options.data?.sites ?? [];
    return (
        <form
            className="igr:grid igr:gap-3 igr:sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] igr:sm:items-end"
            onSubmit={(e) => {
                e.preventDefault();
                create.mutate(
                    { name: name.trim() || t(`onsite.kinds.${kind}.name`), kind, site_id: site || null },
                    { onSuccess: (w) => void navigate(`/w/${workspace.id}/en-el-sitio/${w.id}`) },
                );
            }}
        >
            <div className="igr:space-y-1.5">
                <Label htmlFor="wg-kind">{t('onsite.create.kind')}</Label>
                <Select id="wg-kind" value={kind} onChange={(e) => setKind(e.target.value as WidgetKind)}>
                    {kinds.map((k) => (
                        <option key={k} value={k}>
                            {t(`onsite.kinds.${k}.name`)}
                        </option>
                    ))}
                </Select>
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor="wg-name">{t('onsite.create.name')}</Label>
                <Input id="wg-name" value={name} onChange={(e) => setName(e.target.value)} placeholder={t(`onsite.kinds.${kind}.name`)} maxLength={160} />
            </div>
            <Button type="submit" variant="outline" loading={create.isPending}>
                {t('onsite.create.submit')}
            </Button>
            {sites.length > 1 ? (
                <div className="igr:space-y-1.5 igr:sm:col-span-2">
                    <Label htmlFor="wg-site">{t('onsite.create.site')}</Label>
                    <Select id="wg-site" value={site} onChange={(e) => setSite(e.target.value)}>
                        <option value="">{t('onsite.create.allSites')}</option>
                        {sites.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.name}
                            </option>
                        ))}
                    </Select>
                </div>
            ) : null}
            {create.isError ? <FieldError message={errorMessage(create.error, t)} /> : null}
        </form>
    );
}

function WidgetList({ archived }: { archived: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const audience = useAudience();
    const widgets = useWidgets(workspace.id, archived ? 'archived' : '');
    const options = useOnsiteOptions(workspace.id);
    const [filter, setFilter] = useState<ListFilter>('all');

    if (widgets.isError) return <ErrorState error={widgets.error} onRetry={() => void widgets.refetch()} />;
    if (widgets.isPending) return <Skeleton className="igr:h-40 igr:rounded-xl" />;
    if (widgets.data.length === 0) {
        return <p className="igr:text-support igr:text-muted-foreground">{t('onsite.empty.archived')}</p>;
    }
    // Filtrar por estado (0.59.0): solo con más de un estado en la lista; un filtro que se quedó vacío vuelve a «Todos».
    const counts = archived ? [] : filterCounts(widgets.data);
    const active = counts.some((c) => c.filter === filter) ? filter : 'all';
    const rows = filterRows(widgets.data, active);
    const rule = (w: WidgetSummary) => listRule(w, t, options.data);
    return (
        <>
            {counts.length > 2 ? (
                <SegmentedControl
                    className="igr:mb-3"
                    label={t('onsite.list.filter')}
                    value={active}
                    onChange={setFilter}
                    options={counts.map((c) => ({ value: c.filter, label: t(`onsite.list.filters.${c.filter}`, { count: c.count }) }))}
                />
            ) : null}
            <Card className="igr:overflow-hidden">
                {/* Tabla desde la tableta y tarjetas en el celular (0.34.0, W12): el mismo dato, sin desbordar. */}
                <div className="igr:hidden igr:md:block">
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('onsite.list.name')}</TH>
                                <TH>{t('onsite.list.status')}</TH>
                                <TH className="igr:text-right">{t('onsite.list.views')}</TH>
                                <TH className="igr:text-right">{t('onsite.list.submissions')}</TH>
                                <TH className="igr:text-right">{t('onsite.list.rate')}</TH>
                                {audience.store ? <TH className="igr:text-right">{t('onsite.list.revenue')}</TH> : null}
                                <TH className="igr:w-10">
                                    <span className="igr:sr-only">{t('onsite.actions.more')}</span>
                                </TH>
                            </TR>
                        </THead>
                        <TBody>
                            {rows.map((w) => (
                                <WidgetRow key={w.id} widget={w} store={audience.store} rule={rule(w)} />
                            ))}
                        </TBody>
                    </Table>
                </div>
                <ul className="igr:divide-y igr:md:hidden" aria-label={t('onsite.list.mobile')}>
                    {rows.map((w) => (
                        <WidgetCard key={w.id} widget={w} store={audience.store} rule={rule(w)} />
                    ))}
                </ul>
                <p className="igr:border-t igr:px-4 igr:py-2.5 igr:text-caption igr:text-muted-foreground">
                    {audience.store ? t('onsite.list.window') : t('onsite.list.windowServices')}
                </p>
            </Card>
        </>
    );
}

function WidgetRow({ widget: w, store, rule }: { widget: WidgetSummary; store: boolean; rule: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canManage = useCan('manageMarketing');
    const actions = useWidgetActions(workspace.id, w.id);
    const to = `/w/${workspace.id}/en-el-sitio/${w.id}`;
    const s = w.stats;
    // Los de la tienda (barra, botón fijo, sugeridos, popularidad) no piden datos: sin envíos ni tasa.
    const noData = isConversion(w.kind);

    return (
        <TR>
            <TD className="igr:min-w-56 igr:max-w-[34rem]">
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                    <KindGlyph kind={w.kind} />
                    <span className="igr:min-w-0">
                        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
                            <Link to={to} className="igr:truncate igr:font-medium igr:hover:underline">
                                {w.name}
                            </Link>
                            <Extras widget={w} />
                        </span>
                        {/* Una línea: el tipo y cuándo se muestra (la frase entera queda en el título). */}
                        <span className="igr:mt-0.5 igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground" title={rule || undefined}>
                            <span className="igr:shrink-0">
                                <KindLabel kind={w.kind} />
                            </span>
                            {rule ? <span className="igr:truncate">· {rule}</span> : null}
                        </span>
                    </span>
                </span>
            </TD>
            <TD>
                <StatusBadge status={w.status} live={w.live} />
            </TD>
            <TD className="igr:text-right igr:tabular-nums">{s ? formatNumber(s.views, workspace.locale) : '—'}</TD>
            <TD className="igr:text-right igr:tabular-nums">{s && !noData ? formatNumber(s.submissions, workspace.locale) : '—'}</TD>
            <TD className="igr:text-right igr:tabular-nums">{!noData && s?.submit_rate !== null && s?.submit_rate !== undefined ? formatPercent(s.submit_rate, workspace.locale, 1) : '—'}</TD>
            {store ? (
                <TD className={cn('igr:text-right igr:tabular-nums', s && Number(s.revenue) > 0 && 'igr:font-medium')}>
                    {s ? formatMoney(s.revenue, workspace.currency, workspace.locale) : '—'}
                </TD>
            ) : null}
            <TD>
                {canManage && w.status !== 'archived' ? (
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('onsite.actions.duplicateNamed', { name: w.name })}
                        title={t('onsite.actions.duplicate')}
                        loading={actions.duplicate.isPending}
                        onClick={() => actions.duplicate.mutate(undefined, { onSuccess: (copy) => void navigate(`/w/${workspace.id}/en-el-sitio/${copy.id}`) })}
                    >
                        <Copy aria-hidden />
                    </Button>
                ) : null}
            </TD>
        </TR>
    );
}

/** La tarjeta de un widget en el celular: nombre, tipo y estado arriba; vistas, envíos, tasa y ventas en una línea. */
export function WidgetCard({ widget: w, store, rule = '' }: { widget: WidgetSummary; store: boolean; rule?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = w.stats;
    // Los de la tienda (barra, botón fijo, sugeridos, popularidad) no piden datos: sin envíos ni tasa.
    const noData = isConversion(w.kind);
    const figures = [
        { key: 'views', label: t('onsite.list.views'), value: s ? formatNumber(s.views, workspace.locale) : '—' },
        { key: 'submissions', label: t('onsite.list.submissions'), value: s && !noData ? formatNumber(s.submissions, workspace.locale) : '—' },
        { key: 'rate', label: t('onsite.list.rateShort'), value: !noData && s?.submit_rate !== null && s?.submit_rate !== undefined ? formatPercent(s.submit_rate, workspace.locale, 1) : '—' },
        ...(store ? [{ key: 'revenue', label: t('onsite.list.revenueShort'), value: s ? formatMoney(s.revenue, workspace.currency, workspace.locale) : '—' }] : []),
    ];
    return (
        <li>
            <Link to={`/w/${workspace.id}/en-el-sitio/${w.id}`} className="igr:block igr:px-4 igr:py-3 igr:outline-none igr:hover:bg-muted/40 igr:focus-visible:bg-muted/40">
                <span className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                    <KindGlyph kind={w.kind} className="igr:mt-0.5" />
                    <span className="igr:min-w-0 igr:flex-1">
                        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
                            <span className="igr:truncate igr:font-medium">{w.name}</span>
                            <Extras widget={w} />
                        </span>
                        <span className="igr:mt-0.5 igr:flex igr:items-center igr:gap-1.5 igr:text-caption">
                            <KindLabel kind={w.kind} />
                        </span>
                        {rule ? <span className="igr:mt-0.5 igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{rule}</span> : null}
                    </span>
                    <StatusBadge status={w.status} live={w.live} />
                </span>
                <dl className={cn('igr:mt-2 igr:grid igr:gap-2 igr:text-caption', store ? 'igr:grid-cols-4' : 'igr:grid-cols-3')}>
                    {figures.map((f) => (
                        <div key={f.key} className="igr:min-w-0">
                            <dt className="igr:truncate igr:text-muted-foreground">{f.label}</dt>
                            <dd className="igr:truncate igr:font-medium igr:tabular-nums">{f.value}</dd>
                        </div>
                    ))}
                </dl>
            </Link>
        </li>
    );
}

/** A/B y cupón como marcas chicas junto al nombre: no agrandan la fila. */
function Extras({ widget: w }: { widget: Pick<WidgetSummary, 'variants_count' | 'gives_coupon'> }) {
    const { t } = useTranslation();
    if (w.variants_count < 2 && !w.gives_coupon) return null;
    return (
        <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-[11px] igr:font-medium igr:leading-4 igr:text-muted-foreground">
            {w.variants_count > 1 ? <span className="igr:rounded igr:bg-muted igr:px-1.5">{t('onsite.list.ab', { count: w.variants_count })}</span> : null}
            {w.gives_coupon ? (
                <span className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded igr:bg-muted igr:px-1.5">
                    <Gift className="igr:size-3" aria-hidden />
                    {t('onsite.list.coupon')}
                </span>
            ) : null}
        </span>
    );
}

/**
 * «Más ideas para tu web» (0.61.0): debajo de la lista, tres plantillas de tipos que todavía no usas, con su miniatura
 * real y «Usar»; «Ver todas» abre la galería completa.
 */
function MoreIdeas({ widgets, onAll }: { widgets: WidgetSummary[]; onAll: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const audience = useAudience();
    const options = useOnsiteOptions(workspace.id);
    const create = useCreateWidget(workspace.id);
    if (!options.data) return null;
    const used = new Set(widgets.map((w) => w.kind));
    const ideas = templatesFor(options.data.templates, audience)
        .filter((tpl) => !used.has(tpl.kind))
        .slice(0, 3);
    if (ideas.length === 0) return null;
    return (
        <section className="igr:mt-8 igr:space-y-3" aria-labelledby="onsite-more-ideas">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <h2 id="onsite-more-ideas" className="igr:text-[15px] igr:font-semibold">
                        {t('onsite.ideas.title')}
                    </h2>
                    <p className="igr:text-support igr:text-muted-foreground">{t('onsite.ideas.description')}</p>
                </div>
                <Button variant="ghost" size="sm" onClick={onAll}>
                    {t('onsite.ideas.all')}
                </Button>
            </div>
            <ul className="igr:grid igr:gap-3 igr:md:grid-cols-3">
                {ideas.map((tpl) => {
                    const busy = create.isPending && create.variables.template === tpl.key;
                    return (
                        <li key={tpl.key} className="igr:flex igr:min-w-0 igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:transition-[border-color,box-shadow] igr:hover:border-primary/25 igr:hover:shadow-sm">
                            <TemplateThumb templateKey={tpl.key} name={t(`onsite.templates.${tpl.key}.name`)} icon={KIND_ICON[tpl.kind]} />
                            <div className="igr:flex igr:items-center igr:gap-3">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:truncate igr:text-[13px] igr:font-semibold">{t(`onsite.templates.${tpl.key}.name`)}</p>
                                    <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{t(`onsite.templates.${tpl.key}.result`)}</p>
                                </div>
                                <Button
                                    size="sm"
                                    variant="soft"
                                    loading={busy}
                                    disabled={create.isPending && !busy}
                                    aria-label={t('onsite.ideas.useNamed', { name: t(`onsite.templates.${tpl.key}.name`) })}
                                    onClick={() =>
                                        create.mutate(
                                            { name: t(`onsite.templates.${tpl.key}.name`), template: tpl.key, site_id: null },
                                            {
                                                onSuccess: (w) => {
                                                    toast.success(t('onsite.gallery.created'), t('onsite.gallery.createdBody'));
                                                    void navigate(`/w/${workspace.id}/en-el-sitio/${w.id}`);
                                                },
                                                onError: (e) => toast.error(errorMessage(e, t)),
                                            },
                                        )
                                    }
                                >
                                    {t('onsite.gallery.use')}
                                </Button>
                            </div>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

