import {
    ArrowRight,
    Bot,
    ChartColumn,
    ChevronRight,
    ContactRound,
    FileInput,
    Flag,
    Globe,
    HeartHandshake,
    Import,
    Lightbulb,
    ListChecks,
    Lock,
    Megaphone,
    MessageCircleMore,
    MessageCircleReply,
    MousePointerClick,
    PanelsTopLeft,
    Shapes,
    UserRoundPlus,
    Workflow,
    type LucideIcon,
} from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Ability, Workspace } from '@/api/types';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CARD_ROW_LINK } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { IconTile } from '@/components/ui/icon-tile';
import { PageHeader } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { lockResolution } from '@/components/layout/LockedPage';
import { itemLock, itemPath, itemPurpose, navContext, sectionLock, sectionName, sectionPurpose, textBusinessType, type NavContext, type NavItem, type NavLock } from '@/components/layout/nav';
import { usePageContext } from '@/components/layout/pageContext';
import { lockLabelKey } from '@/components/layout/SectionNav';
import { NotFoundPage } from '@/components/layout/guards';
import { useIntentPrefetch } from '@/app/prefetch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { SectionStrategies } from '@/features/strategies/SectionStrategies';
import type { StrategySection } from '@/features/strategies/types';
import { isSummarySection, itemStatus, nextParams, useSectionSummary, type ItemStatus, type SectionFigure, type SectionNext } from './api';

/*
 * Página de entrada de una sección (rediseño v2 §3): qué es la sección en una línea, lo que importa con cifras
 * (`GET sections/{section}`: solo números; los textos en `sectionEntry`) y lo primero que conviene hacer, con su botón.
 * Desde la v5 (docs/diseno/rediseno-v5.md) eso va en una sola pieza: lo primero arriba y debajo la franja de cifras, sin la
 * que ya dice el título y con cada una llevando a su lista. Después, lo que hay dentro con su «para qué sirve», en una lista. Lo que todavía no puede servir lleva su candado y, si toda la
 * sección espera lo mismo (la web, un canal, el plan), el aviso de arriba lo explica en lugar de «Empieza por aquí».
 *
 * Para la estructura: las cifras y `next` las arma `App\Domain\Home\Queries\SectionSummary`; sus textos, por sección,
 * en `locales/es-CO/section-entry.json` (`sectionEntry.figures.<cifra>` y `sectionEntry.next.<tipo>`).
 *
 * En Conversaciones y Clientes, debajo de las cifras, las estrategias que más ayudan ahí (0.20.0, `SectionStrategies`,
 * docs/diseno/enfoque-v3.md §2.2), sin repetir la que ya propone «Empieza por aquí».
 */

/** La pieza de arriba: lo primero que conviene hacer y, debajo, las cifras de la sección. */
const ENTRY = 'igr:overflow-hidden igr:rounded-2xl igr:border igr:bg-card igr:shadow-xs';

/** Las secciones con estrategias sugeridas. */
const STRATEGY_SECTIONS: readonly StrategySection[] = ['conversations', 'customers'];

function strategySection(key: string): StrategySection | null {
    return (STRATEGY_SECTIONS as readonly string[]).includes(key) ? (key as StrategySection) : null;
}

/**
 * La acción principal de cada sección (ruta relativa a /w/:workspaceId y su texto en sections.overview.primary.<key>).
 * Configuración propone conectar la web mientras falte y, después, invitar al equipo.
 */
export function sectionPrimary(key: string, workspace: Pick<Workspace, 'connections'>): { to: string; label: string; ability: Ability } | null {
    switch (key) {
        case 'customers':
            return { to: 'contactos/importar', label: 'customers', ability: 'editContacts' };
        case 'conversations':
            return { to: 'bandeja', label: 'conversations', ability: 'useInbox' };
        case 'messages':
            return { to: 'flujos', label: 'messages', ability: 'viewDashboards' };
        case 'onsite':
            return { to: 'en-el-sitio', label: 'onsite', ability: 'manageMarketing' };
        case 'results':
            return { to: 'analitica', label: 'results', ability: 'viewDashboards' };
        case 'settings': {
            const site = workspace.connections?.site;
            return site === 'none' || site === 'pending'
                ? { to: site === 'pending' ? 'sitios' : 'sitios?conectar=1', label: 'settings', ability: 'manageSites' }
                : { to: 'equipo?invitar=1', label: 'settingsInvite', ability: 'manageMembers' };
        }
        default:
            return null;
    }
}

