import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { AlertTriangle, ArrowRight, CircleX, ExternalLink, RotateCw } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { keys, wsPath } from '@/api/queries';
import type { Site, SiteHealthCause, SiteHealthState, SiteHealthStatus } from '@/api/types';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { InlineFold } from '@/components/ui/fold';
import { lineState } from '@/features/any-web/logic';
import type { WebLineState } from '@/features/any-web/types';
import { api, isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { AllowVisits } from './AllowVisits';
import { CONSENT_API_PLUGIN, PluginDownloadButton } from './PluginDownload';
import { SiteStatusBadge } from './SiteBits';

/* Semáforo de salud del sitio (docs/auditoria-2026-11.md U4 y F6): al día, con atraso o sin datos, con qué hacer. */

const TONE: Record<SiteHealthState, { variant: 'success' | 'warning' | 'destructive'; dot: 'success' | 'warning' | 'destructive' }> = {
    ok: { variant: 'success', dot: 'success' },
    lagging: { variant: 'warning', dot: 'warning' },
    no_data: { variant: 'destructive', dot: 'destructive' },
};

/** Una web con la línea de código (0.95.0): lo suyo es si el código está y funciona. */
const LINE_TONE: Record<WebLineState, 'success' | 'warning' | 'destructive'> = { ok: 'success', pending: 'warning', off: 'destructive', gone: 'destructive', blocked: 'destructive' };

/** Sitios activos: el semáforo; pendientes o desconectados: su estado de conexión. */
export function SiteHealthBadge({ site }: { site: Pick<Site, 'status' | 'health_status' | 'install'> }) {
    const { t } = useTranslation();
    const health = site.health_status;
    if (site.install === 'script') {
        const state = lineState(site);
        return (
            <Badge variant={LINE_TONE[state]}>
                <StatusDot tone={LINE_TONE[state]} />
                {t(`sites.line.${state}`)}
            </Badge>
        );
    }
    if (!health || site.status === 'pending' || site.status === 'disconnected') {
        return <SiteStatusBadge status={site.status} />;
    }
    const tone = TONE[health.state];
    return (
        <Badge variant={tone.variant}>
            <StatusDot tone={tone.dot} />
            {t(`sites.health.state.${health.state}`)}
        </Badge>
    );
}

/** Texto de una causa con sus datos (horas, versión, cantidad…). */
export function causeTitle(t: TFunction, cause: SiteHealthCause): string {
    return t(`sites.health.causes.${cause.key}.title`, { ...cause.params, count: typeof cause.params.count === 'number' ? cause.params.count : undefined });
}

export function causeAction(t: TFunction, cause: SiteHealthCause): string {
    // Por qué no se pudo (la tienda lenta, un firewall…) cambia lo que hay que hacer: `action_<reason>`.
    return t(`sites.health.causes.${cause.key}.action`, { ...cause.params, context: typeof cause.params.reason === 'string' ? cause.params.reason : undefined });
}

/** Nombre de un tipo de dato para el dueño: el del perfil 360, el del sitio o, si no hay, el código. */
export function eventLabel(t: TFunction, event: string): string {
    const key = event.replace(/[^a-z0-9]+/gi, '_');
    return t(`contacts.events.${key}`, { defaultValue: t(`sites.eventLabels.${key}`, { defaultValue: event }) });
}

/** La pantalla del plugin en el WordPress del sitio. */
export function pluginUrl(site: Pick<Site, 'url'>): string {
    return `${site.url.replace(/\/+$/, '')}/wp-admin/admin.php?page=imagina-growth`;
}

/** Cómo volver a conectar (0.79.0): empieza en WordPress, y si se desconectó desde aquí el plugin todavía dice «Conectado». */
export function ReconnectSteps({ site, children }: { site: Site; children?: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:mt-2 igr:space-y-2.5">
            <ol className="igr:list-decimal igr:space-y-1 igr:pl-4 igr:text-support">
                {(['open', 'connect', 'choose'] as const).map((step) => (
                    <li key={step}>{t(`sites.health.reconnect.${step}`, { host: site.host })}</li>
                ))}
            </ol>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button asChild size="sm">
                    <a href={pluginUrl(site)} target="_blank" rel="noopener noreferrer">
                        <ExternalLink aria-hidden />
                        {t('sites.health.reconnect.button')}
                    </a>
                </Button>
                {children}
            </div>
        </div>
    );
}

/** Abrir la pantalla del plugin en el WordPress del sitio, en otra pestaña. */
function OpenPlugin({ site }: { site: Site }) {
    const { t } = useTranslation();
    return (
        <Button asChild size="sm" variant="outline">
            <a href={pluginUrl(site)} target="_blank" rel="noopener noreferrer">
                <ExternalLink aria-hidden />
                {t('sites.health.reconnect.button')}
            </a>
        </Button>
    );
}

/** El plugin gratuito con el que se lee la respuesta de un aviso de cookies que no la deja a la vista (S20). */
function SeeConsentApi() {
    const { t } = useTranslation();
    return (
        <Button asChild size="sm" variant="outline">
            <a href={CONSENT_API_PLUGIN} target="_blank" rel="noopener noreferrer">
                <ExternalLink aria-hidden />
                {t('sites.health.causes.consent_unreadable.see')}
            </a>
        </Button>
    );
}

/** Lo que el sitio no pudo enviar sigue guardado allá: se vuelve a enviar con una orden (plugin 0.1.30, 0.84.0). */
function RetryDead({ workspaceId, site }: { workspaceId: string; site: Site }) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const retry = useMutation({
        mutationFn: () => api.post<{ data: { retried?: number } }>(`${wsPath(workspaceId)}/sites/${site.id}/commands/outbox.retry`),
        onSuccess: (res) => {
            toast.success(t('sites.health.causes.outbox_dead.retried', { count: res.data.retried ?? 0 }));
            void qc.invalidateQueries({ queryKey: keys.site(workspaceId, site.id) });
            void qc.invalidateQueries({ queryKey: keys.sites(workspaceId) });
        },
        onError: (e) => toast.error(t('sites.actions.failed'), isApiError(e) && e.message !== '' ? e.message : t('sites.actions.unreachable')),
    });
    return (
        <Button size="sm" variant="outline" loading={retry.isPending} onClick={() => retry.mutate()}>
            <RotateCw aria-hidden />
            {t('sites.health.causes.outbox_dead.retry')}
        </Button>
    );
}

