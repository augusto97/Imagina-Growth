import { useTranslation } from 'react-i18next';
import { Navigate, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { PageHeader } from '@/components/ui/misc';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useAgencyTeam } from './api';
import { BrandTab } from './BrandTab';
import { ClientsTab } from './ClientsTab';
import { KitsTab } from './KitsTab';
import { ReportsTab } from './ReportsTab';
import { reviewCount } from './team';
import { TeamTab } from './TeamTab';
import { TemplatesTab } from './TemplatesTab';

const TABS = ['clientes', 'kits', 'plantillas', 'reportes', 'marca', 'equipo'] as const;
type Tab = (typeof TABS)[number];
const LABEL: Record<Tab, string> = { clientes: 'clients', kits: 'kits', plantillas: 'templates', reportes: 'reports', marca: 'brand', equipo: 'team' };

/* Panel de agencia (M22): clientes, kits y estrategias (0.31.0), plantillas maestras, reportes mensuales, marca blanca y quién entra (0.87.0). */
export function AgencyPage() {
    return useCan('viewAgency') ? <AgencyTabs /> : <Navigate to=".." replace />;
}

function AgencyTabs() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const raw = params.get('tab');
    const tab: Tab = TABS.includes(raw as Tab) ? (raw as Tab) : 'clientes';
    // Quién salió de un equipo y todavía entra a los clientes (0.87.0): se ve sin abrir la pestaña.
    const review = reviewCount(useAgencyTeam(workspace.id).data?.accounts);
    return (
        <div>
            <PageHeader title={t('agency.title')} description={t('agency.description')} />
            <Tabs value={tab} onValueChange={(v) => setParams(v === 'clientes' ? {} : { tab: v }, { replace: true })}>
                <TabsList>
                    {TABS.map((k) => (
                        <TabsTrigger key={k} value={k}>
                            {t(`agency.tabs.${LABEL[k]}`)}
                            {k === 'equipo' && review > 0 ? (
                                <Badge variant="warning" className="igr:ml-1.5 igr:tabular-nums">
                                    <span aria-hidden>{review}</span>
                                    <span className="igr:sr-only">: {t('agency.team.toReview', { count: review })}</span>
                                </Badge>
                            ) : null}
                        </TabsTrigger>
                    ))}
                </TabsList>
                <TabsContent value="clientes">
                    <ClientsTab />
                </TabsContent>
                <TabsContent value="kits">
                    <KitsTab />
                </TabsContent>
                <TabsContent value="plantillas">
                    <TemplatesTab />
                </TabsContent>
                <TabsContent value="reportes">
                    <ReportsTab />
                </TabsContent>
                <TabsContent value="marca">
                    <BrandTab />
                </TabsContent>
                <TabsContent value="equipo">
                    <TeamTab />
                </TabsContent>
            </Tabs>
        </div>
    );
}