/** La cifra con su unidad, en el formato del país. */
export function formatFigure(figure: Pick<SectionFigure, 'value' | 'unit'>, currency: string, locale: string): string {
    switch (figure.unit) {
        case 'money':
            return formatMoney(figure.value, currency, locale);
        case 'percent':
            return formatPercent(figure.value / 100, locale, figure.value > 0 && figure.value < 10 ? 1 : 0);
        default:
            return formatNumber(figure.value, locale);
    }
}

/** El texto de una cifra: la del dinero cambia por sección («Generado por tus mensajes»). */
export function figureKey(section: string, key: string): string {
    return key === 'money' ? `sectionEntry.figures.money.${section}` : `sectionEntry.figures.${key}`;
}

/**
 * Una herramienta de la sección: su ícono, para qué sirve y cómo está. Va como celda de una sola lista (v5): sin caja propia,
 * con la línea de pelo entre una y otra.
 */
function ItemRow({ item, base, lock, quiet, ctx, status }: { item: NavItem; base: string; lock: NavLock | null; quiet: boolean; ctx: NavContext; status: ItemStatus | null }) {
    const { t } = useTranslation();
    const intent = useIntentPrefetch();
    return (
        // Cada celda pinta su línea a la derecha y abajo; las del borde quedan debajo del marco de la lista.
        <li className="igr:-mr-px igr:-mb-px igr:min-w-0 igr:border-r igr:border-b">
            <Link
                to={itemPath(base, item)}
                {...intent(itemPath(base, item))}
                className={cn('igr:group igr:flex igr:h-full igr:min-w-0 igr:items-start igr:gap-3 igr:p-4 igr:sm:gap-3.5 igr:sm:p-5', CARD_ROW_LINK)}
            >
                <IconTile icon={item.icon} tone={lock ? 'slate' : (item.tone ?? 'indigo')} />
                <div className="igr:min-w-0 igr:flex-1">
                    <h3 className="igr:text-heading/5 igr:font-semibold igr:tracking-tight igr:text-foreground">{t(`nav.${item.key}`)}</h3>
                    {/* El texto sigue el tipo de negocio: una clínica no lee «en tu tienda» (0.59.0). */}
                    <p className="igr:mt-1 igr:line-clamp-2 igr:text-support igr:text-muted-foreground igr:sm:line-clamp-none">{itemPurpose(t, item.key, ctx)}</p>
                    {/* 0.61.0: cómo está, en una línea (conectado, cuántos son, el pago al día). */}
                    {status !== null && !lock ? (
                        <p
                            className={cn(
                                'igr:mt-2 igr:flex igr:items-center igr:gap-2 igr:text-caption igr:font-medium',
                                status.tone === 'ok' ? 'igr:text-success' : status.tone === 'warning' ? 'igr:text-warning' : 'igr:text-muted-foreground',
                            )}
                        >
                            <StatusDot tone={status.tone === 'ok' ? 'success' : status.tone} />
                            {status.count === undefined ? t(`sectionEntry.status.${status.text}`) : t(`sectionEntry.status.${status.text}`, { count: status.count })}
                        </p>
                    ) : null}
                    {lock && !quiet ? (
                        <Badge variant={lock.kind === 'plan' ? 'brand' : 'outline'} className="igr:mt-2">
                            {lock.kind === 'plan' && lock.plan ? t('ui.locked.inPlan', { plan: lock.plan }) : t(lockLabelKey(lock))}
                        </Badge>
                    ) : null}
                </div>
                {lock ? (
                    <span title={t(lockLabelKey(lock))} className="igr:mt-0.5 igr:shrink-0 igr:text-muted-foreground">
                        <Lock className="igr:size-3.5" aria-hidden />
                        <span className="igr:sr-only">{t(lockLabelKey(lock))}</span>
                    </span>
                ) : (
                    <ChevronRight
                        className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground/70 igr:transition-[opacity,translate] igr:pointer-fine:opacity-0 igr:pointer-fine:group-hover:translate-x-0.5 igr:pointer-fine:group-hover:opacity-100 igr:pointer-fine:group-focus-visible:opacity-100"
                        aria-hidden
                    />
                )}
            </Link>
        </li>
    );
}

