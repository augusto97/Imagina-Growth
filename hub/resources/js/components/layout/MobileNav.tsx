import * as DialogPrimitive from '@radix-ui/react-dialog';
import { Menu, Search, Sparkles, X } from 'lucide-react';
import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router';
import { preloadAssistant } from '@/features/assistant/AssistantHost';
import { useAssistant } from '@/features/assistant/model';
import { DESKTOP_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { returnFocus } from '@/lib/focus';
import { useUi } from '@/stores/ui';
import { preloadCommandPalette } from './commandPaletteLoader';
import { NoticeBell } from '@/features/notices/NoticeBell';
import { BOTTOM_MENU_ID, useMobileChrome } from './BottomNav';
import { Logo } from './Logo';
import { Sidebar } from './Sidebar';

/**
 * Celular y tableta (menos de 1024 px, docs/auditoria-2026-11.md U1 y U9): una barra superior fija con el menú, que abre
 * la misma navegación como panel lateral y se cierra al cambiar de página. Va fuera del contenedor que se desplaza
 * (`WorkspaceLayout`), así siempre se ve; desde `lg` la reemplaza la barra lateral fija.
 *
 * 0.81.0: con la barra de abajo a la vista, el menú se abre desde su «Menú» y aquí no se repite; con un chat abierto en
 * el celular, esta barra no sale (los mensajes necesitan ese espacio y la flecha del chat vuelve a la lista).
 */
export function MobileNav() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const setCommandOpen = useUi((s) => s.setCommandOpen);
    const askAi = useAssistant((s) => s.ask);
    const location = useLocation();
    // Al pasar a escritorio (girar la tableta, agrandar la ventana) el panel se cierra: ahí manda la barra lateral fija.
    const desktop = useMedia(DESKTOP_QUERY);
    // Abierto solo en la página donde se abrió: al navegar se cierra solo. En el store, para que también lo abra «Menú»
    // de la barra de abajo (0.25.1).
    const openedAt = useUi((s) => s.mobileMenuAt);
    const setOpenedAt = useUi((s) => s.setMobileMenuAt);
    const open = !desktop && openedAt === location.pathname;
    const { inChat, bottom } = useMobileChrome();
    const trigger = useRef<HTMLButtonElement>(null);
    if (inChat) return null;

    return (
        <DialogPrimitive.Root open={open} onOpenChange={(o) => setOpenedAt(o ? location.pathname : null)}>
            <header className="igr:flex igr:h-13 igr:shrink-0 igr:items-center igr:gap-0.5 igr:border-b igr:bg-card igr:px-4 igr:lg:hidden">
                {bottom.length === 0 ? (
                    <DialogPrimitive.Trigger ref={trigger} className="igr:-ml-2 igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-lg igr:hover:bg-accent" aria-label={t('nav.openMenu')}>
                        <Menu className="igr:size-5" aria-hidden />
                    </DialogPrimitive.Trigger>
                ) : null}
                <div className="igr:min-w-0 igr:flex-1">
                    <Logo brand={workspace.branding ?? null} />
                </div>
                {workspace.abilities.includes('useAi') ? (
                    <button
                        type="button"
                        onClick={() => askAi()}
                        onPointerDown={preloadAssistant}
                        className="igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-lg igr:text-primary igr:hover:bg-accent"
                        aria-label={t('nav.askAi')}
                    >
                        <Sparkles className="igr:size-5" aria-hidden />
                    </button>
                ) : null}
                <NoticeBell variant="mobile" />
                <button
                    type="button"
                    onClick={() => setCommandOpen(true)}
                    onPointerDown={preloadCommandPalette}
                    className="igr:-mr-2 igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-lg igr:hover:bg-accent"
                    aria-label={t('command.search')}
                >
                    <Search className="igr:size-5" aria-hidden />
                </button>
            </header>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="igr-overlay igr:fixed igr:inset-0 igr:z-50 igr:bg-[oklch(0.16_0.02_285/0.45)] igr:lg:hidden" />
                <DialogPrimitive.Content
                    // Vuelve al «Menú» que lo abrió, salvo que se haya ido a otra pantalla: ahí el foco ya está en su título.
                    onCloseAutoFocus={(e) => {
                        e.preventDefault();
                        returnFocus({ node: document.getElementById(BOTTOM_MENU_ID) ?? trigger.current, menuButton: null, dialog: null });
                    }}
                    className="igr-sheet-left igr:fixed igr:inset-y-0 igr:left-0 igr:z-50 igr:flex igr:h-dvh igr:w-72 igr:max-w-[85vw] igr:bg-sidebar igr:pt-[env(safe-area-inset-top)] igr:pb-[env(safe-area-inset-bottom)] igr:rounded-r-2xl igr:shadow-lg igr:focus:outline-none igr:lg:hidden"
                >
                    <DialogPrimitive.Title className="igr:sr-only">{t('nav.main')}</DialogPrimitive.Title>
                    <DialogPrimitive.Description className="igr:sr-only">{t('nav.main')}</DialogPrimitive.Description>
                    <div className="igr:h-full igr:w-full igr:[&>aside]:w-full">
                        <Sidebar mode="drawer" />
                    </div>
                    <DialogPrimitive.Close
                        className="igr:absolute igr:right-1.5 igr:top-[calc(0.5rem+env(safe-area-inset-top))] igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-lg igr:text-muted-foreground igr:hover:bg-sidebar-accent"
                        aria-label={t('common.close')}
                    >
                        <X className="igr:size-4" aria-hidden />
                    </DialogPrimitive.Close>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
