import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useWorkspace } from '@/hooks/useWorkspace';
import { hasAdChats } from './adChats';
import { measurementTab, visibleMeasurementTabs } from './logic';
import { broughtByAds, hasAdVisits } from './adVisits';
import { useAdVisits } from './adVisitsApi';
import { AdResultsTab } from './AdVisitsTab';
import { useAdChats, useDestinations } from './api';
import { AudiencesTab } from './audiences/AudiencesTab';
import { DeliveriesTab } from './DeliveriesTab';
import { DestinationsTab } from './DestinationsTab';
import { QualityTab } from './QualityTab';
import { SpendTab } from './SpendTab';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';

/*
 * Anuncios y conversiones (M06). La primera pestaña es «Chats y ventas» (0.29.0, R4): del anuncio al chat y a la venta.
 * Sin plataformas conectadas no hay pestañas vacías: el estado vacío de conectar y, si ya llegan chats de anuncios
 * (click-to-WhatsApp llega igual sin conectar nada), lo que vendieron esos chats. Con plataformas, solo las pestañas que
 * tienen algo que mostrar (0.33.0, R13: `visibleMeasurementTabs`).
 *
 * En un negocio con agenda (0.94.0) esa primera pestaña es «Del anuncio a la venta»: suma las citas y las personas que llegaron.
 */
export function MeasurementPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const destinations = useDestinations(workspace.id);
    const adChats = useAdChats(workspace.id, 30, workspace.timezone);
    const visits = useAdVisits(workspace.id, 30, workspace.timezone);
    const tabs = visibleMeasurementTabs(destinations.data?.destinations ?? [], adChats.data?.totals.chats, visits.isPending || hasAdVisits(visits.data));
    const tab = measurementTab(params.get('tab'), tabs);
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
                    {(hasAdChats(adChats.data) || broughtByAds(visits.data)) && <AdResultsTab withoutPlatforms />}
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
                    {tabs.map((key) => (
                        <TabsTrigger key={key} value={key}>
                            {key === 'ventas' && visits.data?.enabled ? t('adVisits.tab') : t(`measurement.tabs.${key}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                {tabs.includes('ventas') ? (
                    <TabsContent value="ventas">
                        <AdResultsTab />
                    </TabsContent>
                ) : null}
                <TabsContent value="destinos">
                    <DestinationsTab />
                </TabsContent>
                {tabs.includes('entregas') ? (
                    <TabsContent value="entregas">
                        <DeliveriesTab />
                    </TabsContent>
                ) : null}
                {tabs.includes('calidad') ? (
                    <TabsContent value="calidad">
                        <QualityTab />
                    </TabsContent>
                ) : null}
                <TabsContent value="audiencias">
                    <AudiencesTab />
                </TabsContent>
                {tabs.includes('gasto') ? (
                    <TabsContent value="gasto">
                        <SpendTab />
                    </TabsContent>
                ) : null}
            </Tabs>
        </>
    );
}
