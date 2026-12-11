import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useWorkspace } from '@/hooks/useWorkspace';
import { hasAdChats } from './adChats';
import { AdChatsTab } from './AdChatsTab';
import { useAdChats, useDestinations } from './api';
import { AudiencesTab } from './audiences/AudiencesTab';
import { DeliveriesTab } from './DeliveriesTab';
import { DestinationsTab } from './DestinationsTab';
import { QualityTab } from './QualityTab';
import { SpendTab } from './SpendTab';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';

const TABS = ['ventas', 'destinos', 'entregas', 'calidad', 'audiencias', 'gasto'] as const;
type Tab = (typeof TABS)[number];

/*
 * Anuncios y conversiones (M06). La primera pestaña es «Chats y ventas» (0.29.0, R4): del anuncio al chat y a la venta.
 * Sin plataformas conectadas no hay pestañas vacías: el estado vacío de conectar y, si ya llegan chats de anuncios
 * (click-to-WhatsApp llega igual sin conectar nada), lo que vendieron esos chats.
 */
export function MeasurementPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const destinations = useDestinations(workspace.id);
    const adChats = useAdChats(workspace.id, 30);
    const raw = params.get('tab');
    const tab: Tab = (TABS as readonly string[]).includes(raw ?? '') ? (raw as Tab) : 'ventas';
    const setTab = (next: string) => {
        const p = new URLSearchParams(params);
        p.set('tab', next);
        setParams(p, { replace: true });
    };

    const header = (
        <>
            <PageHeader title={t('measurement.title')} description={t('measurement.description')} />
            <StrategyPendingSteps screen="measurement" />
        </>
    );

    if (destinations.isPending) {
        return (
            <>
                {header}
                <Skeleton className="igr:h-64 igr:rounded-xl" />
            </>
        );
    }
    if (destinations.isSuccess && destinations.data.destinations.length === 0) {
        return (
            <>
                {header}
                <div className="igr:space-y-6">
                    {hasAdChats(adChats.data) && <AdChatsTab withoutPlatforms />}
                    <DestinationsTab />
                </div>
            </>
        );
    }

    return (
        <>
            {header}
            <Tabs value={tab} onValueChange={setTab}>
                <TabsList>
                    {TABS.map((key) => (
                        <TabsTrigger key={key} value={key}>
                            {t(`measurement.tabs.${key}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                <TabsContent value="ventas">
                    <AdChatsTab />
                </TabsContent>
                <TabsContent value="destinos">
                    <DestinationsTab />
                </TabsContent>
                <TabsContent value="entregas">
                    <DeliveriesTab />
                </TabsContent>
                <TabsContent value="calidad">
                    <QualityTab />
                </TabsContent>
                <TabsContent value="audiencias">
                    <AudiencesTab />
                </TabsContent>
                <TabsContent value="gasto">
                    <SpendTab />
                </TabsContent>
            </Tabs>
        </>
    );
}