/** Aviso cuando toda la sección espera lo mismo (sin web, sin canal, fuera del plan), con el botón para resolverlo. */
function SectionLockNotice({ lock, base }: { lock: NavLock; base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fix = lockResolution(lock);
    const canFix = workspace.abilities.includes(fix.ability);
    if (lock.kind === 'web') return null;
    const copy = lock.kind === 'site' ? 'connectFirst' : lock.kind === 'channel' ? 'channelFirst' : 'planFirst';
    return (
        <Callout
            tone="brand"
            className="igr:mb-6"
            title={t(`sections.overview.${copy}`)}
            action={
                canFix ? (
                    <Button asChild size="sm">
                        <Link to={`${base}/${fix.to}`}>
                            {t(fix.labelKey)}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                ) : undefined
            }
        >
            {t(`sections.overview.${copy}Body`)} {canFix ? null : t(`ui.locked.askAdmin.${lock.kind}`)}
        </Callout>
    );
}

/** El ícono de lo primero que conviene hacer. */
const NEXT_ICON: Readonly<Record<string, LucideIcon>> = {
    connect_site: Globe,
    finish_site: Globe,
    import_contacts: Import,
    win_back: HeartHandshake,
    create_group: Shapes,
    attend_today: ListChecks,
    first_lead: ContactRound,
    review_leads: ContactRound,
    connect_channel: MessageCircleMore,
    reply: MessageCircleReply,
    assign: UserRoundPlus,
    agent: Bot,
    first_automation: Workflow,
    campaign: Megaphone,
    first_widget: MousePointerClick,
    widgets: MousePointerClick,
    first_landing: PanelsTopLeft,
    first_contact_form: FileInput,
    landing_results: PanelsTopLeft,
    insights: Lightbulb,
    dashboards: ChartColumn,
    invite: UserRoundPlus,
};

/** La cifra que «Empieza por aquí» ya dice en su título: abajo no se repite. */
const SAID_BY_NEXT: Readonly<Record<string, string>> = {
    reply: 'waiting',
    assign: 'unassigned',
    attend_today: 'today',
    review_leads: 'open_leads',
    win_back: 'at_risk',
    insights: 'open_insights',
};

/** Las cifras que se muestran: sin la que ya dice «Empieza por aquí» y, en Configuración, ninguna (cada fila dice cómo está). */
export function shownFigures(section: string, figures: readonly SectionFigure[], next: Pick<SectionNext, 'kind'> | null | undefined): SectionFigure[] {
    if (section === 'settings') return [];
    const said = next ? SAID_BY_NEXT[next.kind] : undefined;
    return figures.filter((f) => f.key !== said);
}

/** Si dos rutas llevan a la misma pantalla (sin mirar lo que va después de «?» o «#»). */
export function samePlace(a: string, b: string): boolean {
    const clean = (path: string) => path.replace(/[?#].*$/, '');
    return clean(a) === clean(b);
}

/** «Empieza por aquí»: lo primero que conviene hacer en la sección, con por qué y su botón. */
function NextStep({ next, base }: { next: SectionNext; base: string }) {
    const { t } = useTranslation();
    const params = nextParams(next);
    return (
        <div className="igr:flex igr:flex-col igr:gap-4 igr:hero-surface igr:p-4 igr:sm:flex-row igr:sm:items-center igr:sm:p-5">
            <IconTile icon={NEXT_ICON[next.kind] ?? Flag} tone="brand" size="lg" className="igr:max-sm:hidden" />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-caption igr:font-semibold igr:text-brand-soft-foreground">{t('sectionEntry.start')}</p>
                <h2 className="igr:mt-0.5 igr:text-section igr:font-semibold igr:text-balance igr:text-foreground">{t(`sectionEntry.next.${next.kind}.title`, params)}</h2>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t(`sectionEntry.next.${next.kind}.why`, params)}</p>
            </div>
            <Button asChild className="igr:shrink-0 igr:max-sm:w-full">
                <Link to={`${base}/${next.to}`}>
                    {t(`sectionEntry.next.${next.kind}.action`, params)}
                    <ArrowRight aria-hidden />
                </Link>
            </Button>
        </div>
    );
}

/** La pieza de arriba mientras llegan los datos: del mismo alto, para que nada salte. */
function EntrySkeleton({ strip }: { strip: boolean }) {
    return (
        <div aria-hidden className={cn(ENTRY, 'igr:mb-8')}>
            <div className="igr:flex igr:items-center igr:gap-4 igr:p-4 igr:sm:p-5">
                <Skeleton className="igr:size-11 igr:rounded-xl igr:max-sm:hidden" />
                <div className="igr:flex-1 igr:space-y-2">
                    <Skeleton className="igr:h-3 igr:w-24" />
                    <Skeleton className="igr:h-5 igr:w-56 igr:max-w-full" />
                    <Skeleton className="igr:h-3.5 igr:w-80 igr:max-w-full" />
                </div>
            </div>
            {strip ? (
                <FigureStrip bleed>
                    {[0, 1, 2].map((i) => (
                        <FigureItem key={i} size="lg" label={<Skeleton className="igr:h-3 igr:w-20" />} value={<Skeleton className="igr:mt-1 igr:h-6 igr:w-14" />} />
                    ))}
                </FigureStrip>
            ) : null}
        </div>
    );
}

export function SectionHomePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const page = usePageContext();
    const key = page?.section.key ?? '';
    const summary = useSectionSummary(workspace.id, key);
    const primary = page ? sectionPrimary(key, workspace) : null;
    if (!page || page.section.items.length === 0) {
        return <NotFoundPage />;
    }
    const { section, base } = page;
    const nav = navContext(workspace);
    const lock = sectionLock(section, nav);
    const name = sectionName(t, section.key, nav.vertical);
    const data = summary.data;
    const loading = isSummarySection(key) && summary.isPending;
    const next = lock ? null : data?.next;
    const figures = shownFigures(key, data?.figures ?? [], next);
    const suggest = strategySection(key);
    // El botón de arriba no repite el de «Empieza por aquí»: mientras no se sabe cuál es, espera.
    const showPrimary = primary !== null && workspace.abilities.includes(primary.ability) && !lock && !loading && !(next && samePlace(primary.to, next.to));

    return (
        <>
            <PageHeader
                title={name}
                description={sectionPurpose(t, section.key, nav.vertical, textBusinessType(nav))}
                icon={section.icon}
                tone={section.tone}
                actions={
                    showPrimary ? (
                        <Button asChild variant="outline">
                            <Link to={`${base}/${primary.to}`}>{t(`sections.overview.primary.${primary.label}`)}</Link>
                        </Button>
                    ) : undefined
                }
            />
            {lock ? <SectionLockNotice lock={lock} base={base} /> : null}
            {loading ? (
                <EntrySkeleton strip={key !== 'settings'} />
            ) : next || figures.length > 0 ? (
                <section aria-label={t('sectionEntry.figuresLabel', { section: name })} className={cn(ENTRY, 'igr:mb-8')}>
                    {next ? <NextStep next={next} base={base} /> : null}
                    {figures.length > 0 ? (
                        <FigureStrip bleed className={next ? undefined : 'igr:border-t-0'}>
                            {figures.map((f) => (
                                <FigureItem
                                    key={f.key}
                                    size="lg"
                                    label={t(`${figureKey(key, f.key)}.label`)}
                                    help={t(`${figureKey(key, f.key)}.help`)}
                                    value={formatFigure(f, data?.currency ?? workspace.currency, workspace.locale)}
                                    hint={f.unit === 'money' ? t('sectionEntry.thisMonth') : undefined}
                                    to={f.to ? `${base}/${f.to}` : undefined}
                                />
                            ))}
                        </FigureStrip>
                    ) : null}
                </section>
            ) : null}

            {/* Espera las cifras: así sabe qué propone «Empieza por aquí» y no la repite ni salta el diseño. */}
            {suggest && !lock && !loading ? <SectionStrategies section={suggest} sectionName={name} nextTo={next?.to ?? null} /> : null}

            <h2 id="section-inside" className="igr:mb-3 igr:text-section igr:font-semibold igr:text-foreground">
                {t('sectionEntry.inside', { section: name })}
            </h2>
            <ul aria-labelledby="section-inside" className="igr:grid igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs igr:sm:grid-cols-2 igr:xl:grid-cols-3">
                {section.items.map((item) => (
                    // Si toda la sección espera lo mismo, el aviso de arriba lo explica: las filas solo llevan el candado.
                    <ItemRow
                        key={item.key}
                        item={item}
                        base={base}
                        lock={itemLock(item, nav)}
                        quiet={lock !== null}
                        ctx={nav}
                        status={key === 'settings' ? itemStatus(item.key, workspace, data?.figures ?? []) : null}
                    />
                ))}
            </ul>
        </>
    );
}
