import { LayoutGrid, Lock, Pin, PinOff, Wrench } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { useIntentPrefetch } from '@/app/prefetch';
import { ScrollArrows } from '@/components/ui/hscroll';
import { Tooltip } from '@/components/ui/tooltip';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { useWorkspace } from '@/hooks/useWorkspace';
import { TOUCH_SEGMENT, TOUCH_TALL } from '@/components/ui/touch';
import { cn } from '@/lib/cn';
import {
    activeChild,
    activeItemKey,
    groupedItems,
    itemInUse,
    itemLock,
    itemPath,
    itemPinned,
    menuItems,
    sectionName,
    sectionPath,
    type NavContext,
    type NavGroup,
    type NavItem,
    type NavLocation,
    type NavLock,
    type NavSection,
} from './nav';
import { commentsBadge, useInboxBadgeCounts } from './inboxBadge';
import { useFreshTools, useNavPin } from './navPins';

/** Texto corto del candado de una entrada (para el lector de pantalla y el tooltip nativo). */
export function lockLabelKey(lock: NavLock): string {
    return lock.kind === 'plan' ? 'ui.locked.short.plan' : lock.kind === 'site' ? 'ui.locked.short.site' : 'ui.locked.short.channel';
}

/** La pestaña «Herramientas» del catálogo de Estrategias (todas, en uso o no), con el grupo abierto si se pide. */
export function toolsCatalogPath(base: string, group?: NavGroup): string {
    return `${base}/estrategias?vista=herramientas${group ? `&grupo=${group}` : ''}`;
}

/** ¿Está abierta la pestaña «Herramientas» del catálogo? (la entrada de Estrategias con `?vista=herramientas`). */
function onToolsTab(section: NavSection, search: string): boolean {
    return section.items.some((i) => i.group !== undefined) && new URLSearchParams(search).get('vista') === 'herramientas';
}

interface Entry {
    key: string;
    label: string;
    to: string;
    icon: NavItem['icon'];
    /** La persona está en esta entrada (o en una pantalla dentro de ella). */
    active: boolean;
    lock: NavLock | null;
    /** Pantallas hermanas de la entrada activa (Conexiones: WhatsApp y anuncios, tu web, canales). */
    children: { key: string; label: string; to: string; active: boolean }[];
    /** Herramienta de Estrategias: su grupo, si se puede fijar, si la persona la fijó, si sale solo por estar abierta y si es nueva. */
    group: NavGroup | null;
    pinnable: boolean;
    pinned: boolean;
    onlyOpen: boolean;
    fresh: boolean;
    /** Lo que espera ahí: los comentarios pendientes (0.78.0). */
    count: string | null;
}

/**
 * Las herramientas de una sección que acaban de aparecer en el menú (el punto de «nuevo»). Abrir una la da por vista.
 * La barra lateral lo calcula una vez y lo pasa a la sección y a su subnavegación.
 */
export function useSectionFresh(section: NavSection | null | undefined, location: NavLocation | null, ctx: NavContext): ReadonlySet<string> {
    const { workspace } = useWorkspace();
    const activeKey = section && location?.section.key === section.key ? (location.item?.key ?? null) : null;
    const tools = (section?.items ?? []).filter((i) => i.group !== undefined && itemInUse(i, ctx)).map((i) => i.key);
    return useFreshTools(workspace.id, tools, activeKey);
}

