import { LogOut, Plus, UserRound } from 'lucide-react';
import { useEffect, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useLocation } from 'react-router';
import { useMe } from '@/api/queries';
import type { Me, Workspace } from '@/api/types';
import { FullPageSkeleton } from '@/components/layout/guards';
import { Logo } from '@/components/layout/Logo';
import { LAYOUT_CLASS } from '@/components/layout/pageLayout';
import { Button } from '@/components/ui/button';
import { useLogout } from '@/features/auth/useLogout';
import { ownWorkspace } from '@/features/settings/closure';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { setLocale } from '@/lib/i18n';
import { useUi } from '@/stores/ui';
import { PlatformPage } from './PlatformPage';

/**
 * `/plataforma` (0.84.0): el panel de la plataforma sin pasar por un negocio; es la dirección de los correos que le llegan a
 * quien la administra. Con un negocio propio abre en él, con el menú de siempre. Sin uno (o solo ayudando a un cliente) se
 * ve aquí, con lo mínimo alrededor: su cuenta, crear un negocio y salir.
 */
export function PlatformEntry() {
    const { data: me } = useMe();
    const { pathname, search } = useLocation();
    const last = useUi((s) => s.lastWorkspaceId);
    if (!me) return <FullPageSkeleton />;
    if (!me.user.is_platform_admin) return <Navigate to="/" replace />;
    const own = ownWorkspace(me, last);
    if (own) return <Navigate to={`/w/${own.id}/plataforma${search}`} replace />;
    // El servidor no abre nada de la plataforma sin la verificación en dos pasos (`EnsurePlatformAdmin`).
    if (!me.user.two_factor_enabled) return <Navigate to={`/seguridad?next=${encodeURIComponent(pathname + search)}&requerido=1`} replace />;
    return <Standalone me={me} />;
}

function Standalone({ me }: { me: Me }) {
    const { t } = useTranslation();
    const logout = useLogout();
    const locale = me.user.locale;
    useEffect(() => setLocale(locale), [locale]);
    // El panel solo usa de un negocio cómo escribir las fechas y el país de los festivos: aquí, los de la persona.
    const context = useMemo(() => {
        const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
        const workspace = { id: '', name: '', locale, timezone, country: locale.split('-')[1] ?? 'CO', abilities: [] } as unknown as Workspace;
        return { me, workspace };
    }, [me, locale]);

    return (
        <WorkspaceContext.Provider value={context}>
            <div className="igr:flex igr:h-[100dvh] igr:flex-col igr:bg-sidebar igr:pt-[env(safe-area-inset-top)] igr:pb-[env(safe-area-inset-bottom)]">
                <header className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:px-4 igr:py-2 igr:lg:px-6">
                    <Logo />
                    <nav aria-label={t('nav.accountPages')} className="igr:flex igr:items-center igr:gap-1">
                        <Button variant="ghost" size="sm" className="igr:max-lg:h-10" asChild>
                            <Link to="/onboarding">
                                <Plus />
                                <span className="igr:max-sm:sr-only">{t('platform.entry.newBusiness')}</span>
                            </Link>
                        </Button>
                        <Button variant="ghost" size="sm" className="igr:max-lg:h-10" asChild>
                            <Link to={`/cuenta?next=${encodeURIComponent('/plataforma')}`}>
                                <UserRound />
                                <span className="igr:max-sm:sr-only">{t('nav.account')}</span>
                            </Link>
                        </Button>
                        <Button variant="ghost" size="sm" className="igr:max-lg:h-10" onClick={() => void logout()}>
                            <LogOut />
                            <span className="igr:max-sm:sr-only">{t('auth.logout')}</span>
                        </Button>
                    </nav>
                </header>
                <main id="igr-main" className="igr:relative igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:bg-background igr:max-lg:border-t igr:lg:mx-2 igr:lg:mb-2 igr:lg:rounded-2xl igr:lg:border igr:lg:shadow-sm">
                    <div className={cn(LAYOUT_CLASS.default)}>
                        <PlatformPage />
                    </div>
                </main>
            </div>
        </WorkspaceContext.Provider>
    );
}
