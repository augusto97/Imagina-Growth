import { ArrowRight, BarChart3 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, NavLink, useNavigate, useParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { HScroll } from '@/components/ui/hscroll';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Select } from '@/components/ui/input';
import { useSites } from '@/api/queries';
import { NoAccess } from '@/app/NoAccess';
import type { Site } from '@/api/types';
import { StaleLine } from '@/components/StaleLine';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useSaveToSheet } from '@/features/sheets/useSaveToSheet';
import { SitesHealthNotice, trackerMissing } from '@/features/sites/SiteHealth';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { useDashboard, useMetricCatalog } from './api';
import type { DashboardDataMap, DashboardResponse, DashboardSlug, MetricDefinition } from './api';
import { FilterBar } from './components/FilterBar';
import { FilterNotes } from './components/FilterNotes';
import { OrdersWithoutRate } from './components/OrdersWithoutRate';
import { ComparedAbove, DashboardSkeleton } from './components/StatTile';
import { ChannelsDashboard } from './dashboards/ChannelsDashboard';
import { CustomersDashboard } from './dashboards/CustomersDashboard';
import { FunnelDashboard } from './dashboards/FunnelDashboard';
import { MessagingDashboard } from './dashboards/MessagingDashboard';
import { CouponsDashboard, GeographyDashboard, HdyhauDashboard, ProfitabilityDashboard, SearchesDashboard, ServicesDashboard } from './dashboards/MoreDashboards';
import { OverviewDashboard } from './dashboards/OverviewDashboard';
import { ProductsDashboard } from './dashboards/ProductsDashboard';
import { makeFormatters } from './format';
import { useAnalyticsParams } from './params';
import { dashboardHref, slugFromPath } from './paths';
import { resultsAudience, TRAFFIC_ONLY, TRAFFIC_PARTIAL, visibleDashboards, visibleGroups } from './results';

/** Cuántas cifras tiene arriba cada tablero (para que el esqueleto mida lo mismo y nada salte al llegar). */
const TILES: Partial<Record<DashboardSlug, number>> = { overview: 8, funnel: 4, customers: 4, searches: 2, coupons: 4, profitability: 4, services: 4, hdyhau: 2, messaging: 4 };

/** Sin sesiones ni pedidos en el rango: no hay nada que dibujar. */
function isEmpty(slug: DashboardSlug, data: unknown): boolean {
    if (slug === 'overview') {
        const d = data as DashboardDataMap['overview'];
        return (d.kpis.sessions ?? 0) === 0 && (d.kpis.orders ?? 0) === 0 && (d.kpis.revenue ?? 0) === 0 && (d.kpis.cod_pending_orders ?? 0) === 0;
    }
    if (slug === 'funnel') {
        return ((data as DashboardDataMap['funnel']).steps[0]?.value ?? 0) === 0;
    }
    if (slug === 'searches') {
        return (data as DashboardDataMap['searches']).total_searches === 0;
    }
    return false;
}

/** Respuesta de cualquier tablero, discriminada por `dashboard`. */
type AnyDashboardResponse = { [K in DashboardSlug]: Omit<DashboardResponse<DashboardDataMap[K]>, 'dashboard'> & { dashboard: K } }[DashboardSlug];

function DashboardView({
    response,
    base,
    catalog,
    noTracking,
}: {
    response: AnyDashboardResponse;
    base: string;
    catalog: Record<string, MetricDefinition> | undefined;
    noTracking: boolean;
}) {
    const { workspace } = useWorkspace();
    const common = { fmt: makeFormatters(workspace.locale, response.currency, workspace.timezone), base, catalog, noTracking };
    switch (response.dashboard) {
        case 'overview':
            return <OverviewDashboard response={response} data={response.data} {...common} />;
        case 'funnel':
            return <FunnelDashboard response={response} data={response.data} {...common} />;
        case 'channels':
            return <ChannelsDashboard response={response} data={response.data} {...common} />;
        case 'customers':
            return <CustomersDashboard response={response} data={response.data} {...common} />;
        case 'products':
            return <ProductsDashboard response={response} data={response.data} {...common} />;
        case 'searches':
            return <SearchesDashboard response={response} data={response.data} {...common} />;
        case 'geography':
            return <GeographyDashboard response={response} data={response.data} {...common} />;
        case 'coupons':
            return <CouponsDashboard response={response} data={response.data} {...common} />;
        case 'messaging':
            return <MessagingDashboard response={response} data={response.data} {...common} />;
        case 'profitability':
            return <ProfitabilityDashboard response={response} data={response.data} {...common} />;
        case 'services':
            return <ServicesDashboard response={response} data={response.data} {...common} />;
        case 'hdyhau':
            return <HdyhauDashboard response={response} data={response.data} {...common} />;
    }
}

