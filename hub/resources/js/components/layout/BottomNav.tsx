import { Menu } from 'lucide-react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { useIntentPrefetch } from '@/app/prefetch';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useUi } from '@/stores/ui';
import { conversationInPath, inboxBadgeView, useInboxBadgeCounts } from './inboxBadge';
import { locatePage, navContext, type NavSection, sectionLink, sectionName, visibleSections } from './nav';
import { NavCount, NavCountText } from './NavCount';

/** Las secciones de la barra de abajo, en este orden (las que la persona no ve, no salen). */
export const BOTTOM_SECTIONS = ['home', 'conversations', 'customers', 'results'] as const;

/** Las secciones de la barra de abajo que esta persona ve, en su orden. */
export function bottomSections(sections: readonly NavSection[]): NavSection[] {
    return BOTTOM_SECTIONS.flatMap((key) => sections.filter((s) => s.key === key && !s.admin));
}

/** El botón «Menú» de la barra de abajo: al cerrar el menú, el foco vuelve a él. */
export const BOTTOM_MENU_ID = 'igr-bottom-menu';

/**
 * Qué se ve de la navegación en el celular y la tableta (0.81.0): con un chat abierto a pantalla completa en el celular,
 * ninguna barra; en lo demás, el menú se abre desde «Menú» de abajo y no se repite arriba.
 */
export function useMobileChrome(): { inChat: boolean; bottom: NavSection[] } {
    const { workspace } = useWorkspace();
    const { pathname } = useLocation();
    const phone = useMedia(PHONE_QUERY);
    const bottom = useMemo(() => bottomSections(visibleSections(navContext(workspace))), [workspace]);
    return { inChat: phone && conversationInPath(pathname) !== null, bottom };
}

/**
 * La barra de abajo del celular y la tableta (0.25.1, menos de `lg`): Inicio, Conversaciones («Chats», directo a la
 * bandeja, con el número de chats sin leer o que esperan a una persona), Clientes, Resultados y «Menú», que abre el menú
 * completo.
 * Conversaciones es lo más usado de la app: ya no queda dos toques adentro del menú.
 *
 * Va en el flujo de la columna, debajo de `main` (no fija): no tapa el contenido y la zona segura de abajo la deja el
 * marco. Con un chat abierto a pantalla completa en el celular no se pinta: el editor necesita ese espacio.
 */
export function BottomNav() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pathname } = useLocation();
    const { inChat, bottom: shown } = useMobileChrome();
    const ctx = useMemo(() => navContext(workspace), [workspace]);
    const sections = useMemo(() => visibleSections(ctx), [ctx]);
    const count = inboxBadgeView(useInboxBadgeCounts(workspace));
    const openMenu = useUi((s) => s.setMobileMenuAt);
    const intent = useIntentPrefetch();
    const base = `/w/${workspace.id}`;
    const here = locatePage(sections, ctx, pathname, base);

    if (shown.length === 0 || inChat) {
        return null;
    }
    return (
        <nav aria-label={t('nav.bottom.label')} className="igr:flex igr:h-14 igr:shrink-0 igr:items-stretch igr:border-t igr:bg-background/95 igr:px-1 igr:backdrop-blur igr:lg:hidden">
            {shown.map((section) => {
                const Icon = section.icon;
                const href = sectionLink(base, section, ctx);
                const active = here?.section.key === section.key;
                return (
                    <Link
                        key={section.key}
                        to={href}
                        {...intent(href)}
                        aria-current={active ? 'page' : undefined}
                        className={cn(
                            'igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:items-center igr:justify-center igr:gap-0.5 igr:rounded-lg igr:text-[11px] igr:font-medium igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                            active ? 'igr:text-primary' : 'igr:text-muted-foreground igr:hover:text-foreground',
                        )}
                    >
                        <span className={cn('igr:relative igr:flex igr:h-7 igr:w-12 igr:items-center igr:justify-center igr:rounded-full igr:transition-colors', active && 'igr:bg-brand-soft')}>
                            <Icon className="igr:size-5" aria-hidden />
                            {section.key === 'conversations' && count ? <NavCount view={count} floating announce={false} className="igr:top-0 igr:right-1" /> : null}
                        </span>
                        <span className="igr:max-w-full igr:truncate igr:px-0.5">
                            {/* «Conversaciones» no cabe en un quinto de un celular: abajo, «Chats». */}
                            {section.key === 'conversations' ? t('nav.bottom.conversations') : sectionName(t, section.key, ctx.vertical ?? null)}
                        </span>
                        {section.key === 'conversations' && count ? <NavCountText view={count} /> : null}
                    </Link>
                );
            })}
            <button
                type="button"
                id={BOTTOM_MENU_ID}
                onClick={() => openMenu(pathname)}
                className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:items-center igr:justify-center igr:gap-0.5 igr:rounded-lg igr:text-[11px] igr:font-medium igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
            >
                <span className="igr:flex igr:h-7 igr:w-12 igr:items-center igr:justify-center">
                    <Menu className="igr:size-5" aria-hidden />
                </span>
                {t('nav.bottom.menu')}
            </button>
        </nav>
    );
}
