import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StoreOnly } from '@/components/StoreOnly';
import { Badge } from '@/components/ui/badge';
import { PageHeader } from '@/components/ui/misc';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useAudience } from '@/features/onsite/audience';
import { useWorkspace } from '@/hooks/useWorkspace';
import { AffiliatesTab } from './AffiliatesTab';
import { useReferrals } from './api';
import { ConversionsTab } from './ConversionsTab';
import { ProgramTab } from './ProgramTab';
import { ReferralsTab } from './ReferralsTab';
import { ReportTab } from './ReportTab';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';

const TABS = ['resumen', 'referidos', 'afiliados', 'comisiones', 'programa'] as const;
type Tab = (typeof TABS)[number];

export function ReferralsPage() {
    const { t } = useTranslation();
    const { store } = useAudience();
    if (store) return <Referrals />;
    return (
        <>
            <PageHeader title={t('referrals.title')} description={t('referrals.description')} />
            <StoreOnly />
        </>
    );
}

function Referrals() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const raw = params.get('tab');
    const tab: Tab = (TABS as readonly string[]).includes(raw ?? '') ? (raw as Tab) : 'resumen';
    const setTab = (next: string, revision?: '1' | 'anteriores') => {
        const p = new URLSearchParams(params);
        p.set('tab', next);
        // «Revisar ahora» del resumen y el aviso del programa abren la lista con su filtro puesto.
        if (revision) p.set('revision', revision);
        else p.delete('revision');
        setParams(p, { replace: true });
    };
    const pending = useReferrals(workspace.id, { status: '', review: true, page: 1 }).data?.pending_review ?? 0;

    return (
        <>
            <PageHeader title={t('referrals.title')} description={t('referrals.description')} />
            <StrategyPendingSteps screen="referrals" />
            <Tabs value={tab} onValueChange={(v) => setTab(v)}>
                <TabsList>
                    {TABS.map((key) => (
                        <TabsTrigger key={key} value={key}>
                            {t(`referrals.tabs.${key}`)}
                            {key === 'referidos' && pending > 0 ? (
                                <Badge variant="warning" className="igr:ml-1.5" aria-label={t('referrals.review.count', { count: pending })}>
                                    {pending}
                                </Badge>
                            ) : null}
                        </TabsTrigger>
                    ))}
                </TabsList>
                <TabsContent value="resumen">
                    <ReportTab onConfigure={() => setTab('programa')} onReview={() => setTab('referidos', '1')} />
                </TabsContent>
                <TabsContent value="referidos">
                    <ReferralsTab key={params.get('revision') ?? 'todos'} />
                </TabsContent>
                <TabsContent value="afiliados">
                    <AffiliatesTab />
                </TabsContent>
                <TabsContent value="comisiones">
                    <ConversionsTab />
                </TabsContent>
                <TabsContent value="programa">
                    <ProgramTab onShowHeld={(where) => setTab(where, 'anteriores')} />
                </TabsContent>
            </Tabs>
        </>
    );
}
