import { ArrowRight, CircleAlert, CircleCheck, ListChecks, RefreshCw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Skeleton } from '@/components/ui/skeleton';
import { SettingsGuide } from '@/features/guides/SettingsGuide';
import { linkedinGuideSection } from '@/features/guides/model';
import type { Destination } from '@/features/measurement/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type Connection, type ProviderInfo, useStartConnection } from './api';
import { linkedinProducts } from './hub';
import { ProviderConnection, ProviderUnavailable } from './ProviderParts';
import { Allows, DestinationProblems, SheetSection } from './Sheets';

/**
 * La tarjeta de LinkedIn (0.66.0): conectar con un clic, qué productos de la app quedaron (Lead Sync, Conversions API y
 * Community Management) en palabras, la cuenta publicitaria y la página elegidas, a dónde llevan (leads de anuncios y
 * Medición; desde la 0.66.0 también Comentarios) y, para quien administra la plataforma, la guía corta para crear la app de LinkedIn con la dirección de vuelta
 * y la del webhook para copiar.
 */
export function LinkedInSheet({
    info,
    destination,
    canSeeDestinations,
    onPick,
}: {
    info: ProviderInfo | undefined;
    destination: Destination | undefined;
    canSeeDestinations: boolean;
    onPick: (c: Connection) => void;
}) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const canSeeLeadAds = useCan('viewDashboards');
    const start = useStartConnection(workspace.id);
    const connection = info?.connections[0] ?? null;
    const data = connection?.linkedin ?? null;
    const products = linkedinProducts(connection);
    const account = data?.ad_accounts.find((a) => a.urn === data.ad_account) ?? null;
    const page = data?.pages.find((p) => p.urn === data.page) ?? null;
    const missing = products.filter((p) => !p.granted);
    const leads = products.find((p) => p.use === 'leads')?.granted === true;
    const comments = products.find((p) => p.use === 'comments')?.granted === true && data?.page !== null && data?.page !== undefined;
    const canSeeComments = useCan('useInbox');

    return (
        <>
            <SheetSection title={t('connections.hub.sheet.allows')}>
                <Allows card="linkedin" />
                {/* Meta, Google y TikTok sí traen el gasto (0.81.0): que nadie lo espere al conectar esta. */}
                <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.noSpend')}</p>
            </SheetSection>
            <SheetSection title={t('connections.hub.sheet.ads.account')}>
                {info && !info.configured && connection === null ? (
                    <ProviderUnavailable info={info} />
                ) : info ? (
                    <ProviderConnection info={{ ...info, key: 'linkedin' }} onPick={onPick} connectLabel={t('connections.hub.sheet.linkedin.connect')} />
                ) : (
                    <Skeleton className="igr:h-16" />
                )}
            </SheetSection>
            {connection ? (
                <SheetSection title={t('connections.hub.sheet.linkedin.products')}>
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {products.map((p) => (
                            <li key={p.use} className="igr:flex igr:items-start igr:gap-2.5 igr:px-3 igr:py-2.5">
                                {p.granted ? (
                                    <CircleCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                                ) : (
                                    <CircleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                                )}
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-support igr:font-medium">
                                        {t(`connections.hub.sheet.linkedin.use.${p.use}.title`)}
                                        <span className="igr:font-mono igr:text-caption igr:font-normal igr:text-muted-foreground">{t(`connections.hub.sheet.linkedin.use.${p.use}.product`)}</span>
                                    </p>
                                    <p className="igr:text-caption igr:text-muted-foreground">
                                        {p.granted ? t(`connections.hub.sheet.linkedin.use.${p.use}.on`) : t(`connections.hub.sheet.linkedin.use.${p.use}.off`)}
                                    </p>
                                </div>
                                <Badge variant={p.granted ? 'success' : 'warning'} className="igr:shrink-0">
                                    {p.granted ? t('connections.hub.sheet.linkedin.granted') : t('connections.hub.sheet.linkedin.missing')}
                                </Badge>
                            </li>
                        ))}
                    </ul>
                    {missing.length > 0 ? (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                            <p className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:text-caption igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.missingHelp')}</p>
                            {canManage && connection.status === 'active' ? (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    loading={start.isPending}
                                    onClick={() =>
                                        start.mutate({ provider: 'linkedin', returnTo: 'conexiones' }, { onError: (e) => toast.error(t('connections.toast.startError'), isApiError(e) ? e.message : undefined) })
                                    }
                                >
                                    <RefreshCw aria-hidden />
                                    {t('connections.hub.sheet.linkedin.reconnect')}
                                </Button>
                            ) : null}
                        </div>
                    ) : null}
                </SheetSection>
            ) : null}
            {connection ? (
                <SheetSection
                    title={t('connections.hub.sheet.linkedin.chosen')}
                    action={
                        canManage && connection.status === 'active' ? (
                            <Button size="sm" variant="outline" onClick={() => onPick(connection)}>
                                <ListChecks aria-hidden />
                                {t('connections.hub.sheet.linkedin.change')}
                            </Button>
                        ) : undefined
                    }
                >
                    <dl className="igr:grid igr:gap-3 igr:text-support igr:sm:grid-cols-2">
                        <div className="igr:min-w-0 igr:rounded-lg igr:border igr:p-3">
                            <dt className="igr:text-caption igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.account')}</dt>
                            <dd className="igr:truncate igr:font-medium" title={account?.name}>
                                {account?.name ?? <span className="igr:text-warning">{t('connections.hub.sheet.linkedin.none')}</span>}
                            </dd>
                            <dd className="igr:text-caption igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.accountFor')}</dd>
                        </div>
                        <div className="igr:min-w-0 igr:rounded-lg igr:border igr:p-3">
                            <dt className="igr:text-caption igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.page')}</dt>
                            <dd className="igr:truncate igr:font-medium" title={page?.name}>
                                {page?.name ?? <span className="igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.none')}</span>}
                            </dd>
                            <dd className="igr:text-caption igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.pageFor')}</dd>
                        </div>
                    </dl>
                    {data?.assets_error ? <Callout tone="warning">{data.assets_error}</Callout> : null}
                    {data?.reconnect_by ? (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('connections.hub.sheet.linkedin.reconnectBy', { date: formatDate(data.reconnect_by, workspace.locale, workspace.timezone) })}</p>
                    ) : null}
                </SheetSection>
            ) : null}
            {connection && (leads || destination || canSeeDestinations || (comments && canSeeComments)) ? (
                <SheetSection title={t('connections.hub.sheet.linkedin.where')}>
                    {destination ? (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support">
                            <Badge variant={destination.status === 'active' && !destination.last_error ? 'success' : 'warning'}>
                                {destination.status === 'active' ? t('connections.hub.sheet.ads.active') : t('connections.hub.sheet.ads.paused')}
                            </Badge>
                            <span className="igr:text-muted-foreground">
                                {destination.last_delivered_at
                                    ? t('connections.hub.sheet.ads.lastSent', { when: formatRelative(destination.last_delivered_at, workspace.locale) })
                                    : t('connections.hub.sheet.ads.notYet')}
                            </span>
                        </div>
                    ) : null}
                    {destination ? <DestinationProblems destination={destination} /> : null}
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {leads && canSeeLeadAds ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/leads-de-anuncios`}>
                                    {t('connections.hub.sheet.linkedin.goLeads')}
                                    <ArrowRight aria-hidden />
                                </Link>
                            </Button>
                        ) : null}
                        {comments && canSeeComments ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/comentarios?red=linkedin`}>
                                    {t('connections.hub.sheet.linkedin.goComments')}
                                    <ArrowRight aria-hidden />
                                </Link>
                            </Button>
                        ) : null}
                        {canSeeDestinations ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/medicion`}>
                                    {t('connections.hub.sheet.linkedin.goRules')}
                                    <ArrowRight aria-hidden />
                                </Link>
                            </Button>
                        ) : null}
                    </div>
                </SheetSection>
            ) : null}
            {me.user.is_platform_admin && info ? (
                <SheetSection title={t('connections.hub.sheet.linkedin.appTitle')}>
                    <SettingsGuide section={linkedinGuideSection(info)} />
                </SheetSection>
            ) : null}
        </>
    );
}
