import { Copy, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TOUCH_LINE } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useCreateWidget, useOnsiteOptions, useWidgetActions, useWidgets } from './api';
import { useAudience } from './audience';
import { KIND_ICON, KindGlyph, StatusText } from './labels';
import { PushEntry } from './push/PushEntry';
import { TemplateThumb } from './TemplateThumb';
import { filterCounts, filterRows, listRule, type ListFilter } from './list';
import { CONVERSION_KINDS, isConversion } from './store';
import { templatesFor, type TemplateObjective } from './templates';
import type { WidgetKind, WidgetSummary, WidgetTemplate } from './types';
import { couponsWork, kindWorks } from './webs';
import { reviewSitePath } from './where';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { blockedByError } from '@/lib/staleQuery';
import { websCan } from '@/lib/webs';

const KINDS: WidgetKind[] = [
    'popup',
    'embedded_form',
    'bar',
    'spin_wheel',
    'teaser',
    'two_step',
    'quiz',
    'wa_widget',
    'web_chat',
    'referral_welcome',
    'store_bar',
    'sticky_buy',
    'cart_suggest',
    'popularity',
];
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
            <StaleLine query={widgets} />
            {blockedByError(widgets) ? (
                <ErrorState error={widgets.error} onRetry={() => void widgets.refetch()} />
            ) : widgets.isPending ? (
                <div className="igr:space-y-4" aria-busy>
                    <Skeleton className="igr:h-22 igr:rounded-xl" />
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                </div>
            ) : rows.length === 0 ? (
                <section aria-labelledby="onsite-start">
                    <h2 id="onsite-start" className="igr:text-section igr:font-semibold">
                        {t('onsite.gallery.emptyTitle')}
                    </h2>
                    <p className="igr:mt-1 igr:mb-4 igr:max-w-prose igr:text-support igr:text-muted-foreground">{t(`onsite.gallery.${servicesOnly ? 'emptyServices' : websCan(workspace, 'coupons') ? 'emptyStore' : 'emptyNoCoupons'}`)}</p>
                    <Gallery canManage={canManage} />
                </section>
            ) : (
                <>
                    <Totals widgets={rows} store={audience.orders} />
                    <WidgetList archived={false} />
                    <div className="igr:mt-3">
                        <button
                            type="button"
                            className={cn('igr:rounded-sm igr:text-support igr:font-medium igr:text-muted-foreground igr:underline-offset-4 igr:hover:text-foreground igr:hover:underline', TOUCH_LINE)}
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
                    {canManage ? <MoreIdeas widgets={rows} onAll={() => setGallery(true)} /> : null}
                </>
            )}
            {audience.store && websCan(workspace, 'push') ? (
                <div className="igr:mt-8">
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

/** Se ha visto o ya dejó datos: sin eso, las cifras serían una fila de ceros. */
const hasFigures = (w: Pick<WidgetSummary, 'stats'>) => (w.stats?.views ?? 0) > 0 || (w.stats?.submissions ?? 0) > 0;

/** Lo que consiguieron entre todos en 30 días; si nadie los ha visto, una frase con lo que hay que revisar (0.84.0). */
function Totals({ widgets, store }: { widgets: WidgetSummary[]; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sites = useOnsiteOptions(workspace.id).data?.sites ?? [];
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
    const n = (v: number) => formatNumber(v, workspace.locale);
    if (!widgets.some(hasFigures)) {
        const active = widgets.filter((w) => w.status === 'active').length;
        return (
            <p className="igr:mb-4 igr:text-support igr:text-muted-foreground">
                {active > 0 ? t('onsite.totals.noViews', { count: active }) : t('onsite.totals.noneActive')}{' '}
                {active > 0 ? (
                    <Link to={reviewSitePath(workspace.id, sites)} className={cn('igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline', TOUCH_LINE)}>
                        {t('onsite.totals.check')}
                    </Link>
                ) : null}
            </p>
        );
    }
    return (
        <Card className="igr:mb-6 igr:overflow-hidden">
            <FigureStrip bleed label={t('onsite.totals.label')} className="igr:border-t-0">
                <FigureItem size="lg" label={t('onsite.totals.views')} value={n(sum.views)} />
                <FigureItem
                    size="lg"
                    label={t('onsite.totals.captures')}
                    value={n(sum.submissions)}
                    hint={sum.fresh > 0 ? t('onsite.totals.fresh', { count: sum.fresh, n: n(sum.fresh) }) : undefined}
                />
                <FigureItem
                    size="lg"
                    label={t('onsite.totals.rate')}
                    value={sum.capViews > 0 ? formatPercent(sum.submissions / sum.capViews, workspace.locale, 1) : '—'}
                    help={t('onsite.totals.rateHelp')}
                />
                {store ? (
                    <FigureItem size="lg" label={t('onsite.totals.revenue')} value={formatMoney(sum.revenue, workspace.currency, workspace.locale)} help={t('onsite.totals.revenueHelp')} />
                ) : null}
            </FigureStrip>
        </Card>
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
    if (blockedByError(options)) return <ErrorState error={options.error} onRetry={() => void options.refetch()} />;
    if (options.isPending) {
        return (
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-3">
                {[0, 1, 2].map((i) => (
                    <Skeleton key={i} className="igr:h-44 igr:rounded-xl" />
                ))}
            </div>
        );
    }
    const templates = templatesFor(options.data.templates, audience, options.data);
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
            <StaleLine query={options} />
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
                        <li key={tpl.key} className="igr:min-w-0">
                            <Card className="igr:flex igr:h-full igr:flex-col igr:p-3">
                                <TemplateThumb templateKey={tpl.key} name={t(`onsite.templates.${tpl.key}.name`)} icon={Icon} />
                                <div className="igr:mt-3 igr:flex-1 igr:px-1">
                                    <h3 className="igr:text-body igr:font-medium">{t(`onsite.templates.${tpl.key}.name`)}</h3>
                                    <p className="igr:text-support igr:text-muted-foreground">
                                        {t(`onsite.templates.${tpl.key}.description`)}
                                        {tpl.gives_coupon ? <span className="igr:text-foreground"> {t('onsite.gallery.withCoupon')}</span> : null}
                                    </p>
                                </div>
                                {canManage ? (
                                    <Button
                                        className="igr:mt-3 igr:mb-1 igr:ml-1 igr:self-start"
                                        size="sm"
                                        variant="soft"
                                        loading={busy}
                                        disabled={create.isPending && !busy}
                                        aria-label={t('onsite.ideas.useNamed', { name: t(`onsite.templates.${tpl.key}.name`) })}
                                        onClick={() => use(tpl)}
                                    >
                                        {t('onsite.gallery.use')}
                                    </Button>
                                ) : null}
                            </Card>
                        </li>
                    );
                })}
            </ul>
            {audience.store && !couponsWork(options.data) ? <p className="igr:text-support igr:text-muted-foreground">{t('onsite.gallery.noCoupons')}</p> : null}
            {canManage ? (
                <div className="igr:border-t igr:pt-4">
                    {blank ? (
                        <BlankForm />
                    ) : (
                        <button
                            type="button"
                            onClick={() => setBlank(true)}
                            className={cn('igr:rounded-sm igr:text-support igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline', TOUCH_LINE)}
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
    const kinds = KINDS.filter((k) => (audience.store || !STORE_ONLY.includes(k)) && (!options.data || (kindWorks(options.data, k) && (k !== 'spin_wheel' || couponsWork(options.data)))));
    const [kind, setKind] = useState<WidgetKind>(kinds[0] ?? 'popup');
    const [name, setName] = useState('');
    const [site, setSite] = useState('');
    const sites = options.data?.sites ?? [];
    return (
        <form
            className="igr:grid igr:gap-3 igr:sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] igr:sm:items-end"
            onSubmit={(e) => {
                e.preventDefault();
                create.mutate({ name: name.trim() || t(`onsite.kinds.${kind}.name`), kind, site_id: site || null }, { onSuccess: (w) => void navigate(`/w/${workspace.id}/en-el-sitio/${w.id}`) });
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

    if (blockedByError(widgets)) return <ErrorState error={widgets.error} onRetry={() => void widgets.refetch()} />;
    if (widgets.isPending) return <Skeleton className="igr:h-40 igr:rounded-xl" />;
    if (widgets.data.length === 0) {
        return <p className="igr:text-support igr:text-muted-foreground">{t('onsite.empty.archived')}</p>;
    }
    // Filtrar por estado (0.59.0): solo con más de un estado en la lista; un filtro que se quedó vacío vuelve a «Todos».
    const counts = archived ? [] : filterCounts(widgets.data);
    const active = counts.some((c) => c.filter === filter) ? filter : 'all';
    const rows = filterRows(widgets.data, active);
    const rule = (w: WidgetSummary) => listRule(w, t, options.data);
    const seen = widgets.data.some(hasFigures);
    return (
        <>
            <StaleLine query={widgets} />
            {counts.length > 2 || seen ? (
                <div className="igr:mb-3 igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2">
                    {counts.length > 2 ? (
                        <SegmentedControl
                            label={t('onsite.list.filter')}
                            value={active}
                            onChange={setFilter}
                            options={counts.map((c) => ({ value: c.filter, label: t(`onsite.list.filters.${c.filter}`, { count: c.count }) }))}
                        />
                    ) : null}
                    {seen ? <p className="igr:ml-auto igr:text-caption igr:text-muted-foreground">{t('onsite.list.window')}</p> : null}
                </div>
            ) : null}
            <Card className="igr:overflow-hidden">
                {/* Tabla desde la tableta y filas en el celular (0.34.0, W12): el mismo dato, sin desbordar. */}
                <div className="igr:hidden igr:md:block">
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('onsite.list.name')}</TH>
                                <TH className="igr:w-36">{t('onsite.list.status')}</TH>
                                {seen ? (
                                    <>
                                        <TH className="igr:text-right">{t('onsite.list.views')}</TH>
                                        <TH className="igr:text-right">{t('onsite.list.submissions')}</TH>
                                        <TH className="igr:text-right">{t('onsite.list.rate')}</TH>
                                        {audience.orders ? <TH className="igr:text-right">{t('onsite.list.revenue')}</TH> : null}
                                    </>
                                ) : null}
                                <TH className="igr:w-12">
                                    <span className="igr:sr-only">{t('onsite.actions.more')}</span>
                                </TH>
                            </TR>
                        </THead>
                        <TBody>
                            {rows.map((w) => (
                                <WidgetRow key={w.id} widget={w} store={audience.orders} rule={rule(w)} figures={seen} />
                            ))}
                        </TBody>
                    </Table>
                </div>
                <ul className={cn(CARD_ROWS, 'igr:md:hidden')} aria-label={t('onsite.list.mobile')}>
                    {rows.map((w) => (
                        <WidgetCard key={w.id} widget={w} store={audience.orders} rule={rule(w)} />
                    ))}
                </ul>
            </Card>
        </>
    );
}

/** Lo que es, en una línea de texto: el tipo, si da cupón, la prueba A/B y cuándo se muestra. */
function useAbout() {
    const { t } = useTranslation();
    return (w: Pick<WidgetSummary, 'kind' | 'gives_coupon' | 'variants_count'>, rule = '') =>
        [t(`onsite.kinds.${w.kind}.name`), w.gives_coupon ? t('onsite.list.coupon') : null, w.variants_count > 1 ? t('onsite.list.ab', { count: w.variants_count }) : null, rule || null]
            .filter(Boolean)
            .join(' · ');
}

const NONE = <span className="igr:text-muted-foreground/60">—</span>;

function WidgetRow({ widget: w, store, rule, figures }: { widget: WidgetSummary; store: boolean; rule: string; figures: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canManage = useCan('manageMarketing');
    const actions = useWidgetActions(workspace.id, w.id);
    const about = useAbout()(w, rule);
    // Lo que nadie ha visto no tiene cifras: una raya tenue, no una fila de ceros.
    const s = hasFigures(w) ? w.stats : null;
    // Los de la tienda (barra, botón fijo, sugeridos, popularidad) no piden datos: sin envíos ni tasa.
    const noData = isConversion(w.kind);

    return (
        <TR>
            <TD className="igr:min-w-56 igr:max-w-[34rem]">
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                    <KindGlyph kind={w.kind} />
                    <span className="igr:min-w-0">
                        <Link to={`/w/${workspace.id}/en-el-sitio/${w.id}`} className="igr:block igr:truncate igr:font-medium igr:text-foreground igr:hover:underline">
                            {w.name}
                        </Link>
                        {/* Una línea; la frase entera queda en el título. */}
                        <span className="igr:mt-0.5 igr:block igr:truncate igr:text-caption igr:text-muted-foreground" title={about}>
                            {about}
                        </span>
                    </span>
                </span>
            </TD>
            <TD>
                <StatusText status={w.status} live={w.live} />
            </TD>
            {figures ? (
                <>
                    <TD className="igr:text-right igr:tabular-nums">{s ? formatNumber(s.views, workspace.locale) : NONE}</TD>
                    <TD className="igr:text-right igr:tabular-nums">{s && !noData ? formatNumber(s.submissions, workspace.locale) : NONE}</TD>
                    <TD className="igr:text-right igr:tabular-nums">{!noData && s?.submit_rate != null ? formatPercent(s.submit_rate, workspace.locale, 1) : NONE}</TD>
                    {store ? (
                        <TD className="igr:text-right igr:font-medium igr:tabular-nums">{s && Number(s.revenue) > 0 ? formatMoney(s.revenue, workspace.currency, workspace.locale) : NONE}</TD>
                    ) : null}
                </>
            ) : null}
            <TD className="igr:text-right">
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

/** La fila de un widget en el celular: nombre y estado, qué es y, si alguien ya lo vio, lo que consiguió en palabras. */
export function WidgetCard({ widget: w, store, rule = '' }: { widget: WidgetSummary; store: boolean; rule?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const about = useAbout()(w, rule);
    const s = w.stats;
    const n = (v: number) => formatNumber(v, workspace.locale);
    const figures =
        !s || !hasFigures(w)
            ? []
            : [
                  t('onsite.list.phone.views', { count: s.views, n: n(s.views) }),
                  isConversion(w.kind)
                      ? null
                      : t(s.submit_rate != null ? 'onsite.list.phone.submissionsRate' : 'onsite.list.phone.submissions', {
                            count: s.submissions,
                            n: n(s.submissions),
                            rate: formatPercent(s.submit_rate ?? 0, workspace.locale, 1),
                        }),
                  store && Number(s.revenue) > 0 ? t('onsite.list.phone.revenue', { amount: formatMoney(s.revenue, workspace.currency, workspace.locale) }) : null,
              ].filter(Boolean);
    return (
        <li>
            <Link to={`/w/${workspace.id}/en-el-sitio/${w.id}`} className="igr:block igr:px-4 igr:py-3 igr:outline-none igr:hover:bg-accent/60 igr:focus-visible:bg-accent/60">
                <span className="igr:flex igr:items-start igr:gap-3">
                    <KindGlyph kind={w.kind} className="igr:mt-0.5" />
                    <span className="igr:min-w-0 igr:flex-1">
                        <span className="igr:flex igr:min-w-0 igr:items-start igr:justify-between igr:gap-3">
                            <span className="igr:min-w-0 igr:text-body igr:font-medium">{w.name}</span>
                            <span className="igr:shrink-0">
                                <StatusText status={w.status} live={w.live} />
                            </span>
                        </span>
                        <span className="igr:mt-0.5 igr:line-clamp-2 igr:text-support igr:text-muted-foreground">{about}</span>
                        {figures.length > 0 ? <span className="igr:mt-1 igr:block igr:text-support igr:tabular-nums">{figures.join(' · ')}</span> : null}
                    </span>
                </span>
            </Link>
        </li>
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
    const ideas = templatesFor(options.data.templates, audience, options.data)
        .filter((tpl) => !used.has(tpl.kind))
        .slice(0, 3);
    if (ideas.length === 0) return null;
    return (
        <section className="igr:mt-8 igr:space-y-3" aria-labelledby="onsite-more-ideas">
            <div>
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-3">
                    <h2 id="onsite-more-ideas" className="igr:min-w-0 igr:text-section igr:font-semibold">
                        {t('onsite.ideas.title')}
                    </h2>
                    <button
                        type="button"
                        onClick={onAll}
                        aria-label={t('onsite.ideas.allNamed')}
                        className={cn('igr:shrink-0 igr:rounded-sm igr:text-support igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline', TOUCH_LINE)}
                    >
                        {t('onsite.ideas.all')}
                    </button>
                </div>
                <p className="igr:text-support igr:text-muted-foreground">{t('onsite.ideas.description')}</p>
            </div>
            <ul className="igr:grid igr:gap-3 igr:md:grid-cols-3">
                {ideas.map((tpl) => {
                    const busy = create.isPending && create.variables.template === tpl.key;
                    return (
                        <li key={tpl.key} className="igr:min-w-0">
                            <Card className="igr:flex igr:h-full igr:flex-col igr:gap-3 igr:p-3">
                                <TemplateThumb templateKey={tpl.key} name={t(`onsite.templates.${tpl.key}.name`)} icon={KIND_ICON[tpl.kind]} />
                                <div className="igr:flex igr:flex-1 igr:items-start igr:gap-3 igr:px-1 igr:pb-1">
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <p className="igr:text-body igr:font-medium">{t(`onsite.templates.${tpl.key}.name`)}</p>
                                        <p className="igr:text-support igr:text-muted-foreground">{t(`onsite.templates.${tpl.key}.result`)}</p>
                                    </div>
                                    <Button
                                        size="sm"
                                        variant="soft"
                                        className="igr:shrink-0"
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
                                        {t('onsite.ideas.use')}
                                    </Button>
                                </div>
                            </Card>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
