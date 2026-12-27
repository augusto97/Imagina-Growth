import { CalendarPlus, FileDown, FileText, GitMerge, LifeBuoy, Mail, MessageCircle, MoreHorizontal, ShieldCheck, Trash2, UserX, UsersRound, Workflow } from 'lucide-react';
import { Suspense, lazy, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Card, CardContent } from '@/components/ui/card';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { DESKTOP_QUERY, PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { ConfirmDeleteDialog } from '@/features/privacy/ConfirmDeleteDialog';
import { ExportDialog } from '@/features/privacy/ExportDialog';
import { erasedMessage } from '@/features/privacy/RequestStatus';
import { useRunDataRequest } from '@/features/privacy/api';
import { ContactLeadCard } from '@/features/leads/ContactLeadCard';
import { ContactCases } from '@/features/cases/ContactCases';
import { CaseHost, useCaseDoor } from '@/features/cases/door';
import { LazyNewCaseDialog } from '@/features/cases/lazy';
import { ContactPackagesCard } from '@/features/packages/ContactPackagesCard';
import { FormAnswers } from '@/features/leads/FormAnswers';
import { ContactLoyaltyTab } from '@/features/loyalty/ContactLoyaltyTab';
import { useQuoteSheet } from '@/features/sales-quotes/open';
import { QuotesSection } from '@/features/sales-quotes/QuotesSection';
import { useQuery } from '@tanstack/react-query';
import { segmentsQuery } from '@/features/segments/api';
import { useContactAbilities } from '../abilities';
import { useContactProfile, useContactServices } from '../api';
import { useBusiness } from '../business';
import { HighlightsCard } from '../HighlightsCard';
import { LEAD_CARD_KEYS, ORIGIN_CARD_KEYS } from '../highlights';
import { errorMessage } from '../errors';
import { timelineGroupsFor } from '../labels';
import { AddToGroupDialog } from '../list/AddToGroupDialog';
import { RelationshipMenu } from '../RelationshipMenu';
import { DataTab } from './DataTab';
import { IdentitiesTab } from './IdentitiesTab';
import { currentLead } from './insights';
import { chatWithContactPath } from '@/features/inbox/newChat';
import { blockedByError } from '@/lib/staleQuery';
import { MessagesTab } from './MessagesTab';
import { MergeDialog } from './MergeDialog';
import { PossibleDuplicates } from './PossibleDuplicates';
import { NotesPanel } from './NotesPanel';
import { OrdersTab } from './OrdersTab';
import { PrivacyTab } from './PrivacyTab';
import { ProductsTab } from './ProductsTab';
import { ProfileHeader } from './ProfileHeader';
import { OptInAsk } from '../OptInAsk';
import { ServicesTab } from './ServicesTab';
import { OriginCard, SummaryTab } from './SummaryTab';
import { Timeline } from './Timeline';

const ALL_TABS = ['resumen', 'citas', 'pedidos', 'productos', 'mensajes', 'fidelizacion', 'actividad', 'notas', 'datos', 'identidades', 'privacidad'] as const;
type Tab = (typeof ALL_TABS)[number];

/**
 * Las pestañas que aplican: pedidos y productos solo con tienda; citas y cotizaciones con servicios; puntos con el módulo
 * de fidelización; y en el celular y la tableta, la actividad y las notas (que en el escritorio van al lado).
 */

const EnrollFlowDialog = lazy(() => import('../EnrollFlowDialog'));
const MailStartDialog = lazy(() => import('@/features/inbox/mail/MailStartDialog'));
export function profileTabs(opts: { store: boolean; services: boolean; loyalty: boolean; aside: boolean }): Tab[] {
    return ALL_TABS.filter((tab) => {
        switch (tab) {
            case 'citas':
                return opts.services;
            case 'pedidos':
            case 'productos':
                return opts.store;
            case 'fidelizacion':
                return opts.store && opts.loyalty;
            case 'actividad':
            case 'notas':
                return !opts.aside;
            default:
                return true;
        }
    });
}

/** Perfil 360 (modulos.md M03). */
export function ProfilePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { contactId = '' } = useParams();
    const navigate = useNavigate();
    const can = useContactAbilities();
    const canLeads = useCan('useLeads');
    const canMarket = useCan('manageMarketing');
    const canSeeAll = useCan('viewAllContacts');
    const canInbox = useCan('useInbox');
    const business = useBusiness();
    const desktop = useMedia(DESKTOP_QUERY, true);
    const phone = useMedia(PHONE_QUERY);
    const [params, setParams] = useSearchParams();
    const profile = useContactProfile(workspace.id, contactId);
    // El embudo es de todos (0.41.0): la tienda también ve el lead de la persona; citas y cotizaciones, solo servicios.
    const leadsOn = business.leads && canLeads;
    const quotes = useQuoteSheet();
    const services = useContactServices(workspace.id, contactId, leadsOn || (business.services && canLeads));
    const segments = useQuery({ ...segmentsQuery(workspace.id), enabled: canMarket && canSeeAll });
    const [dialog, setDialog] = useState<'merge' | 'export' | 'delete' | 'group' | 'enroll' | 'optin' | 'case' | 'mail' | null>(null);
    const [, lookCase] = useCaseDoor();
    const remove = useRunDataRequest(workspace.id, contactId);
    const modules = workspace.modules ?? null;
    // Una tienda que vende en el chat (0.95.0) no agenda citas: la pestaña y el botón salen si esta persona ya tiene alguna, o una cotización.
    const usesServices = business.services && canLeads && (!business.byChat || (services.data?.appointments.length ?? 0) + (services.data?.quotes.length ?? 0) > 0);
    const tabs = profileTabs({ store: business.store, services: usesServices, loyalty: modules === null || modules.includes('loyalty'), aside: desktop });
    const tabParam = params.get('tab');
    const tab: Tab = tabs.find((x) => x === tabParam) ?? 'resumen';
    // Un contacto fusionado en otro: se abre el que quedó (el enlace viejo sigue sirviendo).
    const survivor = profile.data?.merged_into ?? null;
    useEffect(() => {
        if (survivor !== null) void navigate(`/w/${workspace.id}/contactos/${survivor}`, { replace: true });
    }, [survivor, navigate, workspace.id]);
    const back = <AutoBreadcrumbs />;

    if (blockedByError(profile)) {
        return (
            <>
                {back}
                {isApiError(profile.error, 'not_found') ? (
                    <EmptyState icon={UserX} title={t('contacts.profile.notFound')} description={t('contacts.profile.notFoundHelp')} />
                ) : (
                    <ErrorState error={profile.error} onRetry={() => void profile.refetch()} />
                )}
            </>
        );
    }
    if (profile.isPending) {
        return (
            <>
                {back}
                <Skeleton className="igr:mb-5 igr:h-[565px] igr:rounded-xl igr:sm:h-[450px] igr:xl:h-[320px]" />
                <div className="igr:grid igr:grid-cols-1 igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
                    <Skeleton className="igr:h-96" />
                    <Skeleton className="igr:h-96" />
                </div>
            </>
        );
    }

    const p = profile.data;
    const lead = currentLead(services.data);
    const hasOpenLead = lead !== null && lead.stage_kind === 'open';
    const bookings = usesServices && (modules === null || modules.includes('bookings'));
    const canGroup = canMarket && canSeeAll;
    // A la vista: escribirle, agendar y cotizar (0.92.0) o, si no hay nada de eso, agregar a un grupo; en el celular, dos. Lo demás va en «…» (0.84.0).
    // «Crear lead» está en «Su proceso».
    const groupInMenu = bookings || leadsOn;
    const menu = (leadsOn && phone) || can.merge || can.export || can.remove || (canGroup && groupInMenu) || canMarket || canInbox;
    const staticGroups = (segments.data ?? []).filter((s) => s.kind === 'static' && !s.is_system).map((s) => ({ id: s.id, name: s.name }));

    // C1 (0.27.0): el chat empieza en la bandeja (queda en el historial y se atribuye), no en wa.me.
    const writeTo = p.conversation
        ? {
              to: `/w/${workspace.id}/bandeja/${p.conversation.id}`,
              label: t('contacts.actions.write', { channel: t(`contacts.chatChannels.${p.conversation.channel}`, { defaultValue: p.conversation.channel }) }),
          }
        : p.phone && canInbox
          ? { to: chatWithContactPath(workspace.id, p.id), label: t('contacts.actions.writeWhatsapp') }
          : null;
    // Un correo con asunto (0.96.0): se escribe en la bandeja, si el negocio conectó su dirección.
    const mailTo = canInbox && p.email && workspace.connections?.channels.includes('mailbox') ? { id: p.id, name: p.name ?? p.email, email: p.email } : null;
    const actions = (
        <>
            {!writeTo && mailTo ? (
                <Button onClick={() => setDialog('mail')}>
                    <Mail />
                    {t('inboxEmail.start.open')}
                </Button>
            ) : null}
            {writeTo ? (
                <Button asChild>
                    {/* En el celular el canal no cabe al lado de lo demás: queda en el nombre para el lector. */}
                    <Link to={writeTo.to} aria-label={phone ? writeTo.label : undefined}>
                        <MessageCircle />
                        {phone ? t('contacts.actions.writeShort') : writeTo.label}
                    </Link>
                </Button>
            ) : null}
            {bookings ? (
                <Button variant="outline" asChild>
                    <Link to={`/w/${workspace.id}/agenda?nueva=${p.id}`}>
                        <CalendarPlus />
                        {t('contacts.actions.book')}
                    </Link>
                </Button>
            ) : null}
            {leadsOn && !phone ? (
                <Button variant="outline" onClick={() => quotes.start({ contact: p.id })}>
                    <FileText />
                    {t('quoteStrip.quote')}
                </Button>
            ) : null}
            {canGroup && !groupInMenu ? (
                <Button variant="outline" onClick={() => setDialog('group')}>
                    <UsersRound />
                    {t('contacts.actions.addToGroup')}
                </Button>
            ) : null}
            {menu ? (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="outline" size="icon" aria-label={t('contacts.actions.menu')}>
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        {writeTo && mailTo ? (
                            <DropdownMenuItem onSelect={() => setDialog('mail')}>
                                <Mail />
                                {t('inboxEmail.start.open')}
                            </DropdownMenuItem>
                        ) : null}
                        {leadsOn && phone ? (
                            <DropdownMenuItem onSelect={() => quotes.start({ contact: p.id })}>
                                <FileText />
                                {t('quoteStrip.quote')}
                            </DropdownMenuItem>
                        ) : null}
                        {canGroup && groupInMenu ? (
                            <DropdownMenuItem onSelect={() => setDialog('group')}>
                                <UsersRound />
                                {t('contacts.actions.addToGroup')}
                            </DropdownMenuItem>
                        ) : null}
                        {canMarket ? (
                            <DropdownMenuItem onSelect={() => setDialog('enroll')}>
                                <Workflow />
                                {t('contacts.enroll.open')}
                            </DropdownMenuItem>
                        ) : null}
                        {canInbox ? (
                            <DropdownMenuItem onSelect={() => setDialog('case')}>
                                <LifeBuoy />
                                {t('cases.new.open')}
                            </DropdownMenuItem>
                        ) : null}
                        {canInbox ? (
                            <DropdownMenuItem onSelect={() => setDialog('optin')}>
                                <ShieldCheck />
                                {t('contacts.optin.open')}
                            </DropdownMenuItem>
                        ) : null}
                        {can.merge ? (
                            <DropdownMenuItem onSelect={() => setDialog('merge')}>
                                <GitMerge />
                                {t('contacts.actions.merge')}
                            </DropdownMenuItem>
                        ) : null}
                        {can.export ? (
                            <DropdownMenuItem onSelect={() => setDialog('export')}>
                                <FileDown />
                                {t('contacts.actions.export')}
                            </DropdownMenuItem>
                        ) : null}
                        {can.remove ? (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem className="igr:text-destructive igr:[&_svg]:text-destructive-icon" onSelect={() => setDialog('delete')}>
                                    <Trash2 />
                                    {t('contacts.actions.delete')}
                                </DropdownMenuItem>
                            </>
                        ) : null}
                    </DropdownMenuContent>
                </DropdownMenu>
            ) : null}
        </>
    );

    const timelineGroups = timelineGroupsFor(business.store, business.services);
    const leadCard = leadsOn ? <ContactLeadCard contactId={p.id} services={services.data} loading={services.isPending} /> : null;
    // Sus paquetes de sesiones (0.83.0): la tarjeta no sale si el negocio no los usa.
    const packagesCard = <ContactPackagesCard key={p.id} contact={p} framed />;
    // Sus cotizaciones (0.92.0): la tarjeta no sale si nunca se le ha cotizado.
    const quotesCard = <QuotesSection contact={p.id} target={{ contact: p.id }} framed />;
    // Sus casos (0.91.0): la tarjeta no sale si no ha tenido ninguno; el primero se abre desde «…».
    const casesCard = <ContactCases key={`cases:${p.id}`} contact={p.id} framed onNew={() => setDialog('case')} />;
    const formAnswers =
        (p.form_answers ?? []).length > 0 ? (
            <Card>
                <CardContent className="igr:pt-5">
                    <FormAnswers forms={p.form_answers} />
                </CardContent>
            </Card>
        ) : null;

    return (
        <>
            <StaleLine query={profile} />
            {back}
            <ProfileHeader
                profile={p}
                business={business}
                services={leadCard ? undefined : services.data}
                relationship={can.relationship ? <RelationshipMenu contactId={p.id} value={p.relationship} hasOpenLead={hasOpenLead} align="start" quiet /> : undefined}
                actions={actions}
            />
            {can.merge ? <PossibleDuplicates profile={p} /> : null}
            <div className="igr:grid igr:grid-cols-1 igr:items-start igr:gap-5 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
                <Tabs
                    value={tab}
                    onValueChange={(value) => {
                        const next = new URLSearchParams(params);
                        if (value === 'resumen') {
                            next.delete('tab');
                        } else {
                            next.set('tab', value);
                        }
                        setParams(next, { replace: true });
                    }}
                >
                    <TabsList>
                        {tabs.map((key) => (
                            <TabsTrigger key={key} value={key}>
                                {t(`contacts.tabs.${key}`)}
                            </TabsTrigger>
                        ))}
                    </TabsList>
                    {/* Para el lector de pantalla: el nombre es el h1, cada pestaña un h2 y sus tarjetas, h3. */}
                    <h2 className="igr:sr-only">{t(`contacts.tabs.${tab}`)}</h2>
                    <TabsContent value="resumen" className="igr:space-y-4">
                        {!desktop ? <HighlightsCard source={{ kind: 'contact', id: p.id }} omit={leadCard ? [...LEAD_CARD_KEYS, ...ORIGIN_CARD_KEYS] : ORIGIN_CARD_KEYS} /> : null}
                        {!desktop ? leadCard : null}
                        {!desktop ? quotesCard : null}
                        {!desktop ? casesCard : null}
                        {!desktop ? packagesCard : null}
                        {!desktop ? formAnswers : null}
                        <SummaryTab
                            profile={p}
                            servicesOnly={business.servicesOnly}
                            services={services.data}
                            activity={desktop ? <Timeline contactId={p.id} available={timelineGroups} /> : undefined}
                        />
                    </TabsContent>
                    {tabs.includes('citas') ? (
                        <TabsContent value="citas" className="igr:space-y-4">
                            <StaleLine query={services} />
                            {!desktop ? quotesCard : null}
                            <ServicesTab data={services.data} error={blockedByError(services) ? services.error : null} onRetry={() => void services.refetch()} />
                        </TabsContent>
                    ) : null}
                    {tabs.includes('pedidos') ? (
                        <TabsContent value="pedidos">
                            <OrdersTab contactId={p.id} enabled={canSeeAll} />
                        </TabsContent>
                    ) : null}
                    {tabs.includes('productos') ? (
                        <TabsContent value="productos">
                            <ProductsTab contactId={p.id} />
                        </TabsContent>
                    ) : null}
                    <TabsContent value="mensajes">
                        <MessagesTab contactId={p.id} />
                    </TabsContent>
                    {tabs.includes('fidelizacion') ? (
                        <TabsContent value="fidelizacion">
                            <ContactLoyaltyTab contactId={p.id} />
                        </TabsContent>
                    ) : null}
                    {tabs.includes('actividad') ? (
                        <TabsContent value="actividad">
                            <Timeline contactId={p.id} available={timelineGroups} />
                        </TabsContent>
                    ) : null}
                    {tabs.includes('notas') ? (
                        <TabsContent value="notas">
                            <NotesPanel contactId={p.id} />
                        </TabsContent>
                    ) : null}
                    <TabsContent value="datos">
                        {/* Al unir otro perfil los datos cambian: el formulario se arma de nuevo para no pisarlos al guardar. */}
                        <DataTab key={`${p.id}:${p.merged_count}`} profile={p} />
                    </TabsContent>
                    <TabsContent value="identidades">
                        <IdentitiesTab contactId={p.id} />
                    </TabsContent>
                    <TabsContent value="privacidad">
                        <PrivacyTab contactId={p.id} onExport={() => setDialog('export')} onDelete={() => setDialog('delete')} />
                    </TabsContent>
                </Tabs>
                {desktop ? (
                    <aside className="igr:space-y-4" aria-label={t('contacts.profile.aside')}>
                        <h2 className="igr:sr-only">{t('contacts.profile.aside')}</h2>
                        {/* Destacados (0.19.0): los mismos seis datos y el resumen de 3 líneas que en el chat; sin tienda, los de servicios. */}
                        <HighlightsCard source={{ kind: 'contact', id: p.id }} omit={leadCard ? [...LEAD_CARD_KEYS, ...ORIGIN_CARD_KEYS] : ORIGIN_CARD_KEYS} />
                        {leadCard}
                        {quotesCard}
                        {casesCard}
                        {packagesCard}
                        {formAnswers}
                        <NotesPanel contactId={p.id} />
                        {/* La actividad va al centro, en el resumen (0.61.0); aquí, de dónde llegó. */}
                        <OriginCard profile={p} servicesOnly={business.servicesOnly} />
                    </aside>
                ) : null}
            </div>

            {canInbox ? (
                <>
                    <LazyNewCaseDialog open={dialog === 'case'} onOpenChange={(open) => setDialog(open ? 'case' : null)} from={{ contact: p.id }} onOpened={(made) => lookCase(made.id)} onSee={lookCase} />
                    <CaseHost />
                </>
            ) : null}
            {can.merge ? <MergeDialog profile={p} open={dialog === 'merge'} onOpenChange={(open) => setDialog(open ? 'merge' : null)} /> : null}
            {can.export ? <ExportDialog contactId={p.id} open={dialog === 'export'} onOpenChange={(open) => setDialog(open ? 'export' : null)} /> : null}
            {dialog === 'group' ? (
                <AddToGroupDialog open onOpenChange={(open) => setDialog(open ? 'group' : null)} selection={{ ids: [p.id] }} count={1} groups={staticGroups} onDone={() => undefined} />
            ) : null}
            {dialog === 'enroll' ? (
                <Suspense fallback={null}>
                    <EnrollFlowDialog open onOpenChange={(open) => setDialog(open ? 'enroll' : null)} contactIds={[p.id]} />
                </Suspense>
            ) : null}
            {dialog === 'mail' && mailTo ? (
                <Suspense fallback={null}>
                    <MailStartDialog contact={mailTo} onClose={() => setDialog(null)} />
                </Suspense>
            ) : null}
            {dialog === 'optin' ? (
                <Dialog open onOpenChange={(open) => setDialog(open ? 'optin' : null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{t('contacts.optin.open')}</DialogTitle>
                            <DialogDescription>{t('contacts.optin.description')}</DialogDescription>
                        </DialogHeader>
                        <div className="igr:text-support">
                            <OptInAsk source={{ kind: 'contact', id: p.id }} where="profile" />
                        </div>
                    </DialogContent>
                </Dialog>
            ) : null}
            {can.remove ? (
                <ConfirmDeleteDialog
                    open={dialog === 'delete'}
                    name={p.name !== '' ? p.name : null}
                    onOpenChange={(open) => {
                        if (!open) {
                            remove.reset();
                        }
                        setDialog(open ? 'delete' : null);
                    }}
                    loading={remove.isPending}
                    error={remove.isError ? errorMessage(remove.error, t) : null}
                    onConfirm={(confirm) =>
                        remove.mutate(
                            { kind: 'delete', confirm },
                            {
                                onSuccess: (done) => {
                                    toast.success(erasedMessage(done, t));
                                    void navigate(`/w/${workspace.id}/contactos`, { replace: true });
                                },
                            },
                        )
                    }
                />
            ) : null}
        </>
    );
}
