import { ShieldAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { AiUsageTab } from './AiUsageTab';
import { type PlatformOverview, usePlatformMail, usePlatformOverview } from './api';
import { BackupsTab } from './BackupsTab';
import { BusinessSummary } from './BusinessSummary';
import { ClientsTab } from './ClientsTab';
import { CollectionsTab } from './CollectionsTab';
import { DoctorTab } from './DoctorTab';
import { FxTab } from './FxTab';
import { HealthTab } from './HealthTab';
import { InvoicesTab } from './InvoiceList';
import { PlansTab } from './PlansTab';
import { PlatformBrandTab } from './PlatformBrandTab';
import { RequestsTab } from './RequestsTab';
import { SettingsTab } from './SettingsTab';
import { OpenSupportEntries } from './SupportEntries';
import { PLATFORM_GROUPS, type PlatformTab, platformTab } from './tabs';
import { UpdatesTab } from './UpdatesTab';

export function PlatformPage() {
    const { t } = useTranslation();
    const { me } = useWorkspace();
    const isAdmin = me.user.is_platform_admin;
    const overview = usePlatformOverview(isAdmin);
    // La pestaña va en la dirección (?pestana=ajustes&seccion=mail) para que Instalación y Conexiones lleven directo.
    const [params, setParams] = useSearchParams();
    const { tab, group } = platformTab(params.get('pestana'));
    const setTab = (next: string) => {
        const p = new URLSearchParams(params);
        if (next === 'accounts') p.delete('pestana');
        else p.set('pestana', next);
        if (next !== 'ajustes') p.delete('seccion');
        if (next !== 'accounts') p.delete('ver');
        setParams(p, { replace: true });
    };

    if (!isAdmin) {
        return <EmptyState icon={ShieldAlert} title={t('platform.forbidden')} description={t('platform.forbiddenHelp')} />;
    }

    return (
        <div>
            <PageHeader title={t('platform.title')} />
            <MailBanner />
            {/* 0.81.0: cuatro grupos arriba y, debajo, las pestañas del grupo; en el celular caben sin desplazarse. */}
            <Tabs value={group.key} onValueChange={(next) => setTab(PLATFORM_GROUPS.find((g) => g.key === next)?.tabs[0]?.key ?? 'accounts')}>
                <TabsList aria-label={t('platform.tabs.groupsLabel')} className="igr:mb-2 igr:w-fit igr:max-w-full igr:gap-0.5 igr:rounded-lg igr:bg-muted igr:p-0.5 igr:shadow-none">
                    {PLATFORM_GROUPS.map((g) => (
                        <TabsTrigger key={g.key} value={g.key} className="igr:mb-0 igr:rounded-md igr:border-b-0 igr:py-1.5 igr:data-[state=active]:bg-card igr:data-[state=active]:shadow-xs">
                            {t(`platform.tabs.groups.${g.key}`)}
                            {/* Lo pendiente de un grupo cerrado se ve desde fuera. */}
                            {g.key !== group.key ? g.tabs.map((x) => <TabMark key={x.key} tab={x.key} data={overview.data} />) : null}
                        </TabsTrigger>
                    ))}
                </TabsList>
                <TabsContent value={group.key} className="igr:pt-0">
                    <Tabs value={tab} onValueChange={setTab}>
                        <TabsList aria-label={t(`platform.tabs.groups.${group.key}`)}>
                            {group.tabs.map((x) => (
                                <TabsTrigger key={x.key} value={x.key}>
                                    {t(`platform.tabs.${x.label}`)}
                                    <TabMark tab={x.key} data={overview.data} />
                                </TabsTrigger>
                            ))}
                        </TabsList>
                        <TabsContent value="plans">
                            <PlansTab />
                        </TabsContent>
                        <TabsContent value="health">
                            <HealthTab />
                        </TabsContent>
                        <TabsContent value="ia">
                            {/* 0.71.0: lo que se le paga al proveedor de IA y lo de cada cliente. */}
                            <AiUsageTab />
                        </TabsContent>
                        <TabsContent value="invoices">
                            <InvoicesTab />
                        </TabsContent>
                        <TabsContent value="cobros">
                            <CollectionsTab />
                        </TabsContent>
                        <TabsContent value="doctor">
                            <DoctorTab />
                        </TabsContent>
                        <TabsContent value="ajustes">
                            <SettingsTab />
                        </TabsContent>
                        <TabsContent value="marca">
                            <PlatformBrandTab />
                        </TabsContent>
                        <TabsContent value="updates">
                            <UpdatesTab />
                        </TabsContent>
                        <TabsContent value="backups">
                            <BackupsTab />
                        </TabsContent>
                        <TabsContent value="fx">
                            <FxTab />
                        </TabsContent>
                        <StaleLine query={overview} />
                        {tab !== 'accounts' && tab !== 'requests' ? null : blockedByError(overview) ? (
                            <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />
                        ) : overview.isPending ? (
                            <Skeleton className="igr:mt-5 igr:h-64" />
                        ) : (
                            <>
                                <TabsContent value="accounts" className="igr:space-y-6">
                                    {/* 0.44.0: las entradas de soporte abiertas, para volver a una o salir. */}
                                    <OpenSupportEntries />
                                    {overview.data.accounts.length > 0 ? <BusinessSummary /> : null}
                                    <ClientsTab data={overview.data} />
                                </TabsContent>
                                <TabsContent value="requests">
                                    <RequestsTab data={overview.data} />
                                </TabsContent>
                            </>
                        )}
                    </Tabs>
                </TabsContent>
            </Tabs>
        </div>
    );
}

/** Lo que una pestaña tiene pendiente: el problema de la instalación o cuántos pedidos de plan esperan. */
function TabMark({ tab, data }: { tab: PlatformTab; data: PlatformOverview | undefined }) {
    if (tab === 'doctor') return <AlertsDot alerts={data?.alerts} />;
    if (tab !== 'requests' || !data || data.plan_requests.length === 0) return null;
    return (
        <>
            {' '}
            <Badge className="igr:ml-1.5">{data.plan_requests.length}</Badge>
        </>
    );
}

/** El punto rojo de «Instalación» (0.77.0): algo del servidor tiene un problema (`PlatformAlerts`). */
export function AlertsDot({ alerts }: { alerts: PlatformOverview['alerts'] }) {
    if (!alerts || alerts.length === 0) return null;
    const label = alerts.map((a) => a.title).join('. ');
    return (
        <span className="igr:ml-1.5 igr:inline-flex igr:items-center" title={label}>
            <span className="igr:size-2 igr:rounded-full igr:bg-destructive-icon" aria-hidden />
            <span className="igr:sr-only">{label}</span>
        </span>
    );
}

/** Mientras el correo de la plataforma no salga, no llegan invitaciones ni recuperaciones: queda a la vista y lleva a Ajustes → Correo. */
function MailBanner() {
    const { t } = useTranslation();
    const mail = usePlatformMail();
    const [params, setParams] = useSearchParams();
    if (!mail.data || mail.data.configured) return null;
    const here = params.get('pestana') === 'ajustes' && params.get('seccion') === 'mail';
    const configure = () => {
        const p = new URLSearchParams(params);
        p.set('pestana', 'ajustes');
        p.set('seccion', 'mail');
        setParams(p, { replace: true });
    };
    return (
        <Callout
            tone="warning"
            title={t('platform.mail.offTitle')}
            className="igr:mb-4"
            action={
                here ? undefined : (
                    <Button size="sm" variant="outline" onClick={configure}>
                        {t('platform.mail.configure')}
                    </Button>
                )
            }
        >
            {t('platform.mail.offBody')}
        </Callout>
    );
}
