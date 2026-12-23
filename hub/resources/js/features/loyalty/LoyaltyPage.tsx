import { Pause, Play } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { StoreOnly } from '@/components/StoreOnly';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useAudience } from '@/features/onsite/audience';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useLoyalty, useLoyaltyMutations } from './api';
import { ExplainerTab } from './ExplainerTab';
import { MembersTab } from './MembersTab';
import { OverviewTab } from './OverviewTab';
import { toProgramDraft, toProgramPayload } from './program';
import { RewardsTab } from './RewardsTab';
import { RulesTab } from './RulesTab';
import { SetupWizard } from './SetupWizard';
import { StorefrontTab } from './StorefrontTab';
import { TiersTab } from './TiersTab';
import type { LoyaltyOverview, ProgramStatus } from './types';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { blockedByError } from '@/lib/staleQuery';

const TABS = ['resumen', 'reglas', 'niveles', 'recompensas', 'miembros', 'pagina', 'tienda'] as const;
type Tab = (typeof TABS)[number];

/** Fidelización (modulos.md M13): puntos, niveles VIP, recompensas y saldo a favor. */
export function LoyaltyPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const loyalty = useLoyalty(workspace.id);
    const { store } = useAudience();

    if (blockedByError(loyalty)) {
        return (
            <>
                <PageHeader title={t('loyalty.title')} description={t('loyalty.description')} />
                <ErrorState error={loyalty.error} onRetry={() => void loyalty.refetch()} />
            </>
        );
    }
    if (loyalty.isPending) {
        return (
            <>
                <PageHeader title={t('loyalty.title')} description={t('loyalty.description')} />
                <Skeleton className="igr:mb-5 igr:h-10 igr:w-full igr:max-w-xl" />
                <StatGrid className="igr:lg:grid-cols-3 igr:xl:grid-cols-5">
                    {[0, 1, 2, 3, 4].map((i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </StatGrid>
            </>
        );
    }
    if (loyalty.data.program.id === null) {
        // Sin tienda no hay compras que den puntos; con un programa ya creado, se sigue viendo.
        if (!store) {
            return (
                <>
                    <PageHeader title={t('loyalty.title')} description={t('loyalty.description')} />
                    <StoreOnly />
                </>
            );
        }
        return (
            <>
                <PageHeader title={t('loyalty.title')} description={t('loyalty.intro.body')} />
                <SetupWizard data={loyalty.data} />
            </>
        );
    }
    return (
        <>
            <StaleLine query={loyalty} />
            <Program data={loyalty.data} />
        </>
    );
}

function Program({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const canSeeMembers = useCan('viewAllContacts');
    const { saveProgram } = useLoyaltyMutations(workspace.id);
    const [params, setParams] = useSearchParams();
    const raw = params.get('tab');
    const tabs = TABS.filter((k) => k !== 'miembros' || canSeeMembers);
    const tab: Tab = (tabs as readonly string[]).includes(raw ?? '') ? (raw as Tab) : 'resumen';
    const setTab = (next: string) => {
        const p = new URLSearchParams(params);
        if (next === 'resumen') p.delete('tab');
        else p.set('tab', next);
        setParams(p, { replace: true });
    };
    const status = data.program.status;
    const toggle = (next: ProgramStatus) =>
        saveProgram.mutate(toProgramPayload(toProgramDraft(data.program), next), {
            onSuccess: () => toast.success(t(next === 'active' ? 'loyalty.status.activated' : 'loyalty.status.pausedToast')),
            onError: (error) => toast.error(errorMessage(error, t)),
        });

    return (
        <>
            <PageHeader
                title={t('loyalty.title')}
                meta={<Badge variant={status === 'active' ? 'success' : status === 'paused' ? 'warning' : 'outline'}>{t(`loyalty.status.${status}`)}</Badge>}
                description={t('loyalty.programOf', { name: data.program.currency_name })}
                actions={
                    canManage ? (
                        status === 'active' ? (
                            <Button variant="outline" onClick={() => toggle('paused')} loading={saveProgram.isPending}>
                                <Pause />
                                {t('loyalty.status.pause')}
                            </Button>
                        ) : (
                            <Button onClick={() => toggle('active')} loading={saveProgram.isPending}>
                                <Play />
                                {t('loyalty.status.activate')}
                            </Button>
                        )
                    ) : null
                }
            />
            <StrategyPendingSteps screen="loyalty" />
            {status !== 'active' ? (
                <Callout tone={status === 'paused' ? 'warning' : 'brand'} className="igr:mb-5">
                    {t(`loyalty.status.${status}Help`)}
                </Callout>
            ) : null}
            <Tabs value={tab} onValueChange={setTab}>
                <TabsList>
                    {tabs.map((key) => (
                        <TabsTrigger key={key} value={key}>
                            {t(`loyalty.tabs.${key}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                <TabsContent value="resumen">
                    <OverviewTab data={data} onTab={setTab} />
                </TabsContent>
                <TabsContent value="reglas">
                    <RulesTab key={data.program.id ?? 'new'} data={data} />
                </TabsContent>
                <TabsContent value="niveles">
                    <TiersTab key={data.tiers.map((x) => x.id).join()} data={data} />
                </TabsContent>
                <TabsContent value="recompensas">
                    <RewardsTab data={data} />
                </TabsContent>
                {canSeeMembers ? (
                    <TabsContent value="miembros">
                        <MembersTab data={data} />
                    </TabsContent>
                ) : null}
                <TabsContent value="pagina">
                    <ExplainerTab data={data} />
                </TabsContent>
                <TabsContent value="tienda">
                    <StorefrontTab data={data} />
                </TabsContent>
            </Tabs>
        </>
    );
}
