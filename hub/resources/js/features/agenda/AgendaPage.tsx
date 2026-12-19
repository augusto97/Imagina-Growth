import { CalendarDays, ExternalLink, ShieldCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyField } from '@/components/ui/copy-field';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useBookings } from './api';
import { CalendarTab } from './CalendarTab';
import { PageTab } from './PageTab';
import { ServicesTab } from './ServicesTab';
import { StaffTab } from './StaffTab';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { returnReason } from '@/features/connections/returnReason';
import { adminConsentNotice, calendarReturn } from './meetings';

const TABS = ['calendario', 'servicios', 'personas', 'pagina'] as const;
type Tab = (typeof TABS)[number];

/**
 * Agenda de citas (modulos.md M18). Desde la 0.59.0 el encabezado es solo el título y el enlace a la página de reservas:
 * las cifras pasan a un resumen discreto en la columna del calendario.
 */
export function AgendaPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const bookings = useBookings(workspace.id);
    const [params, setParams] = useSearchParams();
    // El enlace para el administrador de la empresa se queda aunque el aviso se vaya (0.69.7): sale de la vuelta al abrir.
    const [adminConsent, setAdminConsent] = useState(() => adminConsentNotice(calendarReturn(params), params.get('detalle')));
    const raw = params.get('pestana');
    const tab: Tab = (TABS as readonly string[]).includes(raw ?? '') ? (raw as Tab) : 'calendario';
    const setTab = (next: string) => {
        const p = new URLSearchParams(params);
        if (next === 'calendario') p.delete('pestana');
        else p.set('pestana', next);
        p.delete('google');
        p.delete('microsoft');
        setParams(p, { replace: true });
    };

    // Vuelta del consentimiento del calendario (?google= o ?microsoft= con ok|error|cancelado y, con error, motivo y detalle).
    useEffect(() => {
        const back = calendarReturn(params);
        if (back === null) return;
        const name = t(`agenda.staff.provider.${back.provider}`);
        if (back.status === 'ok') toast.success(t('agenda.staff.calendarConnected', { name }));
        else if (back.status === 'cancelled') toast.error(t('agenda.staff.calendarCancelled', { name }));
        else toast.error(t('agenda.staff.calendarError', { name }), returnReason(t, params.get('motivo'), params.get('detalle'), back.provider));
        const p = new URLSearchParams(params);
        ['google', 'microsoft', 'motivo', 'detalle'].forEach((k) => p.delete(k));
        setParams(p, { replace: true });
    }, [params, setParams, t]);

    const header = (
        <>
            <PageHeader
                title={t('agenda.title')}
                className="igr:mb-3"
                actions={
                    bookings.data ? (
                        <Button variant="outline" size="sm" asChild>
                            <a href={bookings.data.page_url} target="_blank" rel="noreferrer">
                                <ExternalLink />
                                {t('agenda.openPage')}
                            </a>
                        </Button>
                    ) : null
                }
            />
            <StrategyPendingSteps screen="agenda" />
            {adminConsent !== null && bookings.data?.microsoft_admin_consent_url ? (
                <Callout
                    tone={adminConsent === 'required' ? 'warning' : 'info'}
                    icon={ShieldCheck}
                    title={t(`agenda.staff.adminConsent.${adminConsent}`)}
                    onDismiss={() => setAdminConsent(null)}
                    className="igr:mb-4"
                >
                    <p>{t('agenda.staff.adminConsent.body')}</p>
                    <CopyField label={t('agenda.staff.adminConsent.link')} value={bookings.data.microsoft_admin_consent_url} mono className="igr:mt-2" />
                </Callout>
            ) : null}
        </>
    );
    if (bookings.isError) {
        return (
            <>
                {header}
                <ErrorState error={bookings.error} onRetry={() => void bookings.refetch()} />
            </>
        );
    }
    if (bookings.isPending) {
        return (
            <>
                {header}
                <Skeleton className="igr:h-9 igr:w-80 igr:rounded-lg" />
                <Skeleton className="igr:mt-5 igr:h-[calc(100dvh-14rem)] igr:min-h-96 igr:rounded-xl" />
            </>
        );
    }
    const data = bookings.data;
    const bookFor = params.get('nueva');

    return (
        <>
            {header}
            <Tabs value={tab} onValueChange={setTab}>
                <TabsList>
                    {TABS.map((key) => (
                        <TabsTrigger key={key} value={key}>
                            {t(`agenda.tabs.${key}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                {data.services.length === 0 && tab !== 'servicios' ? (
                    <Callout
                        tone="brand"
                        icon={CalendarDays}
                        title={t('agenda.setup.title')}
                        className="igr:mt-4"
                        action={
                            data.can_manage ? (
                                <Button size="sm" onClick={() => setTab('servicios')}>
                                    {t('agenda.setup.cta')}
                                </Button>
                            ) : undefined
                        }
                    >
                        {t('agenda.setup.body')}
                    </Callout>
                ) : null}
                <TabsContent value="calendario" className="igr:pt-4">
                    <CalendarTab
                        data={data}
                        bookFor={bookFor}
                        onBookClosed={() => {
                            if (bookFor === null) return;
                            const p = new URLSearchParams(params);
                            p.delete('nueva');
                            setParams(p, { replace: true });
                        }}
                    />
                </TabsContent>
                <TabsContent value="servicios" className="igr:pt-4">
                    <ServicesTab data={data} />
                </TabsContent>
                <TabsContent value="personas" className="igr:pt-4">
                    <StaffTab data={data} />
                </TabsContent>
                <TabsContent value="pagina" className="igr:pt-4">
                    <PageTab data={data} />
                </TabsContent>
            </Tabs>
        </>
    );
}