/** Hasta cuántos tableros caben como pestañas también en el celular. */
const FEW = 4;

/**
 * Navegación entre los tableros: solo los que aplican al negocio, en una fila de pestañas. El grupo (ventas, clientes, tráfico…) se nota
 * por una línea entre ellos y lo oye un lector de pantalla: su nombre encima repetía el de la primera pestaña («Ventas» sobre «Ventas») y,
 * con dos tableros, parecía un error (0.84.0). En el celular, con más de cuatro, un selector con los grupos.
 */
export function DashboardNav({ slug, groups, base, search }: { slug: DashboardSlug; groups: { key: string; dashboards: DashboardSlug[] }[]; base: string; search: string }) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const total = groups.reduce((sum, g) => sum + g.dashboards.length, 0);
    const few = total <= FEW;
    if (total <= 1) {
        return null;
    }
    return (
        <>
            {few ? null : (
                <div className="igr:mb-4 igr:md:hidden">
                    <Select aria-label={t('analytics.picker')} value={slug} onChange={(e) => void navigate(dashboardHref(base, e.target.value as DashboardSlug, search))}>
                        {groups.map((g) => (
                            <optgroup key={g.key} label={t(`analytics.groups.${g.key}`)}>
                                {g.dashboards.map((d) => (
                                    <option key={d} value={d}>
                                        {t(`analytics.dashboards.${d}`)}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </Select>
                </div>
            )}
            <nav aria-label={t('analytics.dashboardsLabel')} className={cn('igr:mb-4', !few && 'igr:hidden igr:md:block')}>
                <HScroll className="igr:max-w-full igr:border-b">
                    <div className="igr:flex igr:w-max igr:items-center">
                        {groups.map((g, i) => (
                            <div
                                key={g.key}
                                role={few ? undefined : 'group'}
                                aria-label={few ? undefined : t(`analytics.groups.${g.key}`)}
                                className={cn('igr:flex igr:shrink-0 igr:items-center igr:gap-1', !few && i > 0 && 'igr:before:mx-2 igr:before:h-4 igr:before:w-px igr:before:bg-border')}
                            >
                                {g.dashboards.map((d) => (
                                    <NavLink
                                        key={d}
                                        end
                                        to={dashboardHref(base, d, search)}
                                        className={({ isActive }) =>
                                            cn(
                                                'igr:-mb-px igr:flex igr:shrink-0 igr:items-center igr:rounded-t-md igr:border-b-2 igr:border-transparent igr:px-3 igr:py-2 igr:text-support igr:font-medium igr:whitespace-nowrap igr:text-muted-foreground igr:transition-colors igr:hover:text-foreground igr:focus-visible:-outline-offset-2 igr:pointer-coarse:min-h-10',
                                                isActive && 'igr:border-primary igr:text-foreground',
                                            )
                                        }
                                    >
                                        {t(`analytics.dashboards.${d}`)}
                                    </NavLink>
                                ))}
                            </div>
                        ))}
                    </div>
                </HScroll>
            </nav>
        </>
    );
}

/** Sin las visitas del navegador, el embudo y las búsquedas no tienen qué mostrar: se dice qué falta y dónde arreglarlo. */
function TrackerMissing({ site, base }: { site: Site | undefined; base: string }) {
    const { t } = useTranslation();
    return (
        <EmptyState
            illustration="web"
            title={t('analytics.trackerMissing.title')}
            description={t('analytics.trackerMissing.description', { host: site?.host ?? t('analytics.trackerMissing.yourSite') })}
            action={
                <Button asChild>
                    <Link to={site ? `${base}/sitios/${site.id}` : `${base}/sitios`}>
                        {t('analytics.trackerMissing.action')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            }
            steps={[t('analytics.trackerMissing.step1'), t('analytics.trackerMissing.step2'), t('analytics.trackerMissing.step3')]}
        />
    );
}

export function AnalyticsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canView = useCan('viewDashboards');
    const { dashboard: path } = useParams();
    const slug = slugFromPath(path);
    const audience = resultsAudience(workspace);
    const visible = visibleDashboards(audience);
    const allowed = slug !== null && visible.includes(slug);
    const { params, update, query, search } = useAnalyticsParams(workspace.timezone, workspace.id);
    const result = useDashboard(workspace.id, slug ?? 'overview', query, canView && allowed);
    const catalog = useMetricCatalog(workspace.id);
    const canViewSites = useCan('viewSites');
    const sites = useSites(workspace.id, canViewSites);
    const base = `/w/${workspace.id}`;
    const fmt = makeFormatters(workspace.locale, result.data?.currency ?? workspace.currency, workspace.timezone);
    // «Guardar en una hoja» (0.90.0): cada venta, en Ventas.
    const sheet = useSaveToSheet({ subject: 'sales' });

    if (!canView) {
        return <NoAccess />;
    }
    if (slug === null) {
        return (
            <EmptyState
                icon={BarChart3}
                as="h1"
                title={t('analytics.notFound')}
                action={
                    <Button asChild variant="outline">
                        <Link to={`${base}/resultados`}>{t('analytics.backToSummary')}</Link>
                    </Button>
                }
            />
        );
    }
    // Un tablero que no aplica al negocio (p. ej. ventas en una clínica): al primero que sí aplica.
    const first = visible[0];
    if (!allowed && first !== undefined) {
        return <Navigate to={dashboardHref(base, first, search)} replace />;
    }

    const loaded = result.data?.dashboard === slug ? (result.data as AnyDashboardResponse) : undefined;
    // El aviso de salud de los sitios y el tablero se pintan juntos: si el aviso llegara después empujaría las cifras
    // hacia abajo (docs/rendimiento.md §7.1, 4).
    const response = canViewSites && sites.isPending ? undefined : loaded;
    const noTracker = (sites.data ?? []).filter((s) => trackerMissing(s.health_status));
    // Con tienda, o con ventas a la vista: sin nada de eso no hay ventas que guardar.
    const sells = slug === 'overview' && (workspace.capabilities?.store === true || (response !== undefined && !isEmpty(slug, response.data)));

    return (
        <>
            <PageHeader title={t(`analytics.dashboards.${slug}`)} description={t(`analytics.descriptions.${slug}`)} actions={sells ? sheet.button : undefined} />
            {sheet.dialog}
            <DashboardNav slug={slug} groups={visibleGroups(audience)} base={base} search={search} />
            <FilterBar params={params} update={update} period={result.data?.period} asOf={loaded?.as_of} fmt={fmt} periodOnly={slug === 'messaging'} />
            {TRAFFIC_PARTIAL.includes(slug) && response !== undefined ? <SitesHealthNotice sites={noTracker} base={base} className="igr:mb-4" /> : null}
            {response !== undefined ? <OrdersWithoutRate count={response.orders_without_rate} className="igr:mb-4" /> : null}
            {response !== undefined && slug !== 'messaging' ? <FilterNotes city={params.city} ordersWithoutDevice={response.orders_without_device} className="igr:mb-4" /> : null}
            <StaleLine query={result} />
            {blockedByError(result) ? (
                <ErrorState error={result.error} onRetry={() => void result.refetch()} />
            ) : response === undefined ? (
                <DashboardSkeleton tiles={TILES[slug] ?? 0} />
            ) : isEmpty(slug, response.data) ? (
                TRAFFIC_ONLY.includes(slug) && noTracker.length > 0 ? (
                    <TrackerMissing site={noTracker[0]} base={base} />
                ) : (
                    <EmptyState
                        illustration="results"
                        title={t('analytics.empty.title')}
                        description={t('analytics.empty.description')}
                        action={
                            params.range !== '12m' ? (
                                <Button variant="outline" onClick={() => update({ range: '12m' })}>
                                    {t('analytics.empty.widen')}
                                </Button>
                            ) : undefined
                        }
                    />
                )
            ) : (
                <div className={cn('igr:transition-opacity', result.isFetching && result.isPlaceholderData && 'igr:opacity-60')} aria-busy={result.isFetching}>
                    <ComparedAbove>
                        <DashboardView response={response} base={base} catalog={catalog.data?.metrics} noTracking={noTracker.length > 0} />
                    </ComparedAbove>
                </div>
            )}
        </>
    );
}