function useEntries(section: NavSection, location: NavLocation, base: string, ctx: NavContext, withOverview: boolean, fresh: ReadonlySet<string>): Entry[] {
    const { t } = useTranslation();
    const { pathname, search } = useLocation();
    const comments = commentsBadge(useInboxBadgeCounts(useWorkspace().workspace));
    const activeKey = activeItemKey(section, location);
    const opened = activeKey === null ? undefined : location.opened;
    const entries = menuItems(section, ctx, activeKey).flatMap((item): Entry[] => {
        // Lo que se abre desde la entrada (`opens`: «Crear con IA» desde Plantillas) no la marca: sale a su lado, con su nombre.
        const active = activeKey === item.key && opened === undefined;
        const child = active ? activeChild(item, pathname, base) : null;
        const entry: Entry = {
            key: item.key,
            label: t(`nav.${item.key}`),
            to: itemPath(base, item),
            icon: item.icon,
            active,
            lock: itemLock(item, ctx),
            children: active
                ? (item.children ?? []).map((c) => ({
                      key: c.key,
                      label: t(`nav.${c.key}`),
                      to: `${base}/${c.to}`,
                      active: child === c.key,
                  }))
                : [],
            group: item.group ?? null,
            // Una herramienta que no aplica al negocio sale solo mientras está abierta: fijada tampoco saldría.
            pinnable: item.group !== undefined && section.items.some((i) => i.key === item.key),
            pinned: itemPinned(item, ctx),
            onlyOpen: !itemInUse(item, ctx),
            fresh: fresh.has(item.key),
            count: item.key === 'comments' ? comments : null,
        };
        if (activeKey !== item.key || opened === undefined) return [entry];
        return [entry, { ...entry, key: opened.key, label: t(`nav.${opened.key}`), to: `${base}/${opened.to}`, icon: opened.icon, active: true, lock: null, pinnable: false, pinned: false, fresh: false, count: null }];
    });
    const overview: Entry = {
        key: 'overview',
        label: t('ui.sectionNav.overview', { context: section.key }),
        to: sectionPath(base, section),
        icon: LayoutGrid,
        active: location.isEntry && !onToolsTab(section, search),
        lock: null,
        children: [],
        group: null,
        pinnable: false,
        pinned: false,
        onlyOpen: false,
        fresh: false,
        count: null,
    };
    return withOverview ? [overview, ...entries] : entries;
}

function CountMark({ count }: { count: string }) {
    const { t } = useTranslation();
    return (
        <>
            <span aria-hidden className="igr:ml-auto igr:shrink-0 igr:rounded-full igr:bg-primary igr:px-1.5 igr:text-caption igr:leading-[18px] igr:font-semibold igr:text-primary-foreground igr:tabular-nums">
                {count}
            </span>
            <span className="igr:sr-only">{` (${t('ui.sectionNav.waiting', { count: Number.parseInt(count, 10), n: count })})`}</span>
        </>
    );
}

function LockMark({ lock }: { lock: NavLock }) {
    const { t } = useTranslation();
    return (
        <>
            <Lock className="igr:size-3 igr:shrink-0" aria-hidden />
            <span className="igr:sr-only">{` (${t(lockLabelKey(lock))})`}</span>
        </>
    );
}

/** El punto de «nuevo»: la herramienta acaba de aparecer en el menú (al activar una estrategia) y no se ha abierto. */
function FreshDot() {
    const { t } = useTranslation();
    return (
        <>
            <span aria-hidden className="igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" />
            <span className="igr:sr-only">{` (${t('ui.sectionNav.fresh')})`}</span>
        </>
    );
}

