import { Rocket } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCardSkeleton } from '@/components/ui/stat-card';
import { FilterTabs, Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { navContext, NAV_GROUPS, type NavGroup } from '@/components/layout/nav';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { DetailSheet } from '@/features/home/DetailSheet';
import { blockedByError } from '@/lib/staleQuery';
import { sellsByChat } from '@/lib/webs';
import { forYou, useStrategies } from './api';
import { filterCatalog, goalCounts, hiddenCount, monthRevenue, relevantGoals, revenueChange, sharedBlocker, statusGroup, workCounts, yourStrategies, type CatalogFilter, type StatusFilter } from './presentation';
import { BlockerBanner, GoalRail, MonthSummary, OutsideStrategies, StartHere } from './CatalogParts';
import { StrategyCard } from './StrategyCard';
import { StrategyList } from './StrategyRow';
import { StrategySheet } from './StrategySheet';
import { ToolsCatalog } from './ToolsCatalog';
import type { StrategyGoal, StrategyKey, StrategySummary } from './types';
import { YourStrategies } from './YourStrategies';

/*
 * Estrategias (docs/diseno/rediseno-v2.md §6): el catálogo que traduce los módulos a resultados. Arriba lo que ya
 * generan y «Recomendadas para ti» (según la vertical); después todo el catálogo por objetivo, con filtros por
 * objetivo y estado en la URL (?objetivo=…&estado=…&todas=1). El detalle se abre en una hoja en
 * /estrategias/:clave, así se puede enlazar desde el Inicio, «Para hoy» y las recomendaciones.
 *
 * 0.15.0 (docs/diseno/enfoque-v3.md §2.1): la pestaña «Herramientas» (`?vista=herramientas&grupo=…`) muestra todas las
 * herramientas, en uso o no; ahí llegan `/mensajes` y `/en-tu-web`, que dejaron de ser secciones.
 *
 * 0.34.0 (revisión de módulos A7): «Tus estrategias» va arriba con el dinero de cada una, su cambio frente al mes anterior
 * y «Ver los pedidos»; en el celular el objetivo se elige con una lista, así queda una sola barra de pestañas.
 *
 * 0.84.0 (rediseño v5): las recomendadas llevan su maqueta y el catálogo completo va en filas, una tarjeta por objetivo; lo
 * que falta en varias y lo que todavía no trae ventas se dice una sola vez.
 */

const STATUS_FILTERS: StatusFilter[] = ['all', 'on', 'ready', 'setup', 'soon'];

function PageSkeleton() {
    return (
        <div aria-busy>
            <Skeleton className="igr:h-8 igr:w-48" />
            <Skeleton className="igr:mt-2 igr:mb-5 igr:h-5 igr:w-96 igr:max-w-full" />
            <Skeleton className="igr:mb-6 igr:h-9 igr:w-64" />
            <div className="igr:grid igr:gap-4 igr:xl:grid-cols-[20rem_minmax(0,1fr)]">
                <StatCardSkeleton className="igr:h-[212px] igr:sm:h-[212px]" />
                <Skeleton className="igr:h-[212px] igr:rounded-xl" />
            </div>
            <Skeleton className="igr:mt-8 igr:h-6 igr:w-56" />
            <div className="igr:mt-4 igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                {Array.from({ length: 3 }, (_, i) => (
                    <Skeleton key={i} className="igr:h-72 igr:rounded-xl" />
                ))}
            </div>
        </div>
    );
}