/** Las causas que importan para los tableros: sin visitas del navegador, las visitas y la conversión salen en cero. */
export function trackerMissing(health: SiteHealthStatus | null | undefined): boolean {
    return (health?.causes ?? []).some((c) => c.key === 'browser_missing' || c.key === 'browser_late');
}

/** Un firewall no nos deja entrar: además de decirlo, se muestra qué IP permitir y dónde (0.85.0). */
const blocked = (cause: SiteHealthCause): boolean => cause.key === 'requests_blocked' || (cause.key === 'coupons_failing' && cause.params.reason === 'blocked');

const text = (value: string | number | undefined): string | null => (typeof value === 'string' ? value : null);

/** El orden para mostrar varios sitios: primero los que no tienen datos, luego los atrasados. */
export function worstFirst<T extends { health_status?: SiteHealthStatus | null }>(sites: readonly T[]): T[] {
    const rank = (s: T) => (s.health_status?.state === 'no_data' ? 0 : s.health_status?.state === 'lagging' ? 1 : 2);
    return [...sites].sort((a, b) => rank(a) - rank(b));
}

/** Lo que se arregla mirando el plugin en el WordPress del sitio. */
const CHECK_PLUGIN: ReadonlySet<SiteHealthCause['key']> = new Set(['pending', 'never_received', 'server_late', 'server_silent']);

/** Lo que se pregunta arriba, en su propia tarjeta (`SiteAddressQuestion`). */
const ASKED: ReadonlySet<SiteHealthCause['key']> = new Set(['address_pending', 'address_instead']);

/**
 * Qué pasa con el sitio y qué hacer, en una sola caja (detalle del sitio): el estado ya lo dice la insignia de arriba. Al día no
 * sale. `asked`: la otra dirección ya se pregunta arriba, así que aquí no se repite.
 */
