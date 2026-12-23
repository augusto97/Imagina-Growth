import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useIntegrations } from './api';
import { EcosystemTab } from './EcosystemTab';
import { DEFAULT_INTEGRATION_TAB, INTEGRATION_TABS, integrationTab } from './ecosystem';
import { McpTab } from './McpTab';
import { CreateTokenDialog, TokensTab } from './TokensTab';
import { WebhooksTab } from './WebhooksTab';

/**
 * «API e integraciones» (M19): los productos de Imagina, Claude, los webhooks y la API. Cada pestaña trae lo suyo (0.84.0): la
 * dirección de la API, sus peticiones, la documentación y «Crear token» solo le sirven a quien programa y viven en «Tokens».
 */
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
            <PageHeader title={t('integrations.title')} description={t('integrations.description')} />
            <StaleLine query={overview} />
            {blockedByError(overview) ? (
                <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />
            ) : overview.isPending ? (
                <div aria-busy className="igr:space-y-5">
                    <Skeleton className="igr:h-9 igr:w-96 igr:max-w-full" />
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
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
                        <TabsContent value="ecosystem">
                            <EcosystemTab ws={workspace.id} overview={overview.data} />
                        </TabsContent>
                        <TabsContent value="mcp">
                            <McpTab ws={workspace.id} overview={overview.data} highlight={draft} onCreateToken={() => setCreating('mcp')} />
                        </TabsContent>
                        <TabsContent value="webhooks">
                            <WebhooksTab ws={workspace.id} overview={overview.data} />
                        </TabsContent>
                        <TabsContent value="tokens">
                            <TokensTab ws={workspace.id} overview={overview.data} onCreate={() => setCreating('token')} />
                        </TabsContent>
                    </Tabs>
                    {creating && <CreateTokenDialog key={creating} ws={workspace.id} overview={overview.data} open kind={creating} onClose={() => setCreating(null)} />}
                </div>
            )}
        </>
    );
}
