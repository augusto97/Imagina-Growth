import { CalendarDays, ExternalLink, ShieldCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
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
import { pageOpens } from './rules';
import { ServicesTab } from './ServicesTab';
import { StaffHours } from './StaffHours';
import { PackagesTab } from '@/features/packages/PackagesTab';
import { LazyPurchasePanel } from '@/features/packages/LazyPackages';
import { useSaveToSheet } from '@/features/sheets/useSaveToSheet';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { ConnectFailure, type Failure } from '@/features/connections/ConnectFailure';
import { blockedByError } from '@/lib/staleQuery';
import { adminConsentNotice, calendarFailure, calendarReturn } from './meetings';

const TABS = ['calendario', 'servicios', 'paquetes', 'personas', 'pagina'] as const;
type Tab = (typeof TABS)[number];

/**
 * Agenda de citas (modulos.md M18). Desde la 0.59.0 el encabezado es solo el título y el enlace a la página de reservas:
 * las cifras pasan a un resumen discreto en la columna del calendario. `?paquete=pku_…` abre esa compra (0.83.0) y
 * `?sin-marcar=1`, la lista de las citas que ya pasaron y nadie marcó (0.94.0, `UnmarkedNotice`).
 */
export function AgendaPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const bookings = useBookings(workspace.id);
    const [params, setParams] = useSearchParams();
    // El enlace para el administrador de la empresa se queda aunque el aviso se vaya (0.69.7): sale de la vuelta al abrir.
    const [adminConsent, setAdminConsent] = useState(() => adminConsentNotice(calendarReturn(params), params.get('detalle')));
    // Por qué no se conectó el calendario se queda en pantalla con lo que hay que hacer (0.81.0): antes solo era un aviso que se iba.
    const [failure, setFailure] = useState<Failure | null>(() => calendarFailure(params));
    const raw = params.get('pestana');
    const purchase = params.get('paquete');
    const tab: Tab = (TABS as readonly string[]).includes(raw ?? '') ? (raw as Tab) : purchase !== null ? 'paquetes' : 'calendario';
    // «Guardar en una hoja» (0.90.0): las citas, mientras se ve el calendario.
    const sheet = useSaveToSheet({ subject: 'appointments' });
    const setTab = (next: string) => {
        const p = new URLSearchParams(params);
        if (next === 'calendario') p.delete('pestana');
        else p.set('pestana', next);
        // Los filtros de Paquetes son de esa pestaña.
        if (next !== 'paquetes') ['paquete', 'ver', 'estado', 'de', 'q'].forEach((k) => p.delete(k));
        p.delete('sin-marcar');
        // El servicio que se quedó sin espacio es de «Horarios».
        if (tab === 'personas') p.delete('servicio');
        p.delete('google');
        p.delete('microsoft');
        setParams(p, { replace: true });
    };
    // Al cerrar una compra se queda en «Vendidos», de donde se abrió o de donde sale (el aviso al equipo llega directo).
    const showPurchase = (id: string | null) => {
        const p = new URLSearchParams(params);
        p.set('pestana', 'paquetes');
        p.set('ver', 'vendidos');
        if (id === null) p.delete('paquete');
        else p.set('paquete', id);
        setParams(p, { replace: true });
    };

    // Vuelta del consentimiento del calendario (?google= o ?microsoft= con ok|error|cancelado y, con error, motivo y detalle).
    useEffect(() => {
        const back = calendarReturn(params);
        if (back === null) return;
        const name = t(`agenda.staff.provider.${back.provider}`);
        if (back.status === 'ok') toast.success(t('agenda.staff.calendarConnected', { name }));
        if (back.status === 'cancelled') toast.error(t('agenda.staff.calendarCancelled', { name }));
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
                    <>
                        {bookings.data && pageOpens(bookings.data.services) ? (
                            <Button variant="outline" size="sm" asChild>
                                <a href={bookings.data.page_url} target="_blank" rel="noreferrer">
                                    <ExternalLink />
                                    {/* En el celular, corto: así va al lado del título y el calendario empieza antes. */}
                                    <span aria-hidden className="igr:sm:hidden">
                                        {t('agenda.openPageShort')}
                                    </span>
                                    <span className="igr:max-sm:sr-only">{t('agenda.openPage')}</span>
                                </a>
                            </Button>
                        ) : null}
                        {tab === 'calendario' && (bookings.data?.services.length ?? 0) > 0 ? sheet.button : null}
                    </>
                }
            />
            {sheet.dialog}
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
            ) : failure !== null ? (
                <ConnectFailure failure={failure} name={t(`agenda.staff.provider.${failure.provider}`)} onDismiss={() => setFailure(null)} className="igr:mb-4" />
            ) : null}
        </>
    );
    if (blockedByError(bookings)) {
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
                <Skeleton className="igr:mt-4 igr:h-[calc(100dvh-20rem)] igr:min-h-96 igr:rounded-xl igr:lg:h-[calc(100dvh-13rem)]" />
            </>
        );
    }
    const data = bookings.data;
    const bookFor = params.get('nueva');

    return (
        <>
            <StaleLine query={bookings} />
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
                        bookService={params.get('servicio')}
                        onBookClosed={() => {
                            if (bookFor === null) return;
                            const p = new URLSearchParams(params);
                            p.delete('nueva');
                            p.delete('servicio');
                            setParams(p, { replace: true });
                        }}
                    />
                </TabsContent>
                <TabsContent value="servicios" className="igr:pt-4">
                    <ServicesTab data={data} />
                </TabsContent>
                <TabsContent value="paquetes" className="igr:pt-4">
                    <PackagesTab services={data.services} onOpen={showPurchase} />
                </TabsContent>
                <TabsContent value="personas" className="igr:pt-4">
                    <StaffHours data={data} service={params.get('servicio')} />
                </TabsContent>
                <TabsContent value="pagina" className="igr:pt-4">
                    <PageTab data={data} onServices={() => setTab('servicios')} />
                </TabsContent>
            </Tabs>
            <LazyPurchasePanel id={purchase} onClose={() => showPurchase(null)} />
        </>
    );
}