export function SiteHealthPanel({
    site,
    workspaceId,
    canManage = false,
    reconnectActions,
    asked = false,
}: {
    site: Site;
    workspaceId?: string;
    canManage?: boolean;
    reconnectActions?: ReactNode;
    asked?: boolean;
}) {
    const { t } = useTranslation();
    const health = site.health_status;
    const causes = (health?.causes ?? []).filter((c) => !asked || !ASKED.has(c.key));
    if (causes.length === 0) {
        return null;
    }
    return (
        <section
            aria-label={t('sites.health.title')}
            className={cn(
                'igr:mb-4 igr:overflow-hidden igr:rounded-xl igr:border',
                health?.state === 'no_data' ? 'igr:border-destructive-line igr:bg-destructive-soft' : 'igr:border-warning-line igr:bg-warning-soft',
            )}
        >
            <ul className={cn('igr:divide-y', health?.state === 'no_data' ? 'igr:divide-destructive-line' : 'igr:divide-warning-line')}>
                {causes.map((cause) => (
                    <li key={cause.key} className="igr:flex igr:items-start igr:gap-3 igr:px-4 igr:py-3.5 igr:text-support igr:sm:px-5">
                        {cause.severity === 'error' ? (
                            <CircleX className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-destructive-icon" aria-hidden />
                        ) : (
                            <AlertTriangle className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                        )}
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:font-semibold">{causeTitle(t, cause)}</p>
                            <p className="igr:mt-0.5 igr:max-w-3xl igr:text-muted-foreground">{causeAction(t, cause)}</p>
                            {cause.key === 'disconnected' ? <ReconnectSteps site={site}>{reconnectActions}</ReconnectSteps> : null}
                            {blocked(cause) ? (
                                <InlineFold label={t('allowVisits.title')} className="igr:mt-2">
                                    <AllowVisits ip={text(cause.params.ip)} firewall={text(cause.params.firewall)} use="site" className="igr:mt-2.5 igr:max-w-2xl igr:pb-1" />
                                </InlineFold>
                            ) : null}
                            <div className="igr:mt-2.5 igr:empty:hidden">
                                {CHECK_PLUGIN.has(cause.key) ? <OpenPlugin site={site} /> : null}
                                {cause.key === 'outbox_dead' && cause.params.reason === 'wordpress' ? <OpenPlugin site={site} /> : null}
                                {cause.key === 'outbox_dead' && cause.params.reason !== 'wordpress' && canManage && workspaceId ? <RetryDead workspaceId={workspaceId} site={site} /> : null}
                                {cause.key === 'plugin_outdated' ? <PluginDownloadButton size="sm" /> : null}
                                {cause.key === 'consent_unreadable' ? <SeeConsentApi /> : null}
                            </div>
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** Aviso del Inicio y de Analítica: los sitios que no están al día, con el primer motivo y el camino para resolverlo. */
export function SitesHealthNotice({
    sites,
    base,
    className,
    trackerKey = 'sites.health.zeroKpis',
}: {
    sites: readonly Site[];
    base: string;
    className?: string;
    /** El texto cuando falta el seguimiento de la web (con `host`): las visitas por defecto; la encuesta dice el suyo (R13). */
    trackerKey?: string;
}) {
    const { t } = useTranslation();
    const troubled = worstFirst(sites.filter((s) => s.status !== 'disconnected' && s.health_status && s.health_status.state !== 'ok'));
    if (troubled.length === 0) {
        return null;
    }
    const zeroKpis = troubled.find((s) => trackerMissing(s.health_status));
    return (
        <div className={cn('igr:space-y-2', className)}>
            {zeroKpis ? (
                <div
                    role="status"
                    className="igr:flex igr:flex-col igr:gap-2 igr:rounded-xl igr:border igr:border-warning-line igr:bg-warning-soft igr:px-4 igr:py-3 igr:text-support igr:sm:flex-row igr:sm:items-center"
                >
                    <AlertTriangle className="igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    <span className="igr:flex-1">{t(trackerKey, { host: zeroKpis.host })}</span>
                    <Button asChild size="sm" variant="outline">
                        <Link to={`${base}/sitios/${zeroKpis.id}`}>
                            {t('sites.health.whatToDo')}
                            <ArrowRight />
                        </Link>
                    </Button>
                </div>
            ) : null}
            {troubled
                .filter((s) => s !== zeroKpis)
                .slice(0, 2)
                .map((site) => {
                    const cause = site.health_status?.causes[0];
                    return (
                        <div
                            key={site.id}
                            role="status"
                            className="igr:flex igr:flex-col igr:gap-2 igr:rounded-xl igr:border igr:bg-card igr:px-4 igr:py-3 igr:text-support igr:sm:flex-row igr:sm:items-center"
                        >
                            <SiteHealthBadge site={site} />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:font-medium">{site.name ?? site.host}</span>
                                {cause ? <span className="igr:text-muted-foreground"> · {causeTitle(t, cause)}</span> : null}
                            </span>
                            <Button asChild size="sm" variant="outline">
                                <Link to={`${base}/sitios/${site.id}`}>
                                    {t('sites.health.whatToDo')}
                                    <ArrowRight />
                                </Link>
                            </Button>
                        </div>
                    );
                })}
        </div>
    );
}
