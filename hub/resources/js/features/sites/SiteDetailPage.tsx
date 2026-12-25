import { ArrowLeft, ExternalLink } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { useSite } from '@/api/queries';
import type { SiteDetail } from '@/api/types';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { DescriptionList, EmptyState, ErrorState } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { TOUCH_LINE } from '@/components/ui/touch';
import { LinePage } from '@/features/any-web/LinePage';
import { ProductsCard } from '@/features/product-feed/ProductsCard';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { OrderSettingsCard } from './OrderSettingsCard';
import { ReconciliationCard } from './ReconciliationTable';
import { RemoveSiteButton } from './RemoveSite';
import { SiteActions } from './SiteActions';
import { SiteAddressQuestion, SiteMovedCard } from './SiteAddresses';
import { BackfillBadge, BackfillProgress } from './SiteBits';
import { SiteHealthBadge, SiteHealthPanel } from './SiteHealth';
import { SiteMark } from './SiteMark';
import { SiteOverview } from './SiteOverview';

export function SiteDetailPage() {
    const { t } = useTranslation();
    const { siteId = '' } = useParams();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageSites');
    const navigate = useNavigate();
    const toConnections = () => void navigate(`/w/${workspace.id}/sitios`);
    const query = useSite(workspace.id, siteId);
    const locale = workspace.locale;

    if (blockedByError(query)) {
        // Una dirección con un sitio que no existe (o de otro negocio): lo dice en palabras y lleva a Conexiones.
        if (isApiError(query.error) && query.error.status === 404) {
            return (
                <EmptyState
                    illustration="search"
                    title={t('sites.notFound.title')}
                    description={t('sites.notFound.body')}
                    action={
                        <Button asChild>
                            <Link to={`/w/${workspace.id}/conexiones`}>
                                <ArrowLeft />
                                {t('sites.notFound.back')}
                            </Link>
                        </Button>
                    }
                />
            );
        }
        return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    }
    if (query.isPending) {
        return (
            <div className="igr:space-y-4">
                <Skeleton className="igr:h-8 igr:w-64" />
                <Skeleton className="igr:h-24 igr:rounded-xl" />
                <Skeleton className="igr:h-64 igr:rounded-xl" />
            </div>
        );
    }

    const { site, reconciliation, rejections, events_24h: events } = query.data;
    // Con la línea de código (0.95.0) es otra página: no hay plugin, importación ni claves de las que hablar.
    if (site.web) {
        return (
            <>
                <StaleLine query={query} />
                <LinePage site={site} web={site.web} canManage={canManage} onRemoved={toConnections} />
            </>
        );
    }
    const tz = site.timezone ?? workspace.timezone;
    const hasStore = site.platform === 'woocommerce';
    const importing = site.backfill?.status === 'running' || site.backfill?.status === 'queued';
    const facts = [
        { label: t('sites.fields.versions'), value: versions(site) },
        { label: t('sites.fields.restUrl'), value: site.rest_url ?? '—' },
        { label: t('sites.fields.lastSeen'), value: formatRelative(site.last_seen_at, locale) },
        { label: t('sites.fields.secretRotated'), value: formatDateTime(site.secret_rotated_at, locale, tz) },
        { label: t('sites.fields.timezone'), value: tz },
        ...(hasStore ? [{ label: t('sites.fields.currency'), value: site.currency ?? workspace.currency }] : []),
        ...(site.health.last_error ? [{ label: t('sites.fields.lastError'), value: site.health.last_error }] : []),
    ];
    const capabilities = Object.entries(site.capabilities).filter(([, v]) => v === true || (Array.isArray(v) && v.length > 0) || (typeof v === 'string' && v !== ''));

    return (
        <>
            <StaleLine query={query} />
            <PageHeader
                title={
                    <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2.5">
                        <SiteMark site={site} />
                        <span className="igr:min-w-0">{site.name ?? site.host}</span>
                    </span>
                }
                meta={<SiteHealthBadge site={site} />}
                description={
                    <a href={site.url} target="_blank" rel="noreferrer" className={cn('igr:inline-flex igr:items-center igr:gap-1 igr:hover:text-foreground', TOUCH_LINE)}>
                        {site.host}
                        <ExternalLink className="igr:size-3.5" aria-hidden />
                    </a>
                }
                actions={<SiteActions workspaceId={workspace.id} site={site} canManage={canManage} onRemoved={toConnections} />}
            />

            <SiteMovedCard workspaceId={workspace.id} site={site} canManage={canManage} locale={locale} />
            <SiteAddressQuestion workspaceId={workspace.id} site={site} canManage={canManage} locale={locale} />
            <SiteHealthPanel
                site={site}
                workspaceId={workspace.id}
                canManage={canManage}
                asked={(site.addresses ?? []).some((a) => a.status === 'pending')}
                reconnectActions={canManage ? <RemoveSiteButton workspaceId={workspace.id} site={site} onRemoved={toConnections} locale={locale} /> : null}
            />

            {/* Mientras se importa, eso es lo que se viene a mirar. */}
            <Tabs defaultValue={importing ? 'import' : 'summary'}>
                <TabsList>
                    <TabsTrigger value="summary">{t('sites.tabs.summary')}</TabsTrigger>
                    <TabsTrigger value="import">{t('sites.tabs.import')}</TabsTrigger>
                    {hasStore ? <TabsTrigger value="orders">{t('sites.tabs.orders')}</TabsTrigger> : null}
                    <TabsTrigger value="technical">{t('sites.tabs.technical')}</TabsTrigger>
                </TabsList>

                <TabsContent value="summary" className="igr:space-y-4">
                    <SiteOverview workspaceId={workspace.id} site={site} events={events} rejections={rejections} canManage={canManage} locale={locale} timezone={tz} />
                    {/* Los productos de una web sin WooCommerce salen de su archivo (0.95.0). */}
                    <ProductsCard site={site} />
                </TabsContent>

                <TabsContent value="import" className="igr:space-y-4">
                    <Card>
                        <CardHeading
                            title={t('sites.backfill.title')}
                            description={
                                site.backfill?.from
                                    ? `${t('sites.backfill.since', { date: formatDate(site.backfill.from, locale, tz) })}${site.backfill.finished_at ? ` · ${t('sites.backfill.finished', { when: formatDateTime(site.backfill.finished_at, locale, tz) })}` : ''}`
                                    : t(hasStore ? 'sites.backfill.description' : 'sites.backfill.descriptionSite')
                            }
                            action={<BackfillBadge backfill={site.backfill} />}
                        />
                        <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                            {site.backfill && Object.keys(site.backfill.entities).length > 0 ? (
                                <BackfillProgress backfill={site.backfill} locale={locale} />
                            ) : (
                                <p className="igr:text-support igr:text-muted-foreground">{t('sites.backfill.waiting')}</p>
                            )}
                            {site.backfill?.error ? <Callout tone="danger">{site.backfill.error}</Callout> : null}
                        </div>
                    </Card>
                    {hasStore && reconciliation ? <ReconciliationCard reconciliation={reconciliation} currency={site.currency ?? workspace.currency} locale={locale} timezone={tz} /> : null}
                </TabsContent>

                {hasStore ? (
                    <TabsContent value="orders">
                        <OrderSettingsCard workspaceId={workspace.id} siteId={site.id} canManage={canManage} />
                    </TabsContent>
                ) : null}

                <TabsContent value="technical">
                    <Card>
                        <div className="igr:grid igr:gap-4 igr:p-4 igr:sm:grid-cols-2 igr:sm:p-5">
                            <CopyField label={t('sites.fields.siteId')} value={site.id} mono />
                            <CopyField label={t('sites.fields.publicKey')} value={site.public_key} mono />
                        </div>
                        <div className="igr:space-y-4 igr:border-t igr:p-4 igr:sm:p-5">
                            <DescriptionList items={facts} />
                            {capabilities.length > 0 ? (
                                <div>
                                    <p className="igr:mb-2 igr:text-support igr:text-muted-foreground">{t('sites.fields.capabilities')}</p>
                                    <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                        {capabilities.map(([k, v]) => (
                                            <Badge key={k} variant="secondary" className="igr:max-w-full igr:whitespace-normal">
                                                {t(`sites.capabilities.${k}`, { defaultValue: k })}
                                                {Array.isArray(v) ? `: ${v.join(', ')}` : typeof v === 'string' ? `: ${v}` : ''}
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                            ) : null}
                        </div>
                    </Card>
                </TabsContent>
            </Tabs>
        </>
    );
}

/** «Plugin 0.1.30 · WordPress 6.8 · PHP 8.3»: lo que se le dice a soporte. */
function versions(site: SiteDetail): string {
    const known = [
        site.plugin_version && `Plugin ${site.plugin_version}`,
        site.wp_version && `WordPress ${site.wp_version}`,
        site.wc_version && `WooCommerce ${site.wc_version}`,
        site.php_version && `PHP ${site.php_version}`,
    ];
    return known.filter(Boolean).join(' · ') || '—';
}
