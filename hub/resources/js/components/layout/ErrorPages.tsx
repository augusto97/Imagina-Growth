import { ArrowLeft, Home, RefreshCw, Search, TriangleAlert, WifiOff } from 'lucide-react';
import { useContext, useMemo, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { isRouteErrorResponse, Link, useLocation, useNavigate, useRouteError } from 'react-router';
import { Button } from '@/components/ui/button';
import { BoxFold } from '@/components/ui/fold';
import { IconTile } from '@/components/ui/icon-tile';
import { Illustration } from '@/components/ui/illustrations';
import { Kbd } from '@/components/ui/kbd';
import { useMissingPart } from '@/app/useMissingPart';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { checkConnection } from '@/lib/connection';
import { isMissingPart } from '@/lib/deployRecovery';
import { useUi } from '@/stores/ui';
import { flattenNav, itemPath, navContext, sectionName, sectionPath, visibleSections } from './nav';
import { missingPath, suggestPages } from './notFound';
import { isMacPlatform } from './Sidebar';

/** ¿Falló la descarga de una pantalla? Por la conexión, o porque se publicó una versión nueva con la app abierta. */
export const isStaleChunkError = isMissingPart;

/**
 * El marco de las páginas de error (0.59.0): centrado en el espacio del contenido (dentro del menú, si lo hay), con la
 * ilustración o el ícono, una etiqueta corta, el título, qué pasó y las acciones.
 */
function ErrorFrame({ art, eyebrow, title, description, actions, children }: { art: ReactNode; eyebrow: string; title: string; description: ReactNode; actions: ReactNode; children?: ReactNode }) {
    // Dentro del panel ya hay una zona principal; fuera (una dirección que no existe, sin negocio), es esta.
    const alone = useContext(WorkspaceContext) === null;
    const Frame = alone ? 'main' : 'div';
    return (
        <Frame id={alone ? 'igr-main' : undefined} className="igr:flex igr:min-h-[min(36rem,80dvh)] igr:w-full igr:items-center igr:justify-center igr:px-4 igr:py-10">
            <div className="igr-enter igr:flex igr:w-full igr:max-w-lg igr:flex-col igr:items-center igr:text-center">
                {art}
                <p className="igr:mt-4 igr:rounded-full igr:bg-muted igr:px-2.5 igr:py-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground igr:tabular-nums">{eyebrow}</p>
                <h1 className="igr:mt-3 igr:text-xl igr:font-semibold igr:tracking-tight igr:text-foreground">{title}</h1>
                <div className="igr:mt-2 igr:max-w-md igr:text-support igr:text-muted-foreground">{description}</div>
                <div className="igr:mt-6 igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-2">{actions}</div>
                {children}
            </div>
        </Frame>
    );
}

/** «Buscar · Ctrl K»: abre la paleta (solo dentro de un espacio de trabajo, donde vive). */
function SearchButton() {
    const { t } = useTranslation();
    const setCommandOpen = useUi((s) => s.setCommandOpen);
    const mac = isMacPlatform();
    return (
        <Button variant="outline" onClick={() => setCommandOpen(true)} aria-keyshortcuts={mac ? 'Meta+K' : 'Control+K'}>
            <Search aria-hidden />
            {t('errors.search')}
            <span className="igr:ml-1 igr:hidden igr:items-center igr:gap-0.5 igr:md:flex igr:pointer-coarse:hidden" aria-hidden>
                <Kbd>{mac ? '⌘' : 'Ctrl'}</Kbd>
                <Kbd>K</Kbd>
            </span>
        </Button>
    );
}

/** Las acciones de siempre: ir al Inicio (del espacio de trabajo, si hay uno), volver y buscar. */
function useHome(): { home: string; inWorkspace: boolean } {
    const ctx = useContext(WorkspaceContext);
    return ctx ? { home: `/w/${ctx.workspace.id}`, inWorkspace: true } : { home: '/', inWorkspace: false };
}

/**
 * La página 404 (0.59.0): qué pasó, la dirección que no existe, las pantallas parecidas («¿Buscabas esto?»), y volver,
 * ir al Inicio o buscar con ⌘K / Ctrl+K. Dentro de un espacio de trabajo se ve con el menú.
 */
export function NotFoundPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const { pathname } = useLocation();
    const ctx = useContext(WorkspaceContext);
    const { home, inWorkspace } = useHome();
    const path = missingPath(pathname);
    const suggestions = useMemo(() => {
        if (!ctx) return [];
        const nav = navContext(ctx.workspace);
        const base = `/w/${ctx.workspace.id}`;
        // Las pantallas y también las secciones con su página de entrada (Conversaciones, Clientes…).
        const visible = visibleSections(nav);
        const entries = [...visible.filter((section) => section.items.length > 0 && section.to !== ''), ...flattenNav(visible)];
        const candidates = entries.map((entry) => {
            const isSection = 'items' in entry;
            return {
                key: `${isSection ? 'seccion' : 'pantalla'}:${entry.key}`,
                label: isSection ? sectionName(t, entry.key, nav.vertical) : t(`nav.${entry.key}`),
                to: entry.to,
                keywords: isSection ? '' : t(`nav.keywords.${entry.key}`, { defaultValue: '' }),
                href: isSection ? sectionPath(base, entry) : itemPath(base, entry),
                icon: entry.icon,
            };
        });
        const found = suggestPages(pathname, candidates);
        return found.map((f) => candidates.find((c) => c.key === f.key)).filter((c) => c !== undefined);
    }, [ctx, pathname, t]);
    const canGoBack = typeof window !== 'undefined' && window.history.length > 1;

    return (
        <ErrorFrame
            art={<Illustration name="search" className="igr:w-40" />}
            eyebrow={t('errors.notFoundEyebrow')}
            title={t('errors.notFound')}
            description={
                <>
                    <p>{t('errors.notFoundDescription')}</p>
                    {path !== '' ? (
                        <p className="igr:mt-3">
                            <code className="igr:inline-block igr:max-w-full igr:truncate igr:rounded-md igr:border igr:bg-card igr:px-2 igr:py-0.5 igr:align-middle igr:font-mono igr:text-caption igr:text-foreground">/{path}</code>
                        </p>
                    ) : null}
                </>
            }
            actions={
                <>
                    <Button asChild>
                        <Link to={home}>
                            <Home aria-hidden />
                            {t('common.goHome')}
                        </Link>
                    </Button>
                    {canGoBack ? (
                        <Button variant="outline" onClick={() => void navigate(-1)}>
                            <ArrowLeft aria-hidden />
                            {t('common.back')}
                        </Button>
                    ) : null}
                    {inWorkspace ? <SearchButton /> : null}
                </>
            }
        >
            {suggestions.length > 0 ? (
                <nav aria-labelledby="igr-404-suggestions" className="igr:mt-8 igr:w-full igr:text-left">
                    <p id="igr-404-suggestions" className="igr:mb-2 igr:text-center igr:text-caption igr:font-medium igr:text-muted-foreground">
                        {t('errors.suggestions')}
                    </p>
                    <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card">
                        {suggestions.map((s) => {
                            const Icon = s.icon;
                            return (
                                <li key={s.key}>
                                    <Link to={s.href} className="igr:flex igr:items-center igr:gap-3 igr:px-3.5 igr:py-2.5 igr:text-support igr:transition-colors igr:hover:bg-accent">
                                        <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                        <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:font-medium igr:text-foreground">{s.label}</span>
                                        <span className="igr:truncate igr:font-mono igr:text-caption igr:text-muted-foreground">/{s.to}</span>
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </nav>
            ) : null}
        </ErrorFrame>
    );
}

/**
 * La página de error de una ruta (`errorElement`, 0.59.0): en lugar de la pantalla de React Router con la traza, qué
 * pasó en palabras, «Volver a intentar», el Inicio y buscar. Si lo que falló es la descarga de una pantalla (se publicó
 * una versión nueva), lo dice y ofrece recargar; si es que no hay conexión, espera a que vuelva (0.84.0). Un 404 de una ruta
 * muestra la página 404.
 */
export function RouteErrorPage() {
    const error = useRouteError();
    const { t } = useTranslation();
    const { home, inWorkspace } = useHome();
    const stale = isStaleChunkError(error);
    const { offline } = useMissingPart(stale);
    if (isRouteErrorResponse(error) && error.status === 404) {
        return <NotFoundPage />;
    }
    if (offline) {
        return (
            <ErrorFrame
                art={<IconTile icon={WifiOff} tone="amber" size="lg" />}
                eyebrow={t('errors.title')}
                title={t('errors.offline.title')}
                description={<p>{t('errors.offline.description')}</p>}
                actions={<Button onClick={() => void checkConnection()}>{t('common.retry')}</Button>}
            />
        );
    }
    const detail = isRouteErrorResponse(error) ? `${error.status} ${error.statusText}` : error instanceof Error ? error.message : '';
    return (
        <ErrorFrame
            art={<IconTile icon={stale ? RefreshCw : TriangleAlert} tone={stale ? 'brand' : 'amber'} size="lg" />}
            eyebrow={t('errors.title')}
            title={stale ? t('errors.update.title') : t('errors.crash.title')}
            description={<p>{stale ? t('errors.update.description') : t('errors.crash.description')}</p>}
            actions={
                <>
                    <Button onClick={() => window.location.reload()}>
                        <RefreshCw aria-hidden />
                        {stale ? t('errors.update.reload') : t('errors.crash.retry')}
                    </Button>
                    <Button variant="outline" asChild>
                        <a href={home}>
                            <Home aria-hidden />
                            {t('common.goHome')}
                        </a>
                    </Button>
                    {inWorkspace ? <SearchButton /> : null}
                </>
            }
        >
            {!stale && detail !== '' ? (
                <BoxFold className="igr:mt-8 igr:w-full igr:bg-card igr:text-left" label={t('errors.crash.details')}>
                    <p className="igr:font-mono igr:text-caption igr:break-words igr:text-muted-foreground">{detail}</p>
                </BoxFold>
            ) : null}
        </ErrorFrame>
    );
}
