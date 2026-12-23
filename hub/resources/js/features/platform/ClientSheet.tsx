import { MailPlus, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { SIDE_ACTION, SIDE_SECTIONS, SideSection } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { formatMeterValue, MeterStatus } from '@/features/billing/UsageMeter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type ClientDetail, type ClientMember, type ClientPerson, type PlatformWorkspace, useClientDetail, usePlatformOverview, useSetFeature } from './api';
import { BillingStateDialog, BillingStateNote } from './BillingState';
import { ChangePlanDialog, PlanPaymentNote, usePlanText } from './ChangePlan';
import { AddWorkspaceForm, EditClientForm, InviteForm, InviteLink } from './ClientForms';
import { ImpersonateForm } from './ImpersonateForm';
import { InvoiceList } from './InvoiceList';
import { AgencyPersonRow, InvitationRow, MemberRow } from './MemberProfile';
import { NewInvoiceDialog } from './NewInvoiceDialog';
import { ResetTwoFactorForm } from './ResetTwoFactorForm';
import { ReviewAccessForm } from './ReviewAccess';
import { EnterSupportForm } from './SupportEntries';

type Business = ClientDetail['workspaces'][number];
type Ref = { id: string; name: string };

/** Lo que se ve en la ficha: el resumen, o el formulario de lo que se está haciendo. */
type Mode =
    | { kind: 'view' | 'edit' | 'workspace' | 'invite' }
    | { kind: 'support' | 'modules'; workspace: Ref }
    | { kind: 'impersonate'; member: ClientMember; workspace: Ref }
    | { kind: 'review'; member: ClientMember }
    | { kind: 'reset'; person: ClientPerson };

const VIEW: Mode = { kind: 'view' };

/**
 * La ficha de un cliente en Plataforma (0.84.0): su plan y su cobro, cada negocio con lo que gasta y quién entra, las personas de la
 * agencia y sus facturas. Lo que pide llenar algo cambia la ficha por su formulario y vuelve al terminar.
 */
export function ClientSheet({ id, inviteUrl, onClose }: { id: string; inviteUrl?: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const detail = useClientDetail(id);
    const [mode, setMode] = useState<Mode>(VIEW);
    const [link, setLink] = useState<string | null>(inviteUrl ?? null);
    const back = () => setMode(VIEW);
    const done = (url?: string | null) => {
        if (url) setLink(url);
        back();
    };
    const client = detail.data;

    return (
        <Sheet open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <SheetContent className="igr:sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{client?.name ?? t('platform.accounts.account')}</SheetTitle>
                    <SheetDescription>
                        {client
                            ? [t(`platform.clients.types.${client.type}`), t('platform.clients.since', { date: formatDate(client.created_at, locale) }), client.billing_email].filter(Boolean).join(' · ')
                            : t('common.loading')}
                    </SheetDescription>
                </SheetHeader>
                {blockedByError(detail) ? (
                    <SheetBody>
                        <ErrorState error={detail.error} onRetry={() => void detail.refetch()} />
                    </SheetBody>
                ) : client === undefined ? (
                    <SheetBody>
                        <Skeleton className="igr:h-64" />
                    </SheetBody>
                ) : mode.kind === 'view' ? (
                    <>
                        <SheetBody className="igr:p-0 igr:text-support">
                            <StaleLine query={detail} />
                            {link ? (
                                <div className="igr:border-b igr:px-5 igr:py-4">
                                    <InviteLink url={link} />
                                </div>
                            ) : null}
                            <Summary client={client} onMode={setMode} />
                        </SheetBody>
                        <SheetFooter>
                            <Button variant="outline" onClick={() => setMode({ kind: 'edit' })}>
                                {t('platform.clients.edit')}
                            </Button>
                            <Button onClick={() => setMode({ kind: 'invite' })}>
                                <MailPlus aria-hidden />
                                {t('platform.clients.invite')}
                            </Button>
                        </SheetFooter>
                    </>
                ) : (
                    <SheetBody>
                        {mode.kind === 'edit' ? <EditClientForm client={client} onDone={back} /> : null}
                        {mode.kind === 'workspace' ? <AddWorkspaceForm client={client} onDone={done} /> : null}
                        {mode.kind === 'invite' ? <InviteForm client={client} onDone={done} /> : null}
                        {mode.kind === 'support' ? <EnterSupportForm workspace={mode.workspace} onCancel={back} /> : null}
                        {mode.kind === 'modules' ? <ModulesForm client={client.id} workspace={mode.workspace} onClose={back} /> : null}
                        {mode.kind === 'impersonate' ? <ImpersonateForm member={mode.member} workspace={mode.workspace} onCancel={back} /> : null}
                        {mode.kind === 'review' ? <ReviewAccessForm member={mode.member} onClose={back} /> : null}
                        {mode.kind === 'reset' ? <ResetTwoFactorForm person={mode.person} onClose={back} /> : null}
                    </SheetBody>
                )}
            </SheetContent>
        </Sheet>
    );
}

function Summary({ client, onMode }: { client: ClientDetail; onMode: (mode: Mode) => void }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const overview = usePlatformOverview(true);
    const [dialog, setDialog] = useState<'plan' | 'billing' | 'invoice' | null>(null);
    const plans = overview.data?.plans ?? [];
    const plan = usePlanText(plans);
    const row = overview.data?.accounts.find((a) => a.id === client.id);
    const close = () => setDialog(null);
    return (
        <div className={cn(SIDE_SECTIONS, 'igr:[&>*]:px-5')}>
            <SideSection title={t('platform.clients.planAndBilling')} titleId="client-plan">
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    {row ? (
                        <div>
                            <p className="igr:text-body igr:font-medium">{plan.full(row)}</p>
                            <PlanPaymentNote account={row} />
                            <Button variant="link" className="igr:h-auto igr:px-0 igr:py-1" onClick={() => setDialog('plan')}>
                                {t('platform.accounts.changePlan')}
                            </Button>
                        </div>
                    ) : null}
                    <div>
                        <BillingStateNote account={client} locale={locale} />
                        <Button variant="link" className="igr:h-auto igr:px-0 igr:py-1" onClick={() => setDialog('billing')}>
                            {t('platform.billing.changeAction')}
                        </Button>
                    </div>
                </div>
            </SideSection>
            <SideSection
                title={t('platform.clients.businesses')}
                titleId="client-businesses"
                action={
                    <Button variant="ghost" size="sm" className={SIDE_ACTION} onClick={() => onMode({ kind: 'workspace' })}>
                        <Plus aria-hidden />
                        {t('platform.clients.addWorkspace')}
                    </Button>
                }
            >
                <ul className="igr:space-y-6">
                    {client.workspaces.map((ws) => (
                        <BusinessItem key={ws.id} client={client.id} business={ws} usage={row?.workspaces.find((w) => w.id === ws.id)} onMode={onMode} />
                    ))}
                </ul>
            </SideSection>
            {client.account_users.length > 0 ? (
                <SideSection title={t('platform.clients.accountPeople')} titleId="client-agency">
                    <ul className="igr:space-y-3">
                        {client.account_users.map((u) => (
                            <AgencyPersonRow key={u.id} person={u} onReset={() => onMode({ kind: 'reset', person: u })} />
                        ))}
                    </ul>
                </SideSection>
            ) : null}
            <SideSection
                title={t('platform.tabs.invoices')}
                titleId="client-invoices"
                action={
                    <Button variant="ghost" size="sm" className={SIDE_ACTION} onClick={() => setDialog('invoice')}>
                        <Plus aria-hidden />
                        {t('platform.invoices.create')}
                    </Button>
                }
            >
                <InvoiceList account={client.id} />
            </SideSection>
            {dialog === 'plan' && row ? <ChangePlanDialog account={row} plans={plans} onClose={close} /> : null}
            {dialog === 'billing' ? <BillingStateDialog account={client} onClose={close} /> : null}
            {dialog === 'invoice' ? <NewInvoiceDialog account={client} onClose={close} /> : null}
        </div>
    );
}

/** Un negocio del cliente: de dónde es, cuánto usa de su plan, quién entra y cómo ayudarlo. */
function BusinessItem({ client, business: ws, usage, onMode }: { client: string; business: Business; usage: PlatformWorkspace | undefined; onMode: (mode: Mode) => void }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const ref = { id: ws.id, name: ws.name };
    const meter = (m: PlatformWorkspace['usage']) =>
        m.limit === null ? formatMeterValue(m.metric, m.value, locale) : t('billing.meter.of', { value: formatMeterValue(m.metric, m.value, locale), limit: formatMeterValue(m.metric, m.limit, locale) });
    const byHand = Object.keys(usage?.overrides ?? {}).length;
    return (
        <li className="igr:space-y-3">
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <h4 className="igr:text-body igr:font-medium igr:break-words">{ws.name}</h4>
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {[t(`platform.clients.countries.${ws.country}`), ws.currency, ws.sites > 0 ? t('platform.clients.sites', { count: ws.sites }) : null].filter(Boolean).join(' · ')}
                    </p>
                </div>
                <Button size="sm" variant="soft" className="igr:shrink-0" onClick={() => onMode({ kind: 'support', workspace: ref })}>
                    {t('platform.support.enter')}
                    <span className="igr:sr-only">: {ws.name}</span>
                </Button>
            </div>
            {usage ? (
                <dl className="igr:grid igr:grid-cols-[max-content_1fr] igr:gap-x-4 igr:gap-y-1">
                    <dt className="igr:text-muted-foreground">{t(`billing.metric.${usage.usage.metric}`)}</dt>
                    <dd className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:tabular-nums">
                        <span>{meter(usage.usage)}</span>
                        {usage.usage.state === 'ok' ? null : <MeterStatus state={usage.usage.state} />}
                    </dd>
                    <dt className="igr:text-muted-foreground">{t('platform.accounts.ai')}</dt>
                    <dd className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:tabular-nums">
                        <span>{meter(usage.ai)}</span>
                        {usage.ai.state === 'ok' ? null : <MeterStatus state={usage.ai.state} />}
                    </dd>
                    <dt className="igr:text-muted-foreground">{t('platform.features.title')}</dt>
                    <dd>
                        <button
                            type="button"
                            onClick={() => onMode({ kind: 'modules', workspace: ref })}
                            className={cn(
                                'igr:rounded-sm igr:text-left igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none',
                                TOUCH_AROUND,
                            )}
                        >
                            {byHand === 0 ? t('platform.features.asPlan') : t('platform.features.byHand', { count: byHand })}
                        </button>
                    </dd>
                </dl>
            ) : null}
            {ws.members.length === 0 && ws.invitations.length === 0 ? (
                <p className="igr:text-muted-foreground">{t('platform.clients.nobody')}</p>
            ) : (
                <ul className="igr:space-y-3">
                    {ws.members.map((m) => (
                        <MemberRow
                            key={m.id}
                            account={client}
                            workspace={ws.id}
                            member={m}
                            onAct={(action) => onMode(action === 'impersonate' ? { kind: 'impersonate', member: m, workspace: ref } : action === 'review' ? { kind: 'review', member: m } : { kind: 'reset', person: m })}
                        />
                    ))}
                    {ws.invitations.map((i) => (
                        <InvitationRow key={i.id} account={client} invitation={i} />
                    ))}
                </ul>
            )}
        </li>
    );
}

/** Los módulos de un negocio: según su plan, o encendidos o apagados a mano para él. Cada cambio se guarda al momento. */
function ModulesForm({ client, workspace, onClose }: { client: string; workspace: Ref; onClose: () => void }) {
    const { t } = useTranslation();
    const overview = usePlatformOverview(true);
    const set = useSetFeature();
    const overrides = overview.data?.accounts.find((a) => a.id === client)?.workspaces.find((w) => w.id === workspace.id)?.overrides ?? {};
    const change = (feature: string, value: string) =>
        set.mutate(
            { workspace: workspace.id, feature, enabled: value === 'plan' ? null : value === 'on' },
            { onSuccess: () => toast.success(t('platform.saved')), onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) },
        );
    return (
        <div className="igr:space-y-4 igr:text-support">
            <div className="igr:space-y-1">
                <h3 className="igr:text-body igr:font-semibold">{t('platform.features.of', { name: workspace.name })}</h3>
                <p className="igr:text-muted-foreground">{t('platform.features.help')}</p>
            </div>
            <ul className="igr:space-y-2">
                {(overview.data?.modules ?? []).map((m) => {
                    const forced = overrides[m];
                    return (
                        <li key={m} className="igr:flex igr:items-center igr:justify-between igr:gap-3">
                            <Label htmlFor={`module-${m}`} className={forced === undefined ? 'igr:font-normal' : undefined}>
                                {t(`billing.module.${m}`)}
                            </Label>
                            <Select
                                id={`module-${m}`}
                                value={forced === undefined ? 'plan' : forced ? 'on' : 'off'}
                                disabled={set.isPending && set.variables.feature === m}
                                onChange={(e) => change(m, e.target.value)}
                                className="igr:w-40 igr:shrink-0"
                            >
                                <option value="plan">{t('platform.features.plan')}</option>
                                <option value="on">{t('platform.features.on')}</option>
                                <option value="off">{t('platform.features.off')}</option>
                            </Select>
                        </li>
                    );
                })}
            </ul>
            <div className="igr:flex igr:justify-end">
                <Button variant="outline" onClick={onClose}>
                    {t('common.back')}
                </Button>
            </div>
        </div>
    );
}
