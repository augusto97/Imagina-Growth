import { lazy, Suspense, useCallback, useEffect, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { SupportBanner } from '@/features/agency/SupportBanner';
import { ImpersonationFrame, useImpersonationEndedNotice } from '@/features/platform/ImpersonationBar';
import { BillingBanner } from '@/features/billing/BillingBanner';
import { ClosedBusinessScreen } from '@/features/settings/ClosedBusinessScreen';
import { CurrencyChangeBanner } from '@/features/settings/CurrencyChangeBanner';
import { isClosed, landingWorkspace, ownWorkspace } from '@/features/settings/closure';
import { Link, Navigate, Outlet, useLocation, useMatches, useNavigate, useParams, useSearchParams } from 'react-router';
import { Compass } from 'lucide-react';
import { useMe } from '@/api/queries';
import type { Me, Workspace } from '@/api/types';
import { Button } from '@/components/ui/button';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/cn';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { DESKTOP_QUERY, useMedia, WIDE_QUERY } from '@/hooks/useMedia';
import { useShortcuts } from '@/hooks/useShortcuts';
import { useBrandSync } from '@/lib/brand';
import { setBusinessTimeZone } from '@/lib/format';
import { loadTexts, setLocale } from '@/lib/i18n';
import { useUi } from '@/stores/ui';
import { LazyCommandPalette } from './commandPaletteLoader';
import { LockedPage } from './LockedPage';
import { effectiveSidebarCollapsed, LAYOUT_CLASS, pageLayout } from './pageLayout';
import { PageContext, type PageContextValue } from './pageContext';
import { flattenNav, itemLock, itemPath, locatePage, navContext, textBusinessType, visibleSections, type NavLock } from './nav';
import { MobileNav } from './MobileNav';
import { SectionNav } from './SectionNav';
import { Sidebar } from './Sidebar';
import { SkipLinks } from './SkipLinks';
import { useRouteName } from './useRouteName';
import { AssistantHost } from '@/features/assistant/AssistantHost';
import { FixHost } from '@/features/brief/FixHost';
import { OutcomeHost } from '@/features/outcome/OutcomeHost';
import { QuoteHost } from '@/features/sales-quotes/QuoteHost';
import { NoticeHost } from '@/features/notices/NoticeBell';
import { QuickHost } from '@/features/quick/QuickHost';
import { MenuNotice } from './MenuNotice';
import { attendsInbox } from './inboxBadge';
import { BottomNav } from './BottomNav';

/*
 * Los avisos de la bandeja en toda la app (0.9.0): sonido, aviso del sistema, tarjeta para abrir el chat y el número de
 * chats sin leer en la pestaña. Perezoso, con los textos de la bandeja, solo para quien atiende chats.
 */
const inboxHost = () => Promise.all([import('@/features/inbox/InboxHost'), loadTexts(['inbox', 'inbox-now'])]).then(([m]) => m);
const LazyInboxAlerts = lazy(() => inboxHost().then((m) => ({ default: m.InboxHost })));
/** «¿Ya volviste?» (0.88.0): arriba del contenido, en cualquier pantalla y sin tapar nada. */
const LazyStatusStrip = lazy(() => inboxHost().then((m) => ({ default: m.StatusStrip })));

export { attendsInbox };
// La 404 y la página de error de las rutas (0.59.0) viven en ErrorPages.tsx.
export { NotFoundPage, RouteErrorPage } from './ErrorPages';

/** El panel del contenido en el escritorio: esquinas, línea de pelo y sombra corta sobre el lienzo de la barra lateral. */
const MAIN_PANEL = 'igr:lg:rounded-2xl igr:lg:border igr:lg:bg-background igr:lg:shadow-sm';

export function FullPageSkeleton() {
    return (
        <div className="igr:flex igr:h-full igr:lg:bg-sidebar" aria-busy>
            <div className="igr:hidden igr:w-60 igr:shrink-0 igr:p-4 igr:lg:block">
                <Skeleton className="igr:h-6 igr:w-32" />
                <Skeleton className="igr:mt-6 igr:h-11 igr:w-full igr:rounded-lg" />
                <Skeleton className="igr:mt-3 igr:h-9 igr:w-full igr:rounded-lg" />
                {Array.from({ length: 8 }, (_, i) => (
                    <Skeleton key={i} className="igr:mt-3 igr:h-6 igr:w-40" />
                ))}
            </div>
            <div className={cn('igr:min-w-0 igr:flex-1 igr:p-5 igr:md:p-6 igr:lg:px-8', MAIN_PANEL, 'igr:lg:my-2 igr:lg:mr-2')}>
                <Skeleton className="igr:h-8 igr:w-64" />
                <Skeleton className="igr:mt-2 igr:h-4 igr:w-96 igr:max-w-full" />
                <div className="igr:mt-8 igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:lg:grid-cols-4">
                    {Array.from({ length: 4 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-28 igr:rounded-xl" />
                    ))}
                </div>
                <Skeleton className="igr:mt-4 igr:h-64 igr:rounded-xl" />
            </div>
        </div>
    );
}

/** Exige sesión. Sin sesión, va a /login conservando el destino (incluida la query de /connect). */
export function RequireAuth({ children }: { children?: React.ReactNode }) {
    const { data: me, isPending, isFetching, error, refetch } = useMe();
    const location = useLocation();
    useImpersonationEndedNotice();
    // 0.69.6: un «sin sesión» guardado que se está pidiendo otra vez no manda al ingreso (después de entrar, el viejo
    // devolvía al login hasta cerrar la app); se espera la respuesta.
    if (isPending || (me === null && isFetching)) {
        return <FullPageSkeleton />;
    }
    // Solo si nunca se supo quién es: con la pantalla abierta, un tropiezo no borra lo que se está escribiendo (0.84.0).
    if (error && me === undefined) {
        return (
            <div className="igr:mx-auto igr:max-w-md igr:p-8">
                <ErrorState error={error} onRetry={() => void refetch()} />
            </div>
        );
    }
    if (me === null) {
        const next = `${location.pathname}${location.search}`;
        return <Navigate to={`/login?next=${encodeURIComponent(next)}`} replace />;
    }
    // 0.68.0: dentro de la cuenta de otra persona, la franja «Estás dentro como…» arriba de todo.
    if (me.impersonation) {
        return <ImpersonationFrame impersonation={me.impersonation}>{children ?? <Outlet />}</ImpersonationFrame>;
    }
    return children ?? <Outlet />;
}

/** Lleva / al último espacio de trabajo usado o al onboarding. */
/** @param to dentro del último negocio: el aviso sin datos del celular abre su bandeja (`/bandeja`, 0.77.0). */
export function RootRedirect({ to }: { to?: string }) {
    const { data: me } = useMe();
    const last = useUi((s) => s.lastWorkspaceId);
    const [search] = useSearchParams();
    if (!me) {
        return <FullPageSkeleton />;
    }
    // Quien administra la plataforma y no tiene negocio propio entra a su panel, no a crear un negocio (0.84.0).
    if (me.user.is_platform_admin && ownWorkspace(me, last) === null) {
        return <Navigate to="/plataforma" replace />;
    }
    if (me.workspaces.length === 0) {
        return <Navigate to="/onboarding" replace />;
    }
    // Un negocio cerrado (0.34.0, A14) solo si no queda otro abierto.
    const target = landingWorkspace(me, last);
    // 0.81.0: el enlace para conectar una cuenta venció o ya se usó: se dice en Conexiones, donde se vuelve a empezar.
    const page = search.get('conexion') === 'invalida' ? 'conexiones?conexion=invalida' : to;
    return <Navigate to={`/w/${target?.id ?? ''}${page ? `/${page}` : ''}`} replace />;
}

export function needsTwoFactor(me: Me, workspaceRequires: boolean): boolean {
    return (me.require_two_factor && workspaceRequires && !me.user.two_factor_enabled) || me.user.two_factor_reset === true;
}

/** Shell de la app dentro de /w/:workspaceId. */
export function WorkspaceLayout() {
    const { t } = useTranslation();
    const { workspaceId = '' } = useParams();
    const { data: me } = useMe();
    const location = useLocation();
    const navigate = useNavigate();
    const setLastWorkspace = useUi((s) => s.setLastWorkspace);
    const setCommandOpen = useUi((s) => s.setCommandOpen);
    const setSidebarCollapsed = useUi((s) => s.setSidebarCollapsed);
    const setFillSidebarCollapsed = useUi((s) => s.setFillSidebarCollapsed);
    const desktop = useMedia(DESKTOP_QUERY);
    const wideScreen = useMedia(WIDE_QUERY);
    const sidebarPref = useUi((s) => s.sidebarCollapsed);
    const fillSidebarPref = useUi((s) => s.fillSidebarCollapsed);
    const commandOpen = useUi((s) => s.commandOpen);
    const workspace = me?.workspaces.find((w) => w.id === workspaceId) ?? null;
    const layout = pageLayout(useMatches().map((m) => m.handle));

    useEffect(() => {
        if (workspace) {
            setLastWorkspace(workspace.id);
            setLocale(workspace.locale);
        }
    }, [workspace, setLastWorkspace]);
    // La marca del panel: la de la agencia en sus clientes (marca blanca) o la de la plataforma (lib/brand.ts).
    useBrandSync(workspace ? (workspace.branding ?? null) : undefined);
    // Antes de pintar nada: toda fecha de sus pantallas sale en la hora del negocio, no en la del equipo de quien mira (0.84.0, R29).
    if (workspace) setBusinessTimeZone(workspace.timezone);

    const onPalette = useCallback(() => setCommandOpen(true), [setCommandOpen]);
    const onGo = useCallback(
        (key: string) => {
            const item = workspace ? flattenNav(visibleSections(navContext(workspace))).find((i) => i.shortcut === key) : undefined;
            if (!workspace || !item) return false;
            void navigate(itemPath(`/w/${workspace.id}`, item));
            return true;
        },
        [navigate, workspace],
    );
    // La barra lateral: en la bandeja (`fill`) se contrae sola por debajo de 1536 px y se recuerda aparte (0.59.0).
    const sidebarCollapsed = effectiveSidebarCollapsed(layout, sidebarPref, fillSidebarPref, wideScreen);
    // ⌘B / Ctrl+B: solo hay barra lateral que contraer en el escritorio.
    const onToggleSidebar = useCallback(() => {
        if (layout === 'fill') setFillSidebarCollapsed(!sidebarCollapsed);
        else setSidebarCollapsed(!sidebarCollapsed);
    }, [layout, sidebarCollapsed, setFillSidebarCollapsed, setSidebarCollapsed]);
    useShortcuts({ onPalette, onGo, onToggleSidebar: desktop ? onToggleSidebar : undefined });

    const ctx = useMemo(() => (me && workspace ? { me, workspace } : null), [me, workspace]);
    const nav = useMemo(() => (me && workspace ? navContext(workspace) : null), [me, workspace]);
    const sections = useMemo(() => (nav ? visibleSections(nav) : []), [nav]);
    const base = `/w/${workspaceId}`;
    // Dónde está la persona: la sección (para la miga y la subnavegación) y si a la entrada le falta algo para servir.
    const located = useMemo(() => (nav ? locatePage(sections, nav, location.pathname, base) : null), [sections, nav, location.pathname, base]);
    const vertical = workspace?.vertical ?? null;
    const page = useMemo<PageContextValue | null>(() => (located ? { ...located, base, vertical } : null), [located, base, vertical]);
    const lock = page?.item && nav ? itemLock(page.item, nav) : null;
    useRouteName(page);
    // Una pantalla bloqueada se ve como una página normal aunque la ruta sea un lienzo o llene el alto.
    const frame = lock ? 'default' : layout;

    if (!me) {
        return <FullPageSkeleton />;
    }
    if (!workspace || !ctx) {
        return (
            <div className="igr:mx-auto igr:max-w-md igr:p-10">
                <EmptyState
                    icon={Compass}
                    title={t('errors.workspaceNotFound')}
                    description={t('errors.workspaceNotFoundDescription')}
                    action={
                        <Button asChild variant="outline">
                            <Link to="/">{t('common.goHome')}</Link>
                        </Button>
                    }
                />
            </div>
        );
    }
    if (needsTwoFactor(me, workspace.requires_two_factor)) {
        return <Navigate to={`/seguridad?next=${encodeURIComponent(location.pathname + location.search)}&requerido=1`} replace />;
    }
    // Cerrado (0.34.0, A14): solo descargar los datos o volver a abrirlo; el panel pediría lo que ya responde 403.
    if (isClosed(workspace)) {
        return <ClosedBusinessScreen workspace={workspace} me={me} />;
    }

    return (
        <WorkspaceContext.Provider value={ctx}>
            {/*
             * Diseño adaptable (hub/CLAUDE.md §14): alto de 100dvh (la barra del navegador del celular no tapa nada) y solo
             * `main` se desplaza. Desde `lg` la barra lateral fija; por debajo, la barra superior del menú, que queda fuera
             * de `main` y siempre se ve. `main` es `relative` para que lo posicionado (los `sr-only` de las tablas) no
             * agrande la página. Con `viewport-fit=cover` la página llega detrás de las barras del celular (su fondo, no un
             * color aparte); el relleno de las zonas seguras deja lo que se toca fuera de ellas. Dentro de la cuenta de otra
             * persona (0.68.0) se resta el alto de la franja de arriba (`--igr-top-bar`, `ImpersonationFrame`).
             *
             * v5 (docs/diseno/rediseno-v5.md §3): en el escritorio la barra lateral y el fondo son una sola superficie y el
             * contenido va encima, en un panel con esquinas (`MAIN_PANEL`). En el celular el panel ocupa toda la pantalla.
             */}
            <div className="igr:flex igr:h-[calc(100dvh_-_var(--igr-top-bar,0px))] igr:overflow-hidden igr:lg:bg-sidebar igr:pt-[env(safe-area-inset-top)] igr:pr-[env(safe-area-inset-right)] igr:pb-[env(safe-area-inset-bottom)] igr:pl-[env(safe-area-inset-left)]">
                <SkipLinks />
                <div className="igr:hidden igr:h-full igr:lg:block">
                    <Sidebar collapsed={sidebarCollapsed} onToggle={onToggleSidebar} subnavIcons={frame !== 'default'} />
                </div>
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:lg:py-2 igr:lg:pr-2">
                    <MobileNav />
                    {attendsInbox(workspace) ? (
                        <Suspense fallback={null}>
                            <LazyStatusStrip />
                        </Suspense>
                    ) : null}
                    <main id="igr-main" tabIndex={-1} className={cn('igr:relative igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:focus-visible:-outline-offset-2', MAIN_PANEL)}>
                        <div className={LAYOUT_CLASS[frame]}>
                            {/* 0.34.0 (A14): «Estás como soporte en X · Volver a la agencia». */}
                            <SupportBanner />
                            <BillingBanner />
                            <CurrencyChangeBanner />
                            <PageContext.Provider value={page}>
                                <SectionFrame page={page} layout={frame} nav={nav} lock={lock} abilities={workspace.abilities} sidebarCollapsed={sidebarCollapsed} />
                            </PageContext.Provider>
                        </div>
                    </main>
                    {/* Celular y tableta (0.25.1): Inicio, Conversaciones con su número, Clientes, Resultados y el menú. */}
                    <BottomNav />
                </div>
            </div>
            {commandOpen ? (
                <Suspense fallback={null}>
                    <LazyCommandPalette />
                </Suspense>
            ) : null}
            <QuickHost />
            {workspace.abilities.includes('useAi') ? <AssistantHost /> : null}
            <NoticeHost />
            <FixHost />
            {/* 0.92.0: la hoja de las cotizaciones, encima del chat, del lead o de la lista. */}
            <QuoteHost />
            {/* 0.92.0: «¿Cómo te fue?» al terminar una tarea en «Hoy» o una llamada. */}
            {workspace.abilities.includes('useLeads') ? <OutcomeHost /> : null}
            {/* 0.20.0: «El menú cambió», una sola vez para quien usó el menú de antes. */}
            <MenuNotice />
            {attendsInbox(workspace) ? (
                <Suspense fallback={null}>
                    <LazyInboxAlerts />
                </Suspense>
            ) : null}
        </WorkspaceContext.Provider>
    );
}

/**
 * El contenido de la página con la subnavegación de su sección (rediseño v2 §3 y §8). En el escritorio la subnavegación
 * va dentro de la barra lateral, debajo de la sección; arriba del contenido, como control segmentado, solo por debajo de
 * `lg` o con la barra contraída. Si a la entrada le falta algo (plan, web, canal), `LockedPage` en lugar de la pantalla.
 * Los lienzos (`fullBleed`) y las pantallas que llenan el alto (`fill`, la bandeja) van sin el control segmentado: la
 * miga del encabezado lleva de vuelta a la sección.
 */
function SectionFrame({
    page,
    layout,
    nav,
    lock,
    abilities,
    sidebarCollapsed,
}: {
    page: PageContextValue | null;
    layout: ReturnType<typeof pageLayout>;
    nav: ReturnType<typeof navContext> | null;
    lock: NavLock | null;
    abilities: Workspace['abilities'];
    sidebarCollapsed: boolean;
}) {
    const content =
        page?.item && lock ? (
            <LockedPage
                section={page.section}
                item={page.item}
                lock={lock}
                base={page.base}
                abilities={abilities}
                vertical={page.vertical}
                businessType={nav ? textBusinessType(nav) : null}
            />
        ) : (
            <Outlet />
        );
    if (layout !== 'default' || !page || !nav || page.section.items.length === 0) {
        return content;
    }
    return (
        <>
            <SectionNav section={page.section} location={page} base={page.base} ctx={nav} className={sidebarCollapsed ? undefined : 'igr:lg:hidden'} />
            {content}
        </>
    );
}
