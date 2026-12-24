import { Check, ChevronsUpDown, Lock, LogOut, Moon, PanelLeftClose, PanelLeftOpen, Plus, Search, ShieldCheck, Smartphone, Sparkles, Sun, SunMoon, UserRound, Wand2 } from 'lucide-react';
import { useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import type { Workspace } from '@/api/types';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Kbd } from '@/components/ui/kbd';
import { Tooltip } from '@/components/ui/tooltip';
import { DESKTOP_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { runningInstalled } from '@/lib/systemBars';
import { useEffectiveTheme, useUi, type ThemePreference } from '@/stores/ui';
import { useIntentPrefetch } from '@/app/prefetch';
import { preloadAssistant } from '@/features/assistant/AssistantHost';
import { useAssistant } from '@/features/assistant/model';
import { useLogout } from '@/features/auth/useLogout';
import { NoticeBell } from '@/features/notices/NoticeBell';
import { preloadCommandPalette } from './commandPaletteLoader';
import { fold } from './commandSearch';
import { BrandMark, Logo } from './Logo';
import { inboxBadgeView, type InboxBadgeView, useInboxBadgeCounts } from './inboxBadge';
import { locatePage, navContext, sectionLink, sectionLock, sectionName, visibleSections, type NavLock, type NavSection } from './nav';
import { NavCount } from './NavCount';
import { PhoneRow } from './PhoneRow';
import { lockLabelKey, SectionNavIcons, SectionNavTree, useSectionFresh } from './SectionNav';

export function workspaceInitials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() ?? '')
        .join('');
}

/** ¿Teclado de Mac? (⌘ en lugar de Ctrl en las pistas de los atajos). */
export function isMacPlatform(): boolean {
    return typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);
}

/** Contraída, cada control es solo su ícono: el nombre va en un tooltip (al pasar el puntero o al enfocarlo con el teclado). */
function WithTooltip({ collapsed, label, children }: { collapsed: boolean; label: ReactNode; children: ReactNode }) {
    return collapsed ? (
        <Tooltip content={label} side="right">
            {children}
        </Tooltip>
    ) : (
        children
    );
}

/** Botón cuadrado de la barra contraída (centrado en la columna de 56 px). */
const ICON_BUTTON = 'igr:mx-auto igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:pointer-coarse:size-10';

/** Desde cuántos negocios el menú para cambiar trae buscador (0.81.0): con menos, la lista se recorre de un vistazo. */
const SEARCH_FROM = 8;

/**
 * La lista de negocios del menú (0.81.0): se desplaza si no cabe y, con muchos, se busca por el nombre sin importar tildes.
 * Con el teclado: se escribe, Enter abre el primero y la flecha abajo pasa a la lista.
 */
function WorkspaceList() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const desktop = useMedia(DESKTOP_QUERY);
    const { workspace, me } = useWorkspace();
    const [q, setQ] = useState('');
    const list = useRef<HTMLDivElement>(null);
    const searchable = me.workspaces.length >= SEARCH_FROM;
    const shown = me.workspaces.filter((ws) => fold(ws.name).includes(fold(q.trim())));
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Escape' || e.key === 'Tab') return;
        // Lo que se escribe es para el buscador, no para saltar a una opción por su inicial como hace el menú.
        e.stopPropagation();
        const items = list.current?.querySelectorAll<HTMLElement>('[role="menuitem"]');
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            items?.[0]?.focus();
        } else if (e.key === 'Enter' && q.trim() !== '') {
            e.preventDefault();
            items?.[0]?.click();
        }
    };
    return (
        <>
            {searchable ? (
                <div className="igr:p-1">
                    <Input
                        type="search"
                        // En el celular no se abre el teclado solo: taparía la lista.
                        autoFocus={desktop}
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        onKeyDown={onKeyDown}
                        aria-label={t('nav.searchWorkspace')}
                        placeholder={t('nav.searchWorkspace')}
                        className="igr:h-8"
                    />
                </div>
            ) : null}
            <div ref={list} className="igr:max-h-[min(20rem,50vh)] igr:overflow-y-auto">
                {shown.map((ws: Workspace) => (
                    <DropdownMenuItem
                        key={ws.id}
                        onSelect={() => void navigate(`/w/${ws.id}`)}
                        // Pasar el puntero no le quita el foco al buscador a mitad de una palabra.
                        onPointerMove={searchable ? (e) => e.preventDefault() : undefined}
                        onPointerLeave={searchable ? (e) => e.preventDefault() : undefined}
                        className="igr:hover:bg-accent"
                    >
                        <span aria-hidden className="igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-secondary igr:text-caption igr:font-semibold">{workspaceInitials(ws.name)}</span>
                        <span className="igr:min-w-0 igr:flex-1 igr:truncate">{ws.name}</span>
                        {ws.id === workspace.id ? <Check /> : null}
                    </DropdownMenuItem>
                ))}
            </div>
            {shown.length === 0 ? (
                <p role="status" className="igr:px-2 igr:py-1.5 igr:text-support igr:text-muted-foreground">
                    {t('nav.noWorkspace')}
                </p>
            ) : null}
        </>
    );
}