/** Fijar en el menú o quitarla (por persona). Con mouse aparece al pasar por la entrada; en pantallas táctiles, siempre. */
function PinButton({ entry, pins }: { entry: Entry; pins: readonly string[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const pin = useNavPin(workspace.id, pins);
    const label = t(entry.pinned ? 'ui.sectionNav.unpin' : 'ui.sectionNav.pin', { name: entry.label });
    const Icon = entry.pinned ? PinOff : Pin;
    return (
        <button
            type="button"
            onClick={() => pin.mutate(entry.key)}
            disabled={pin.isPending}
            aria-label={label}
            title={label}
            className={cn(
                'igr:absolute igr:top-1/2 igr:right-1 igr:flex igr:size-6 igr:-translate-y-1/2 igr:items-center igr:justify-center igr:rounded igr:text-muted-foreground igr:transition-opacity igr:hover:bg-sidebar-accent igr:hover:text-foreground igr:focus-visible:opacity-100 igr:pointer-coarse:right-0 igr:pointer-coarse:size-10',
                entry.onlyOpen ? 'igr:opacity-100' : 'igr:opacity-0 igr:group-hover/entry:opacity-100 igr:pointer-coarse:opacity-100',
            )}
        >
            <Icon className="igr:size-3.5" aria-hidden />
        </button>
    );
}

function TreeEntry({ entry, pins }: { entry: Entry; pins: readonly string[] }) {
    const { t } = useTranslation();
    const intent = useIntentPrefetch();
    // Cada entrada en un renglón (0.59.0): si el nombre no cabe («Privacidad y consentimiento»), se corta con «…» y el
    // nombre completo sale en un tooltip al pasar el puntero o enfocarla.
    return (
        <li className="igr:group/entry igr:relative">
            <Tooltip content={entry.label} side="right" onlyIfTruncated>
                <Link
                    to={entry.to}
                    {...intent(entry.to)}
                    aria-current={entry.active && entry.children.length === 0 ? 'page' : undefined}
                    title={entry.lock ? t(lockLabelKey(entry.lock)) : undefined}
                    className={cn(
                        'igr:relative igr:flex igr:min-h-8 igr:items-center igr:gap-2 igr:rounded-md igr:px-2.5 igr:py-1.5 igr:text-support igr:leading-tight igr:transition-colors',
                        TOUCH_TALL,
                        entry.pinnable && 'igr:pr-8 igr:pointer-coarse:pr-11',
                        entry.active
                            ? 'igr:bg-card igr:font-medium igr:text-foreground igr:shadow-sm'
                            : 'igr:text-muted-foreground igr:hover:bg-sidebar-accent igr:hover:text-foreground',
                    )}
                >
                    <span data-truncate className="igr:min-w-0 igr:flex-1 igr:truncate">
                        {entry.label}
                    </span>
                    {entry.count ? <CountMark count={entry.count} /> : null}
                    {entry.fresh ? <FreshDot /> : null}
                    {entry.lock ? <LockMark lock={entry.lock} /> : null}
                </Link>
            </Tooltip>
            {entry.pinnable ? <PinButton entry={entry} pins={pins} /> : null}
            {entry.children.length > 0 ? (
                <ul className="igr:mt-0.5 igr:mb-1 igr:ml-3 igr:space-y-0.5 igr:border-l igr:border-border-strong igr:pl-2">
                    {entry.children.map((child) => (
                        <li key={child.key}>
                            <Tooltip content={child.label} side="right" onlyIfTruncated>
                                <Link
                                    to={child.to}
                                    aria-current={child.active ? 'page' : undefined}
                                    className={cn(
                                        'igr:block igr:truncate igr:rounded-md igr:px-2 igr:py-1.5 igr:text-support igr:leading-4 igr:transition-colors igr:pointer-coarse:py-3',
                                        child.active ? 'igr:font-medium igr:text-primary' : 'igr:text-muted-foreground igr:hover:bg-sidebar-accent igr:hover:text-foreground',
                                    )}
                                >
                                    {child.label}
                                </Link>
                            </Tooltip>
                        </li>
                    ))}
                </ul>
            ) : null}
        </li>
    );
}

/**
 * Subnavegación de la sección dentro de la barra lateral (rediseño v2 §3, a la izquierda del contenido en el escritorio,
 * como Polaris o Stripe): las entradas de la sección actual, debajo de ella y con sangría. Sin íconos para no competir
 * con las secciones; las que no pueden servir todavía llevan un candado. La entrada actual es `aria-current="page"`.
 *
 * Estrategias (enfoque-v3.md §2.1 y §3): sus herramientas van por grupo y solo las que se usan, las fijadas y la abierta;
 * cada una se puede fijar o quitar del menú, la que acaba de aparecer lleva un punto, y al final «Todas las herramientas»
 * lleva a la pestaña del catálogo.
 */
export function SectionNavTree({
    section,
    location,
    base,
    ctx,
    fresh = new Set<string>(),
}: {
    section: NavSection;
    location: NavLocation;
    base: string;
    ctx: NavContext;
    fresh?: ReadonlySet<string>;
}) {
    const { t } = useTranslation();
    const { search } = useLocation();
    const entries = useEntries(section, location, base, ctx, false, fresh);
    const pins = ctx.pins ?? [];
    const hasTools = section.items.some((i) => i.group !== undefined);
    const label = t('ui.sectionNav.label', {
        section: sectionName(t, section.key, ctx.vertical),
    });
    if (!hasTools) {
        return (
            <ul aria-label={label} className="igr:mt-0.5 igr:mb-2 igr:ml-[19px] igr:space-y-0.5 igr:border-l igr:border-border-strong igr:pl-2.5">
                {entries.map((entry) => (
                    <TreeEntry key={entry.key} entry={entry} pins={pins} />
                ))}
            </ul>
        );
    }
    const groups = groupedItems(entries);
    const catalogActive = location.isEntry && onToolsTab(section, search);
    return (
        <div aria-label={label} role="group" className="igr:mt-0.5 igr:mb-2 igr:ml-[19px] igr:border-l igr:border-border-strong igr:pl-2.5">
            {groups.length === 0 ? <p className="igr:px-2.5 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t('ui.sectionNav.noTools')}</p> : null}
            {groups.map(({ group, items }) => {
                const id = `igr-nav-group-${section.key}-${group ?? 'main'}`;
                return (
                    <div key={group ?? 'main'} className="igr:mb-1.5">
                        {group ? (
                            // En un renglón (0.59.0): el nombre corto del menú si lo tiene («Mensajes y campañas»), y si
                            // aun así no cabe, cortado con el nombre completo al pasar el puntero.
                            <p
                                id={id}
                                title={t(`nav.groups.${group}`)}
                                className="igr:truncate igr:px-2.5 igr:pt-2 igr:pb-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground"
                            >
                                {t([`nav.groupsMenu.${group}`, `nav.groups.${group}`])}
                            </p>
                        ) : null}
                        <ul aria-labelledby={group ? id : undefined} className="igr:space-y-0.5">
                            {items.map((entry) => (
                                <TreeEntry key={entry.key} entry={entry} pins={pins} />
                            ))}
                        </ul>
                    </div>
                );
            })}
            <Link
                to={toolsCatalogPath(base)}
                aria-current={catalogActive ? 'page' : undefined}
                className={cn(
                    'igr:flex igr:min-h-8 igr:items-center igr:gap-2 igr:rounded-md igr:px-2.5 igr:py-1.5 igr:text-support igr:transition-colors',
                    TOUCH_TALL,
                    catalogActive ? 'igr:font-medium igr:text-foreground' : 'igr:text-muted-foreground igr:hover:bg-sidebar-accent igr:hover:text-foreground',
                )}
            >
                <Wrench className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {t('ui.sectionNav.allTools')}
            </Link>
        </div>
    );
}

/**
 * La subnavegación con la barra lateral contraída en una pantalla que llena el alto (la bandeja, 0.59.0): debajo del
 * ícono de la sección, el ícono de cada entrada con su nombre en un tooltip. Ahí no hay control segmentado arriba del
 * contenido, y así Agente con IA, Tableros o Comentarios siguen a un clic sin expandir la barra.
 */
export function SectionNavIcons({ section, location, base, ctx }: { section: NavSection; location: NavLocation; base: string; ctx: NavContext }) {
    const { t } = useTranslation();
    const entries = useEntries(section, location, base, ctx, false, new Set<string>());
    const intent = useIntentPrefetch();
    if (entries.length === 0) return null;
    return (
        <ul aria-label={t('ui.sectionNav.label', { section: sectionName(t, section.key, ctx.vertical) })} className="igr:mx-auto igr:mt-1 igr:mb-2 igr:w-10 igr:space-y-0.5 igr:rounded-lg igr:bg-sidebar-accent/70 igr:py-1">
            {entries.map((entry) => {
                const Icon = entry.icon;
                const name = entry.lock ? `${entry.label} · ${t(lockLabelKey(entry.lock))}` : entry.count ? `${entry.label} · ${t('ui.sectionNav.waiting', { count: Number.parseInt(entry.count, 10), n: entry.count })}` : entry.label;
                return (
                    <li key={entry.key}>
                        <Tooltip content={name} side="right">
                            <Link
                                to={entry.to}
                                {...intent(entry.to)}
                                aria-current={entry.active ? 'page' : undefined}
                                aria-label={name}
                                className={cn(
                                    'igr:relative igr:mx-auto igr:flex igr:size-8 igr:items-center igr:justify-center igr:rounded-md igr:transition-colors igr:pointer-coarse:size-10',
                                    entry.active ? 'igr:bg-card igr:text-primary igr:shadow-sm' : 'igr:text-muted-foreground igr:hover:bg-sidebar-accent igr:hover:text-foreground',
                                )}
                            >
                                <Icon className="igr:size-4" aria-hidden />
                                {entry.lock ? <span aria-hidden className="igr:absolute igr:top-1 igr:right-1 igr:size-1.5 igr:rounded-full igr:bg-muted-foreground/60" /> : null}
                                {entry.count ? <span aria-hidden className="igr:absolute igr:top-1 igr:right-1 igr:size-1.5 igr:rounded-full igr:bg-primary" /> : null}
                            </Link>
                        </Tooltip>
                    </li>
                );
            })}
        </ul>
    );
}

/**
 * Subnavegación de la sección como control segmentado arriba del contenido (rediseño v2 §8): en el celular y la tableta,
 * y en el escritorio cuando la barra lateral está contraída. Se desplaza de lado sin barra visible y con la entrada
 * activa a la vista. Empieza por «Resumen» (la página de entrada de la sección). Una entrada activa con pantallas
 * hermanas se abre en ellas (Conexiones → WhatsApp y anuncios, tu web, canales). En Estrategias, solo las herramientas
 * en uso (como en la barra lateral) y al final «Todas las herramientas».
 *
 * Siempre hay una sola marcada (0.84.0, `SectionNav.test.tsx` recorre todas las rutas): la pantalla abierta sale en su lugar
 * aunque no se use o no aplique al negocio, y una que es parte de otra marca a su madre (`NavItem.parent`).
 */
export function SectionNav({ section, location, base, ctx, className }: { section: NavSection; location: NavLocation; base: string; ctx: NavContext; className?: string }) {
    const { t } = useTranslation();
    const { search } = useLocation();
    const fresh = useSectionFresh(section, location, ctx);
    const entries = useEntries(section, location, base, ctx, true, fresh);
    const intent = useIntentPrefetch();
    const hasTools = section.items.some((i) => i.group !== undefined);
    const catalogActive = location.isEntry && onToolsTab(section, search);
    // Con mouse se desplaza con la rueda, arrastrando o con las flechas de los lados (0.11.0); con el dedo, el borde que sigue se
    // desvanece: Configuración tiene diez entradas y en el celular se ven tres (0.84.0). La actual queda con sus vecinas a la vista.
    const { ref: scroller, start, end, scrollByPage, fade } = useHorizontalScroll<HTMLDivElement>('[aria-current="page"]');

    const pill = (active: boolean) =>
        cn(
            'igr:flex igr:h-8 igr:items-center igr:gap-1.5 igr:rounded-lg igr:px-3 igr:text-support igr:whitespace-nowrap igr:transition-colors',
            TOUCH_SEGMENT,
            active ? 'igr:bg-card igr:font-medium igr:text-foreground igr:shadow-sm' : 'igr:text-muted-foreground igr:hover:text-foreground',
        );

    return (
        <nav
            aria-label={t('ui.sectionNav.label', {
                section: sectionName(t, section.key, ctx.vertical),
            })}
            className={cn('igr:mb-5', className)}
        >
            <div className="igr:relative">
                <div ref={scroller} className={cn('igr:scrollbar-none igr:relative igr:-mx-4 igr:overflow-x-auto igr:px-4 igr:md:mx-0 igr:md:px-0', fade)}>
                    <ul className="igr:inline-flex igr:min-w-max igr:items-center igr:gap-0.5 igr:rounded-xl igr:bg-secondary igr:p-1">
                        {entries.flatMap((entry) => {
                            const Icon = entry.icon;
                            if (entry.children.length > 0) {
                                return entry.children.map((child) => (
                                    <li key={`${entry.key}-${child.key}`} className="igr:shrink-0">
                                        <Link to={child.to} aria-current={child.active ? 'page' : undefined} className={pill(child.active)}>
                                            <Icon className={cn('igr:size-3.5 igr:shrink-0', child.active && 'igr:text-primary')} aria-hidden />
                                            {child.label}
                                        </Link>
                                    </li>
                                ));
                            }
                            return [
                                <li key={entry.key} className="igr:shrink-0">
                                    <Link to={entry.to} {...intent(entry.to)} aria-current={entry.active ? 'page' : undefined} className={pill(entry.active)}>
                                        <Icon className={cn('igr:size-3.5 igr:shrink-0', entry.active && 'igr:text-primary')} aria-hidden />
                                        {entry.label}
                                        {entry.count ? <CountMark count={entry.count} /> : null}
                                        {entry.fresh ? <FreshDot /> : null}
                                        {entry.lock ? <LockMark lock={entry.lock} /> : null}
                                    </Link>
                                </li>,
                            ];
                        })}
                        {hasTools ? (
                            <li className="igr:shrink-0">
                                <Link to={toolsCatalogPath(base)} aria-current={catalogActive ? 'page' : undefined} className={pill(catalogActive)}>
                                    <Wrench className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                    {t('ui.sectionNav.allTools')}
                                </Link>
                            </li>
                        ) : null}
                    </ul>
                </div>
                <ScrollArrows start={start} end={end} onScroll={scrollByPage} />
            </div>
        </nav>
    );
}
