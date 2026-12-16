import { BookOpen, Plug, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { useIntegrations } from './api';
import { EcosystemTab } from './EcosystemTab';
import { DEFAULT_INTEGRATION_TAB, INTEGRATION_TABS, integrationTab } from './ecosystem';
import { McpTab } from './McpTab';
import { CopyLine } from './SecretReveal';
import { CreateTokenDialog, TokensTab } from './TokensTab';
import { WebhooksTab } from './WebhooksTab';

/** «API e integraciones» (M19): API pública, webhooks, servidor MCP y ecosistema Imagina. */
export function IntegrationsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const overview = useIntegrations(workspace.id);
    const [params, setParams] = useSearchParams();
    const draft = params.get('borrador');
    const requested = params.get('tab');
    // Ecosistema primero (0.34.0, A14): los productos de Imagina se conectan sin copiar claves.
    const tab = integrationTab(requested, draft);
    const [creating, setCreating] = useState<'token' | 'mcp' | null>(null);

    return (
        <>
            <PageHeader
                title={t('integrations.title')}
                description={t('integrations.description')}
                actions={
                    overview.data && (
                        <>
                            <Button variant="outline" asChild>
                                <a href={overview.data.docs_url} target="_blank" rel="noreferrer">
                                    <BookOpen className="igr:size-4" aria-hidden />
                                    {t('integrations.docs')}
                                </a>
                            </Button>
                            <Button onClick={() => setCreating('token')} disabled={!overview.data.plan.api}>
                                <Plus className="igr:size-4" aria-hidden />
                                {t('integrations.tokens.create')}
                            </Button>
                        </>
                    )
                }
            />
            {overview.isError ? (
                <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />
            ) : overview.isPending ? (
                <div aria-busy className="igr:space-y-5">
                    <Skeleton className="igr:h-28 igr:rounded-xl" />
                    <Skeleton className="igr:h-9 igr:w-96 igr:max-w-full" />
                    <div className="igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                        <Skeleton className="igr:h-56 igr:rounded-xl" />
                        <Skeleton className="igr:h-56 igr:rounded-xl" />
                        <Skeleton className="igr:h-56 igr:rounded-xl igr:max-xl:hidden" />
                    </div>
                </div>
            ) : (
                <div className="igr:space-y-5">
                    {!overview.data.plan.api && (
                        <Callout
                            tone="warning"
                            title={t('integrations.planMissing')}
                            action={
                                <Button asChild size="sm" variant="outline">
                                    <Link to={`/w/${workspace.id}/facturacion#planes`}>{t('integrationsPage.seePlans')}</Link>
                                </Button>
                            }
                        />
                    )}
                    {/* La API de un vistazo: la dirección, cuánto se usó este mes y el límite, con para qué sirve en una línea. */}
                    <Card>
                        <CardContent className="igr:grid igr:gap-5 igr:pt-5 igr:lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)] igr:lg:items-center">
                            <div className="igr:flex igr:min-w-0 igr:items-start igr:gap-3">
                                <IconTile icon={Plug} tone="indigo" />
                                <div className="igr:min-w-0 igr:flex-1 igr:space-y-1.5">
                                    <p className="igr:text-support igr:font-medium">{t('integrations.baseUrl')}</p>
                                    <CopyLine value={overview.data.base_url} label={t('integrations.copy')} />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('integrationsPage.what')}</p>
                                </div>
                            </div>
                            <div className="igr:lg:border-l igr:lg:pl-5">
                                <p className="igr:text-caption igr:text-muted-foreground">{t('integrations.requestsThisMonth')}</p>
                                <p className="igr:text-figure igr:font-semibold igr:tabular-nums">{formatNumber(overview.data.requests_this_month, workspace.locale)}</p>
                            </div>
                            <div className="igr:lg:border-l igr:lg:pl-5">
                                <p className="igr:text-caption igr:text-muted-foreground">{t('integrations.rateLimit')}</p>
                                <p className="igr:text-figure igr:font-semibold igr:tabular-nums">
                                    {t('integrations.perMinute', {
                                        n: formatNumber(overview.data.rate_limit_per_minute, workspace.locale),
                                    })}
                                </p>
                            </div>
                        </CardContent>
                    </Card>
                    <Tabs
                        value={tab}
                        onValueChange={(v) => {
                            const next = new URLSearchParams();
                            if (v !== DEFAULT_INTEGRATION_TAB) next.set('tab', v);
                            setParams(next, { replace: true });
                        }}
                    >
                        <TabsList>
                            {INTEGRATION_TABS.map((k) => (
                                <TabsTrigger key={k} value={k}>
                                    {t(`integrations.tabs.${k}`)}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                        <TabsContent value="tokens" className="igr:mt-4">
                            <TokensTab ws={workspace.id} overview={overview.data} onCreate={() => setCreating('token')} />
                        </TabsContent>
                        <TabsContent value="webhooks" className="igr:mt-4">
                            <WebhooksTab ws={workspace.id} overview={overview.data} />
                        </TabsContent>
                        <TabsContent value="mcp" className="igr:mt-4">
                            <McpTab ws={workspace.id} overview={overview.data} highlight={draft} onCreateToken={() => setCreating('mcp')} />
                        </TabsContent>
                        <TabsContent value="ecosystem" className="igr:mt-4">
                            <EcosystemTab ws={workspace.id} overview={overview.data} />
                        </TabsContent>
                    </Tabs>
                    {creating && <CreateTokenDialog key={creating} ws={workspace.id} overview={overview.data} open kind={creating} onClose={() => setCreating(null)} />}
                </div>
            )}
        </>
    );
}