export function StrategiesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const { key } = useParams();
    const [params, setParams] = useSearchParams();
    const catalog = useStrategies(workspace.id);
    const [orders, setOrders] = useState<StrategySummary | null>(null);
    const canOpenChats = useCan('useInbox');
    const canSeeNames = useCan('viewAllContacts');
    const base = `/w/${workspace.id}`;
    const view = params.get('vista') === 'herramientas' ? 'tools' : 'catalog';
    const rawGroup = params.get('grupo');
    const toolGroup = (NAV_GROUPS as readonly string[]).includes(rawGroup ?? '') ? (rawGroup as NavGroup) : null;
    const setView = (next: 'catalog' | 'tools', group: NavGroup | null = null) => {
        const out = new URLSearchParams();
        if (next === 'tools') {
            out.set('vista', 'herramientas');
            if (group) out.set('grupo', group);
        }
        setParams(out, { replace: true });
    };

    const filter: CatalogFilter = {
        goal: (params.get('objetivo') as StrategyGoal | null) ?? 'all',
        status: STATUS_FILTERS.includes(params.get('estado') as StatusFilter) ? (params.get('estado') as StatusFilter) : 'all',
        showAll: params.get('todas') === '1',
    };
    const setFilter = (patch: Partial<CatalogFilter>) => {
        const next = { ...filter, ...patch };
        const out = new URLSearchParams();
        if (next.goal !== 'all') out.set('objetivo', next.goal);
        if (next.status !== 'all') out.set('estado', next.status);
        if (next.showAll) out.set('todas', '1');
        setParams(out, { replace: true });
    };

    const data = catalog.data;
    const groups = data ? filterCatalog(data, filter) : [];
    const query = params.toString();
    const open = (k: StrategyKey) => `${base}/estrategias/${k}${query ? `?${query}` : ''}`;
    const selected = key ? data?.data.find((s) => s.key === key) : undefined;

    if (blockedByError(catalog)) {
        return <ErrorState error={catalog.error} onRetry={() => void catalog.refetch()} />;
    }
    if (!data) {
        return <PageSkeleton />;
    }

    // Donde no llegan pedidos (0.95.0) lo que trajo cada una son ventas del chat: cobros y negocios ganados.
    const inSales = data.business_type === 'services' || sellsByChat(workspace);
    const on = data.data.filter((s) => statusGroup(s.status) === 'on');
    const ready = data.data.filter((s) => s.relevant && statusGroup(s.status) === 'ready');
    const revenue = monthRevenue(data.data);
    const change = revenueChange(revenue, data.previous?.revenue);
    const yours = yourStrategies(data.data);
    const recommended = forYou(data);
    const goals = relevantGoals(data, filter.showAll);
    const hidden = hiddenCount(data);
    const filtered = filter.goal !== 'all' || filter.status !== 'all';
    const blocker = sharedBlocker(data.data);
    const counts = goalCounts(data, filter);

    return (
        <>
            <PageHeader
                title={t('nav.sections.strategies')}
                description={t(data.business_type === 'services' ? 'strategies.page.descriptionServices' : 'strategies.page.description')}
                icon={Rocket}
                tone="violet"
            />

            <StaleLine query={catalog} />
            <Tabs value={view} onValueChange={(v) => setView(v as 'catalog' | 'tools')}>
                <TabsList aria-label={t('strategies.tools.views')}>
                    <TabsTrigger value="catalog">{t('strategies.tools.catalogTab')}</TabsTrigger>
                    <TabsTrigger value="tools">{t('strategies.tools.tab')}</TabsTrigger>
                </TabsList>
                <TabsContent value="tools" className="igr:pt-6">
                    <ToolsCatalog ctx={navContext(workspace)} base={base} ws={workspace.id} strategies={data.data} group={toolGroup} onGroup={(g) => setView('tools', g)} />
                </TabsContent>
                <TabsContent value="catalog" className="igr:pt-6">
                    {/* 0.61.0: la cifra que importa a la izquierda y, al lado, lo que trajo cada una (o por dónde empezar). */}
                    {!filtered ? (
                        <div className="igr:grid igr:gap-4 igr:xl:grid-cols-[20rem_minmax(0,1fr)]">
                            <MonthSummary revenue={revenue} currency={data.currency} change={change} work={workCounts(on)} ready={ready.length} />
                            {yours.length > 0 ? (
                                <YourStrategies strategies={yours} currency={data.currency} services={inSales} open={open} onOrders={setOrders} />
                            ) : recommended[0] ? (
                                <StartHere strategy={recommended[0]} to={open(recommended[0].key)} />
                            ) : null}
                        </div>
                    ) : null}

                    {!filtered ? <OutsideStrategies others={data.others} currency={data.currency} base={base} className="igr:mt-3" /> : null}

                    {blocker && !filtered ? <BlockerBanner blocker={blocker} base={base} /> : null}

                    {recommended.length > 0 && !filtered ? (
                        <section className="igr:mt-8" aria-labelledby="str-for-you">
                            <div className="igr:mb-4">
                                <h2 id="str-for-you" className="igr:text-section igr:font-semibold igr:text-foreground">
                                    {t('strategies.page.forYou')}
                                </h2>
                                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">
                                    {t('strategies.page.forYouHint', {
                                        vertical: t(`strategies.verticals.${data.vertical}`),
                                    })}
                                </p>
                            </div>
                            <div className="igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                                {/* En el celular van las tres primeras: las demás están justo debajo, en todas. */}
                                {recommended.map((s, i) => (
                                    <StrategyCard key={s.key} strategy={s} to={open(s.key)} quietFix={blocker?.requirement.key ?? null} className={i > 2 ? 'igr:max-md:hidden' : undefined} />
                                ))}
                            </div>
                        </section>
                    ) : null}

                    <section className="igr:mt-10" aria-labelledby="str-all">
                        <div className="igr:mb-4 igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:items-end igr:lg:justify-between">
                            <div className="igr:min-w-0">
                                <h2 id="str-all" className="igr:text-section igr:font-semibold igr:text-foreground">
                                    {t('strategies.page.all')}
                                </h2>
                                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('strategies.page.allHint')}</p>
                            </div>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                {/* En el celular el objetivo va en una lista: una sola barra de pestañas (0.34.0, A7). */}
                                <Label htmlFor="str-goal" className="igr:sr-only">
                                    {t('strategies.filters.goal')}
                                </Label>
                                <Select
                                    id="str-goal"
                                    value={filter.goal}
                                    onChange={(e) => setFilter({ goal: e.target.value as CatalogFilter['goal'] })}
                                    className="igr:w-auto igr:min-w-40 igr:flex-1 igr:sm:hidden"
                                >
                                    <option value="all">{t('strategies.filters.anyGoal')}</option>
                                    {goals.map((g) => (
                                        <option key={g.key} value={g.key}>
                                            {g.name}
                                        </option>
                                    ))}
                                </Select>
                                <Label htmlFor="str-status" className="igr:shrink-0 igr:text-support igr:text-muted-foreground igr:max-sm:sr-only">
                                    {t('strategies.filters.status')}
                                </Label>
                                <Select
                                    id="str-status"
                                    value={filter.status}
                                    onChange={(e) =>
                                        setFilter({
                                            status: e.target.value as StatusFilter,
                                        })
                                    }
                                    className="igr:w-auto igr:min-w-40 igr:max-sm:flex-1 igr:sm:min-w-44"
                                >
                                    {STATUS_FILTERS.map((s) => (
                                        <option key={s} value={s}>
                                            {t(s === 'all' ? 'strategies.filters.anyStatus' : `strategies.filters.${s}`)}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        </div>
                        {/* Entre el celular y el escritorio grande, los objetivos en pestañas; desde xl, en la columna de la izquierda. */}
                        <FilterTabs
                            label={t('strategies.filters.goal')}
                            value={filter.goal}
                            onChange={(goal) => setFilter({ goal })}
                            options={[{ value: 'all' as const, label: t('strategies.filters.allGoals') }, ...goals.map((g) => ({ value: g.key, label: g.name }))]}
                            className="igr:max-sm:hidden igr:xl:hidden"
                        />

                        <div className="igr:xl:grid igr:xl:grid-cols-[13.5rem_minmax(0,1fr)] igr:xl:gap-8">
                            <GoalRail goals={goals} counts={counts} value={filter.goal} onChange={(goal) => setFilter({ goal })} />
                            <div className="igr:min-w-0">
                                {groups.length === 0 ? (
                                    <EmptyState
                                        size="compact"
                                        illustration="search"
                                        title={t('strategies.filters.emptyTitle')}
                                        description={t('strategies.filters.emptyBody')}
                                        action={
                                            <Button
                                                variant="outline"
                                                onClick={() =>
                                                    setFilter({
                                                        goal: 'all',
                                                        status: 'all',
                                                    })
                                                }
                                            >
                                                {t('strategies.filters.clear')}
                                            </Button>
                                        }
                                        className="igr:mt-6 igr:xl:mt-0"
                                    />
                                ) : (
                                    <div className="igr:mt-4 igr:space-y-4 igr:xl:mt-0">
                                        {groups.map(({ goal, items }) => (
                                            <section key={goal.key} aria-labelledby={`str-goal-${goal.key}`} className="igr:scroll-mt-4">
                                                <Card className="igr:overflow-hidden">
                                                    <CardHeading as="h3" id={`str-goal-${goal.key}`} title={goal.name} description={goal.description} className="igr:sm:pb-4" />
                                                    <StrategyList strategies={items} currency={data.currency} open={open} quietFix={filtered ? null : (blocker?.requirement.key ?? null)} showResults={filtered} />
                                                </Card>
                                            </section>
                                        ))}
                                    </div>
                                )}

                                {hidden > 0 ? (
                                    <div className="igr:mt-6 igr:flex igr:justify-center">
                                        <Button variant="ghost" className="igr:h-auto igr:min-h-9 igr:py-2 igr:whitespace-normal" onClick={() => setFilter({ showAll: !filter.showAll })}>
                                            {filter.showAll
                                                ? t('strategies.filters.hideOthers')
                                                : t('strategies.filters.showOthers', {
                                                      count: hidden,
                                                  })}
                                        </Button>
                                    </div>
                                ) : null}
                            </div>
                        </div>
                    </section>
                </TabsContent>
            </Tabs>

            <DetailSheet
                ws={workspace.id}
                base={base}
                metric={orders ? 'strategy_sales' : null}
                period="month"
                strategy={orders?.key ?? null}
                title={orders ? t(inSales ? 'strategies.yours.salesTitle' : 'strategies.yours.ordersTitle', { name: orders.name }) : undefined}
                can={{ open_chats: canOpenChats, open_sales: true, see_names: canSeeNames, manage_agent: false }}
                onClose={() => setOrders(null)}
            />

            <StrategySheet
                strategyKey={(key as StrategyKey | undefined) ?? null}
                summary={selected}
                open={key !== undefined}
                onOpenChange={(next) => {
                    if (!next) void navigate(`${base}/estrategias${query ? `?${query}` : ''}`, { replace: true });
                }}
                base={base}
            />
        </>
    );
}