function WorkspaceSwitcher({ collapsed }: { collapsed: boolean }) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const { workspace } = useWorkspace();
    return (
        <DropdownMenu>
            <WithTooltip collapsed={collapsed} label={workspace.name}>
                <DropdownMenuTrigger
                    className={cn(
                        'igr:hover:bg-sidebar-accent igr:aria-expanded:bg-sidebar-accent',
                        collapsed
                            ? ICON_BUTTON
                            : 'igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:rounded-lg igr:px-2 igr:py-1.5 igr:text-left igr:transition-colors',
                    )}
                >
                    <span className="igr:brand-gradient igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:text-caption igr:font-semibold igr:text-primary-foreground igr:shadow-xs">
                        {workspaceInitials(workspace.name)}
                    </span>
                    <span className={collapsed ? 'igr:sr-only' : 'igr:min-w-0 igr:flex-1'}>
                        <span className="igr:block igr:truncate igr:text-support igr:font-semibold">{workspace.name}</span>
                        <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{t(`roles.${workspace.role ?? 'viewer'}`)}</span>
                    </span>
                    {collapsed ? null : <ChevronsUpDown className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />}
                </DropdownMenuTrigger>
            </WithTooltip>
            <DropdownMenuContent align="start" side={collapsed ? 'right' : 'bottom'} className="igr:w-64">
                <DropdownMenuLabel>{t('nav.workspaces')}</DropdownMenuLabel>
                <WorkspaceList />
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={() => void navigate('/onboarding')}>
                    <Plus />
                    {t('nav.newWorkspace')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function NavEntry({
    section,
    state,
    collapsed,
    lock,
    vertical,
    fresh = false,
    href,
    count = null,
}: {
    section: NavSection;
    state: 'page' | 'inside' | null;
    collapsed: boolean;
    lock: NavLock | null;
    vertical: string | null;
    /** Una de sus herramientas acaba de aparecer y no se ha abierto (punto de «nuevo»). */
    fresh?: boolean;
    /** A dónde lleva (`sectionLink`: Conversaciones abre la bandeja). */
    href: string;
    /** El número de Conversaciones: chats sin leer o que esperan a una persona (0.25.1). */
    count?: InboxBadgeView | null;
}) {
    const { t } = useTranslation();
    const Icon = section.icon;
    const label = sectionName(t, section.key, vertical);
    const lockText = lock ? t(lockLabelKey(lock)) : null;
    const intent = useIntentPrefetch();
    // Contraída no se ve la subnavegación: la sección se marca entera aunque la persona esté en una de sus pantallas.
    const current = state === 'page' || (collapsed && state === 'inside');
    return (
        <WithTooltip collapsed={collapsed} label={lockText ? `${label} · ${lockText}` : label}>
            <Link
                to={href}
                {...intent(href)}
                aria-current={current ? 'page' : undefined}
                className={cn(
                    'igr:group igr:relative igr:text-body igr:transition-colors',
                    collapsed ? ICON_BUTTON : 'igr:flex igr:h-9 igr:items-center igr:gap-2.5 igr:rounded-lg igr:px-2.5 igr:pointer-coarse:h-10',
                    current
                        ? 'igr:bg-card igr:font-medium igr:text-foreground igr:shadow-sm'
                        : state === 'inside'
                          ? 'igr:font-medium igr:text-foreground igr:hover:bg-sidebar-accent'
                          : 'igr:text-muted-foreground igr:hover:bg-sidebar-accent igr:hover:text-foreground',
                )}
            >
                <Icon className={cn('igr:size-[18px] igr:shrink-0', state ? 'igr:text-primary' : 'igr:text-muted-foreground igr:group-hover:text-foreground')} aria-hidden />
                <span className={collapsed ? 'igr:sr-only' : 'igr:min-w-0 igr:flex-1 igr:truncate'}>{label}</span>
                {count ? <NavCount view={count} floating={collapsed} className={collapsed ? 'igr:top-0 igr:right-0' : undefined} /> : null}
                {fresh ? (
                    <>
                        <span aria-hidden className={cn('igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary', collapsed && 'igr:absolute igr:top-1.5 igr:right-1.5')} />
                        <span className="igr:sr-only">{` (${t('ui.sectionNav.freshInside')})`}</span>
                    </>
                ) : null}
                {lock ? (
                    collapsed ? (
                        <span aria-hidden className="igr:absolute igr:top-1.5 igr:right-1.5 igr:size-1.5 igr:rounded-full igr:bg-muted-foreground/60" />
                    ) : (
                        <Lock className="igr:size-3 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    )
                ) : null}
                {lockText ? <span className="igr:sr-only">{` (${lockText})`}</span> : null}
            </Link>
        </WithTooltip>
    );
}

/**
 * El menú principal (rediseño v2 §3): las secciones con nombre de resultado y, aparte, Agencia y Plataforma para quien
 * tiene ese permiso. Cada sección abre su página de entrada; la sección actual se despliega con su subnavegación
 * (`SectionNavTree`). Una sección que todavía no puede servir (sin web, sin canal, fuera del plan) lleva un candado.
 */
function NavSections({ base, iconsOnly, subnavIcons }: { base: string; iconsOnly: boolean; subnavIcons: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pathname } = useLocation();
    const ctx = useMemo(() => navContext(workspace), [workspace]);
    const sections = useMemo(() => visibleSections(ctx), [ctx]);
    // Como la miga (`locatePage`): una pantalla que no sale en el menú (Leads de anuncios en una tienda, la agenda que
    // se abre por su URL) despliega igual su sección (0.59.0).
    const location = locatePage(sections, ctx, pathname, base);
    const main = sections.filter((s) => !s.admin);
    const admin = sections.filter((s) => s.admin);
    const stateOf = (section: NavSection) => (location?.section.key !== section.key ? null : location.isEntry ? 'page' : 'inside');
    // El punto de «nuevo» de las herramientas de Estrategias (enfoque-v3.md §3): en la sección y en la herramienta.
    const strategies = sections.find((s) => s.items.some((i) => i.group !== undefined));
    const fresh = useSectionFresh(strategies, location, ctx);
    const inboxCount = inboxBadgeView(useInboxBadgeCounts(workspace));

    const render = (section: NavSection, lock: NavLock | null) => (
        <li key={section.key}>
            <NavEntry
                section={section}
                state={stateOf(section)}
                collapsed={iconsOnly}
                lock={lock}
                vertical={ctx.vertical ?? null}
                fresh={section.key === strategies?.key && fresh.size > 0 && (iconsOnly || location?.section.key !== section.key)}
                href={sectionLink(base, section, ctx)}
                count={section.key === 'conversations' ? inboxCount : null}
            />
            {!iconsOnly && location && location.section.key === section.key && section.items.length > 0 ? (
                <SectionNavTree section={section} location={location} base={base} ctx={ctx} fresh={fresh} />
            ) : null}
            {iconsOnly && subnavIcons && location && location.section.key === section.key && section.items.length > 0 ? (
                <SectionNavIcons section={section} location={location} base={base} ctx={ctx} />
            ) : null}
        </li>
    );

    return (
        <>
            <ul className="igr:space-y-0.5">{main.map((section) => render(section, sectionLock(section, ctx)))}</ul>
            {admin.length > 0 ? (
                <div role="group" aria-label={t('nav.groups.admin')} className={cn('igr:mt-5', iconsOnly && 'igr:border-t igr:pt-3')}>
                    {iconsOnly ? null : (
                        <p aria-hidden className="igr:px-2.5 igr:pb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">
                            {t('nav.groups.admin')}
                        </p>
                    )}
                    <ul className="igr:space-y-0.5">{admin.map((section) => render(section, null))}</ul>
                </div>
            ) : null}
        </>
    );
}

const THEMES: { value: ThemePreference; icon: typeof Sun }[] = [
    { value: 'light', icon: Sun },
    { value: 'dark', icon: Moon },
    { value: 'system', icon: SunMoon },
];

function UserMenu({ collapsed }: { collapsed: boolean }) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const { me, workspace } = useWorkspace();
    const setTheme = useUi((s) => s.setTheme);
    const theme = useEffectiveTheme();
    const logout = useLogout();

    return (
        <DropdownMenu>
            <WithTooltip collapsed={collapsed} label={me.user.name}>
                <DropdownMenuTrigger
                    className={cn(
                        'igr:hover:bg-sidebar-accent igr:aria-expanded:bg-sidebar-accent',
                        collapsed ? ICON_BUTTON : 'igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:rounded-lg igr:px-2 igr:py-1.5 igr:text-left igr:transition-colors',
                    )}
                >
                    <Avatar name={me.user.name} size="sm" />
                    <span className={collapsed ? 'igr:sr-only' : 'igr:min-w-0 igr:flex-1'}>
                        <span className="igr:block igr:truncate igr:text-support igr:font-medium">{me.user.name}</span>
                        <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{me.user.email}</span>
                    </span>
                </DropdownMenuTrigger>
            </WithTooltip>
            <DropdownMenuContent align={collapsed ? 'end' : 'start'} side={collapsed ? 'right' : 'top'} className="igr:w-60">
                <DropdownMenuItem onSelect={() => void navigate('/cuenta')}>
                    <UserRound />
                    {t('nav.account')}
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => void navigate('/seguridad')}>
                    <ShieldCheck />
                    <span className="igr:flex-1">{t('nav.security')}</span>
                    {me.user.two_factor_enabled ? <Badge variant="success">{t('security.on')}</Badge> : <Badge variant="warning">{t('security.off')}</Badge>}
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => void navigate(`/w/${workspace.id}/celular`)}>
                    <Smartphone />
                    {t('nav.phone')}
                </DropdownMenuItem>
                {/* Primera vez (rediseño v2 §4): volver a ver la bienvenida y retomar el asistente. */}
                <DropdownMenuItem onSelect={() => void navigate(`/w/${workspace.id}/bienvenida`)}>
                    <Sparkles />
                    {t('nav.welcome')}
                </DropdownMenuItem>
                {workspace.abilities.includes('manageWorkspace') ? (
                    <DropdownMenuItem onSelect={() => void navigate(`/w/${workspace.id}/configurar`)}>
                        <Wand2 />
                        {t('nav.setupWizard')}
                    </DropdownMenuItem>
                ) : null}
                <DropdownMenuSeparator />
                <DropdownMenuLabel>{t('theme.title')}</DropdownMenuLabel>
                {THEMES.map(({ value, icon: Icon }) => (
                    <DropdownMenuItem key={value} onSelect={() => setTheme(value)}>
                        <Icon />
                        <span className="igr:flex-1">{t(`theme.${value}`)}</span>
                        {theme === value ? <Check /> : null}
                    </DropdownMenuItem>
                ))}
                {/* En la app instalada la barra de gestos de Android sigue el modo del celular, no este (0.39.0, systemBars.ts). */}
                {theme !== 'system' && runningInstalled() ? <p className="igr:px-2 igr:pb-1.5 igr:text-caption igr:text-muted-foreground">{t('theme.installedBar')}</p> : null}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={() => void logout()}>
                    <LogOut />
                    {t('auth.logout')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * Barra lateral. `fixed`: la del escritorio (desde `lg`), que se contrae a una columna de íconos con el botón de arriba
 * o ⌘B / Ctrl+B y lo recuerda (`useUi().sidebarCollapsed`). `drawer`: la misma navegación dentro del panel del menú del
 * celular y la tableta (`MobileNav`), siempre expandida.
 *
 * 0.59.0: `WorkspaceLayout` decide si va contraída (`collapsed`, `onToggle`): en la bandeja se contrae sola por debajo
 * de 1536 px y lo que se elija ahí se recuerda aparte (`effectiveSidebarCollapsed`). `subnavIcons`: contraída, las
 * entradas de la sección actual van como íconos debajo de ella (las pantallas que llenan el alto no tienen el control
 * segmentado arriba del contenido).
 */
export function Sidebar({
    mode = 'fixed',
    collapsed: collapsedProp,
    onToggle,
    subnavIcons = false,
}: {
    mode?: 'fixed' | 'drawer';
    collapsed?: boolean;
    onToggle?: () => void;
    subnavIcons?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const setCommandOpen = useUi((s) => s.setCommandOpen);
    const collapsedPref = useUi((s) => s.sidebarCollapsed);
    const setSidebarCollapsed = useUi((s) => s.setSidebarCollapsed);
    const collapsed = mode === 'fixed' && (collapsedProp ?? collapsedPref);
    const toggle = onToggle ?? (() => setSidebarCollapsed(!collapsed));
    const base = `/w/${workspace.id}`;
    const isMac = isMacPlatform();
    const mod = isMac ? '⌘' : 'Ctrl+';
    const toggleLabel = collapsed ? t('nav.expandSidebar') : t('nav.collapseSidebar');
    const searchLabel = t('command.search');
    const askLabel = t('nav.askAi');
    const canAsk = workspace.abilities.includes('useAi');
    const askAi = useAssistant((st) => st.ask);

    return (
        <aside
            id={mode === 'fixed' ? 'igr-sidebar' : undefined}
            // Con nombre: hay pantallas con otra zona a un lado, y sin él un lector de pantalla las anuncia igual.
            aria-label={t('nav.sidebar')}
            data-collapsed={collapsed ? '' : undefined}
            className={cn('igr:flex igr:h-full igr:shrink-0 igr:flex-col igr:bg-sidebar igr:transition-[width] igr:duration-200', collapsed ? 'igr:w-14' : 'igr:w-60')}
        >
            <div className={cn('igr:flex igr:h-14 igr:shrink-0 igr:items-center', collapsed ? 'igr:justify-center igr:px-2' : 'igr:gap-2 igr:pr-2 igr:pl-4')}>
                {collapsed ? null : <Logo className="igr:min-w-0 igr:flex-1" brand={workspace.branding ?? null} />}
                {/* La campana de avisos (lote 0.4.0); contraída, va debajo de la búsqueda. En el celular está en su barra. */}
                {mode === 'fixed' && !collapsed ? <NoticeBell variant="sidebar" /> : null}
                {mode === 'fixed' ? (
                    <Tooltip content={`${toggleLabel} · ${mod}B`} side="right">
                        <button
                            type="button"
                            onClick={toggle}
                            aria-label={toggleLabel}
                            aria-expanded={!collapsed}
                            aria-controls="igr-sidebar"
                            aria-keyshortcuts={isMac ? 'Meta+B' : 'Control+B'}
                            className="igr:group igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:text-muted-foreground igr:hover:bg-sidebar-accent igr:hover:text-foreground"
                        >
                            {collapsed ? (
                                <>
                                    {/* Contraída, la marca; al pasar el puntero o enfocar, el ícono de expandir. */}
                                    <BrandMark brand={workspace.branding ?? null} className="igr:group-hover:hidden igr:group-focus-visible:hidden" />
                                    <PanelLeftOpen className="igr:hidden igr:size-4 igr:group-hover:block igr:group-focus-visible:block" aria-hidden />
                                </>
                            ) : (
                                <PanelLeftClose className="igr:size-4" aria-hidden />
                            )}
                        </button>
                    </Tooltip>
                ) : null}
            </div>
            <div className="igr:px-2">
                <WorkspaceSwitcher collapsed={collapsed} />
                <WithTooltip collapsed={collapsed} label={`${searchLabel} · ${mod}K`}>
                    <button
                        type="button"
                        onClick={() => setCommandOpen(true)}
                        onMouseEnter={preloadCommandPalette}
                        onFocus={preloadCommandPalette}
                        aria-label={collapsed ? searchLabel : undefined}
                        aria-keyshortcuts={isMac ? 'Meta+K' : 'Control+K'}
                        className={cn(
                            'igr:mt-2 igr:text-support igr:text-muted-foreground igr:hover:text-foreground',
                            collapsed
                                ? `${ICON_BUTTON} igr:hover:bg-sidebar-accent`
                                : 'igr:flex igr:h-9 igr:w-full igr:items-center igr:gap-2 igr:rounded-lg igr:border igr:pointer-coarse:h-10 igr:bg-card/70 igr:px-2.5 igr:shadow-xs igr:transition-colors igr:hover:border-border-strong igr:hover:bg-card',
                        )}
                    >
                        <Search className="igr:size-4" aria-hidden />
                        {collapsed ? null : (
                            <>
                                <span className="igr:flex-1 igr:text-left">{searchLabel}</span>
                                {/* En el celular y la tableta no hay teclado: sin la pista del atajo. */}
                                <span className="igr:hidden igr:items-center igr:gap-1 igr:md:flex igr:pointer-coarse:hidden" aria-hidden>
                                    <Kbd>{isMac ? '⌘' : 'Ctrl'}</Kbd>
                                    <Kbd>K</Kbd>
                                </span>
                            </>
                        )}
                    </button>
                </WithTooltip>
                {collapsed ? <NoticeBell variant="collapsed" /> : null}
                {canAsk ? (
                    <WithTooltip collapsed={collapsed} label={`${askLabel} · ${mod}J`}>
                        <button
                            type="button"
                            onClick={() => askAi()}
                            onMouseEnter={preloadAssistant}
                            onFocus={preloadAssistant}
                            aria-label={collapsed ? askLabel : undefined}
                            aria-keyshortcuts={isMac ? 'Meta+J' : 'Control+J'}
                            className={cn(
                                'igr:mt-1.5 igr:text-support igr:text-brand-soft-foreground',
                                collapsed
                                    ? `${ICON_BUTTON} igr:hover:bg-brand-soft`
                                    : 'igr:flex igr:h-9 igr:w-full igr:items-center igr:gap-2 igr:rounded-lg igr:px-2.5 igr:font-medium igr:transition-colors igr:hover:bg-brand-soft igr:pointer-coarse:h-10',
                            )}
                        >
                            <Sparkles className="igr:size-4" aria-hidden />
                            {collapsed ? null : (
                                <>
                                    <span className="igr:flex-1 igr:text-left">{askLabel}</span>
                                    <span className="igr:hidden igr:items-center igr:gap-1 igr:md:flex igr:pointer-coarse:hidden" aria-hidden>
                                        <Kbd>{isMac ? '⌘' : 'Ctrl'}</Kbd>
                                        <Kbd>J</Kbd>
                                    </span>
                                </>
                            )}
                        </button>
                    </WithTooltip>
                ) : null}
            </div>
            <nav aria-label={t('nav.main')} className="igr:mt-4 igr:flex-1 igr:overflow-y-auto igr:px-2 igr:pb-3">
                <NavSections base={base} iconsOnly={collapsed} subnavIcons={subnavIcons} />
            </nav>
            <div className="igr:p-2">
                {mode === 'drawer' ? <PhoneRow base={base} /> : null}
                <UserMenu collapsed={collapsed} />
            </div>
        </aside>
    );
}
