import { ArrowRight, CircleCheck, KeyRound, ListChecks, Plus, Power, RefreshCw, RotateCw, Unplug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { type Brand, BrandGlyph, BrandMark } from '@/components/ui/brand-mark';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardContent, CardDescription, CardFooter, CardHeader, CardHeading, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { GuideHelpLink } from '@/features/guides/GuideHelpLink';
import { useSaveToSheet } from '@/features/sheets/useSaveToSheet';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatNumber, formatRelative } from '@/lib/format';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useAdLeads, useLeadAdForms, useLeadAds, useLeadAdsMutations, useMetaPages } from './api';
import { answerQuestions, linkedinAccountsToAdd, linkedinDefaultAccount, linkedinSyncLine } from './leadAds';
import { RecoverLeads } from './RecoverLeads';
import { ConsentBadges } from './shared';
import type { ConsentChannel, GoogleWebhookCreated, LeadAdForm, LeadAdLeadRow, LeadAdSource, LeadAdsState } from './types';

/**
 * Leads de anuncios (modulos.md M18 «Leads de anuncios»): los formularios de Facebook e Instagram (Meta Lead Ads), de
 * Google Ads y de LinkedIn (Lead Sync, 0.66.0) llegan como leads con su campaña. Aquí se ve el estado de cada plataforma en palabras, qué falta y el botón
 * para resolverlo, a qué canal da permiso cada casilla y los últimos leads, con el reintento de los que fallaron.
 */
export function LeadAdsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const state = useLeadAds(workspace.id);
    const canManage = useCan('manageServices');
    const [forms, setForms] = useState<LeadAdSource | null>(null);
    // La plataforma todavía no tiene la app de esa red: no hay nada que la persona pueda hacer aquí.
    const hasMeta = state.data?.meta.status !== 'not_configured';
    const hasLinkedin = state.data?.linkedin.status !== 'not_configured';

    return (
        <>
            <PageHeader title={t('capture.ads.title')} description={t('capture.ads.description')} />
            <StaleLine query={state} />
            {blockedByError(state) ? (
                <ErrorState error={state.error} onRetry={() => void state.refetch()} />
            ) : state.isPending ? (
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                </div>
            ) : (
                <div className="igr:space-y-4">
                    <Unavailable meta={!hasMeta} linkedin={!hasLinkedin} />
                    <div className={cn('igr:grid igr:items-start igr:gap-4', (hasMeta || hasLinkedin) && 'igr:lg:grid-cols-2')}>
                        {hasMeta ? <MetaCard meta={state.data.meta} canManage={canManage} onForms={setForms} /> : null}
                        <GoogleCard google={state.data.google} canManage={canManage} onForms={setForms} />
                        {hasLinkedin ? <LinkedInCard linkedin={state.data.linkedin} canManage={canManage} onForms={setForms} /> : null}
                    </div>
                </div>
            )}
            <RecentLeads />
            {forms !== null ? <FormsSheet source={forms} canManage={canManage} onClose={() => setForms(null)} /> : null}
        </>
    );
}

/** Lo que la plataforma aún no ofrece, dicho una sola vez y con sus nombres, en lugar de una tarjeta apagada por red. */
function Unavailable({ meta, linkedin }: { meta: boolean; linkedin: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const names = [...(meta ? ['Facebook', 'Instagram'] : []), ...(linkedin ? ['LinkedIn'] : [])];
    if (names.length === 0) return null;
    const list = new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(names);
    return (
        <Callout tone="neutral" title={t('capture.ads.missing.title', { count: names.length, list })}>
            {t(meta && linkedin ? 'capture.ads.missing.both' : meta ? 'capture.ads.missing.meta' : 'capture.ads.missing.linkedin')}
        </Callout>
    );
}

function PlatformHeader({ brand, name, status, tone, message }: { brand: Brand; name: string; status: string; tone: 'success' | 'warning' | 'secondary' | 'destructive' | 'info'; message: string }) {
    return (
        <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
            <BrandMark brand={brand} />
            <div className="igr:min-w-0 igr:flex-1">
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <CardTitle>{name}</CardTitle>
                    <Badge variant={tone}>{status}</Badge>
                </div>
                <CardDescription>{message}</CardDescription>
            </div>
        </CardHeader>
    );
}

function MetaCard({ meta, canManage, onForms }: { meta: LeadAdsState['meta']; canManage: boolean; onForms: (s: LeadAdSource) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [adding, setAdding] = useState(false);
    const needsConnection = meta.status === 'not_connected' || meta.status === 'reconnect' || meta.status === 'missing_permissions';
    const tone = meta.status === 'active' ? 'success' : meta.status === 'error' ? 'destructive' : meta.status === 'ready' ? 'info' : needsConnection ? 'warning' : 'secondary';
    return (
        <Card className="igr:min-w-0">
            <PlatformHeader brand="meta" name={t('capture.ads.meta.name')} status={t(`capture.ads.meta.status.${meta.status}`)} tone={tone} message={meta.message} />
            <CardContent className="igr:space-y-4 igr:empty:hidden">
                {meta.missing_permissions.length > 0 ? (
                    <div>
                        <p className="igr:text-support igr:font-medium">{t('capture.ads.meta.missingTitle')}</p>
                        <ul className="igr:mt-1.5 igr:space-y-1 igr:text-support igr:text-muted-foreground">
                            {meta.missing_permissions.map((p) => (
                                <li key={p.scope} className="igr:flex igr:gap-2">
                                    <KeyRound className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                                    {p.label}
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                {meta.pages.length > 0 ? (
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {meta.pages.map((page) => (
                            <SourceRow key={page.id} source={page} canManage={canManage} onForms={() => onForms(page)} />
                        ))}
                    </ul>
                ) : null}
            </CardContent>
            {canManage && (needsConnection || meta.status === 'ready' || meta.status === 'active' || meta.status === 'error') ? (
                <CardFooter>
                    {needsConnection ? (
                        <Button asChild>
                            <Link to={`/w/${workspace.id}/conexiones`}>
                                {meta.status === 'not_connected' ? t('capture.ads.meta.connect') : t('capture.ads.meta.reconnect')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    ) : (
                        <Button variant={meta.pages.length === 0 ? 'default' : 'outline'} onClick={() => setAdding(true)}>
                            <Plus aria-hidden />
                            {t('capture.ads.meta.addPage')}
                        </Button>
                    )}
                </CardFooter>
            ) : null}
            {adding ? <MetaPagesDialog onClose={() => setAdding(false)} /> : null}
        </Card>
    );
}

function SourceRow({ source, canManage, onForms }: { source: LeadAdSource; canManage: boolean; onForms: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { unsubscribeMetaPage } = useLeadAdsMutations(workspace.id);
    const [confirm, setConfirm] = useState(false);
    return (
        <li className="igr:space-y-2 igr:p-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <p className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{source.name ?? source.page_id}</p>
                {/* «Recibiendo» ya lo dice la tarjeta: aquí solo sale lo que se sale de lo normal. */}
                {source.status === 'active' ? null : <Badge variant={source.status === 'error' ? 'destructive' : 'secondary'}>{t(`capture.ads.sourceStatus.${source.status}`)}</Badge>}
            </div>
            <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                {t('capture.ads.sourceStats', {
                    leads: formatNumber(source.leads_30d, workspace.locale),
                    consent: formatNumber(source.with_consent_30d, workspace.locale),
                })}
                {' · '}
                {source.last_lead_at ? t('capture.ads.lastLead', { when: formatRelative(source.last_lead_at, workspace.locale) }) : t('capture.ads.noLeadsYet')}
            </p>
            {source.last_error ? (
                <div>
                    <p className="igr:text-caption igr:text-destructive">{source.last_error}</p>
                    <GuideHelpLink card="meta" />
                </div>
            ) : null}
            {canManage ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button size="sm" variant="outline" onClick={onForms}>
                        <ListChecks aria-hidden />
                        {t('capture.ads.formsButton', { count: source.forms_mapped })}
                    </Button>
                    {source.platform === 'meta' ? (
                        <Button size="sm" variant="ghost" onClick={() => setConfirm(true)}>
                            <Unplug aria-hidden />
                            {t('capture.ads.meta.stop')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                title={t('capture.ads.meta.stopTitle', { name: source.name ?? '' })}
                description={t('capture.ads.meta.stopBody')}
                confirmLabel={t('capture.ads.meta.stop')}
                tone="danger"
                loading={unsubscribeMetaPage.isPending}
                onConfirm={() =>
                    unsubscribeMetaPage.mutate(source.id, {
                        onSuccess: () => {
                            setConfirm(false);
                            toast.info(t('capture.ads.meta.stopped'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </li>
    );
}

function MetaPagesDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const pages = useMetaPages(workspace.id, true);
    const { subscribeMetaPage } = useLeadAdsMutations(workspace.id);
    const [chosen, setChosen] = useState('');
    const list = pages.data?.data ?? [];
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('capture.ads.meta.pagesTitle')}</DialogTitle>
                    <DialogDescription>{t('capture.ads.meta.pagesBody')}</DialogDescription>
                </DialogHeader>
                <StaleLine query={pages} />
                {blockedByError(pages) ? (
                    <ErrorState error={pages.error} onRetry={() => void pages.refetch()} />
                ) : pages.isPending ? (
                    <div className="igr:space-y-2">
                        <Skeleton className="igr:h-10" />
                        <Skeleton className="igr:h-10" />
                    </div>
                ) : list.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('capture.ads.meta.noPages')}</p>
                ) : (
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:sr-only">{t('capture.ads.meta.pagesTitle')}</legend>
                        {list.map((p) => (
                            <label
                                key={p.page_id}
                                className="igr:flex igr:cursor-pointer igr:items-center igr:gap-3 igr:rounded-lg igr:border igr:p-3 igr:has-[:checked]:border-primary igr:has-[:checked]:bg-brand-soft/60"
                            >
                                <input
                                    type="radio"
                                    name="meta-page"
                                    className="igr:size-4 igr:accent-primary"
                                    value={p.page_id}
                                    disabled={p.source_id !== null}
                                    checked={chosen === p.page_id}
                                    onChange={() => setChosen(p.page_id)}
                                />
                                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{p.name}</span>
                                {p.source_id !== null ? <Badge variant="success">{t('capture.ads.meta.already')}</Badge> : null}
                            </label>
                        ))}
                    </fieldset>
                )}
                {subscribeMetaPage.isError ? <FieldError message={errorMessage(subscribeMetaPage.error, t)} /> : null}
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        disabled={chosen === ''}
                        loading={subscribeMetaPage.isPending}
                        onClick={() =>
                            subscribeMetaPage.mutate(chosen, {
                                onSuccess: () => {
                                    toast.success(t('capture.ads.meta.subscribed'));
                                    onClose();
                                },
                            })
                        }
                    >
                        {t('capture.ads.meta.subscribe')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function GoogleCard({ google, canManage, onForms }: { google: LeadAdsState['google']; canManage: boolean; onForms: (s: LeadAdSource) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { enableGoogle, disableGoogle } = useLeadAdsMutations(workspace.id);
    const [created, setCreated] = useState<GoogleWebhookCreated | null>(null);
    const [confirm, setConfirm] = useState<'rotate' | 'disable' | null>(null);
    const active = google.status === 'active';
    const generate = () =>
        enableGoogle.mutate(undefined, {
            onSuccess: (r) => {
                setConfirm(null);
                setCreated(r);
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    return (
        <Card className="igr:min-w-0">
            <PlatformHeader
                brand="google"
                name={t('capture.ads.google.name')}
                status={t(`capture.ads.google.status.${google.status}`)}
                tone={active ? 'success' : 'secondary'}
                message={google.message}
            />
            <CardContent className="igr:space-y-4 igr:empty:hidden">
                {active && google.webhook_url ? (
                    <>
                        <CopyField label={t('capture.ads.google.url')} value={google.webhook_url} mono />
                        <div>
                            <p className="igr:text-support igr:font-medium">{t('capture.ads.google.key')}</p>
                            <p className="igr:mt-1 igr:font-mono igr:text-support igr:text-muted-foreground">{google.key_hint}</p>
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('capture.ads.google.keyHelp')}</p>
                        </div>
                        <ol className="igr:list-decimal igr:space-y-1 igr:pl-5 igr:text-support igr:text-muted-foreground">
                            <li>{t('capture.ads.google.step1')}</li>
                            <li>{t('capture.ads.google.step2')}</li>
                            <li>{t('capture.ads.google.step3')}</li>
                        </ol>
                        {google.source ? (
                            <ul className="igr:rounded-lg igr:border">
                                <SourceRow source={google.source} canManage={canManage} onForms={() => google.source && onForms(google.source)} />
                            </ul>
                        ) : null}
                        {google.source?.test_received_at ? (
                            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-success">
                                <CircleCheck className="igr:size-3.5" aria-hidden />
                                {t('capture.ads.google.testReceived', { when: formatRelative(google.source.test_received_at, workspace.locale) })}
                            </p>
                        ) : null}
                    </>
                ) : null}
            </CardContent>
            {canManage ? (
                <CardFooter>
                    {active ? (
                        <>
                            <Button variant="outline" onClick={() => setConfirm('rotate')}>
                                <RotateCw aria-hidden />
                                {t('capture.ads.google.rotate')}
                            </Button>
                            <Button variant="ghost" onClick={() => setConfirm('disable')}>
                                <Power aria-hidden />
                                {t('capture.ads.google.disable')}
                            </Button>
                        </>
                    ) : (
                        <Button loading={enableGoogle.isPending} onClick={generate}>
                            <KeyRound aria-hidden />
                            {t('capture.ads.google.generate')}
                        </Button>
                    )}
                </CardFooter>
            ) : null}
            <ConfirmDialog
                open={confirm === 'rotate'}
                onOpenChange={(open) => !open && setConfirm(null)}
                title={t('capture.ads.google.rotateTitle')}
                description={t('capture.ads.google.rotateBody')}
                confirmLabel={t('capture.ads.google.rotate')}
                loading={enableGoogle.isPending}
                onConfirm={generate}
            />
            <ConfirmDialog
                open={confirm === 'disable'}
                onOpenChange={(open) => !open && setConfirm(null)}
                title={t('capture.ads.google.disableTitle')}
                description={t('capture.ads.google.disableBody')}
                confirmLabel={t('capture.ads.google.disable')}
                tone="danger"
                loading={disableGoogle.isPending}
                onConfirm={() =>
                    disableGoogle.mutate(undefined, {
                        onSuccess: () => {
                            setConfirm(null);
                            toast.info(t('capture.ads.google.disabled'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
            {created ? (
                <Dialog open onOpenChange={(open) => !open && setCreated(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{t('capture.ads.google.createdTitle')}</DialogTitle>
                            <DialogDescription>{t('capture.ads.google.createdBody')}</DialogDescription>
                        </DialogHeader>
                        <div className="igr:space-y-4">
                            {created.webhook_url ? <CopyField label={t('capture.ads.google.url')} value={created.webhook_url} mono /> : null}
                            <CopyField label={t('capture.ads.google.key')} value={created.key} mono />
                            <Callout tone="warning">{t('capture.ads.google.onlyOnce')}</Callout>
                        </div>
                        <DialogFooter>
                            <Button onClick={() => setCreated(null)}>{t('capture.ads.google.done')}</Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            ) : null}
        </Card>
    );
}

/**
 * LinkedIn (0.66.0): los formularios de clientes potenciales de LinkedIn llegan con Lead Sync. Una cuenta publicitaria se
 * prende aquí; se revisa cada 10 minutos (y al instante si LinkedIn aprobó el webhook). Cada cuenta dice cuántos leads
 * llegaron, cuándo se revisó y, si falló, por qué en palabras.
 */
function LinkedInCard({ linkedin, canManage, onForms }: { linkedin: LeadAdsState['linkedin']; canManage: boolean; onForms: (s: LeadAdSource) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { enableLinkedIn } = useLeadAdsMutations(workspace.id);
    const free = linkedinAccountsToAdd(linkedin);
    const [account, setAccount] = useState<string | null>(null);
    const chosen = account ?? linkedinDefaultAccount(linkedin);
    const needsConnection = linkedin.status === 'not_connected' || linkedin.status === 'reconnect' || linkedin.status === 'missing_permissions';
    const canAdd = (linkedin.status === 'ready' || linkedin.status === 'active' || linkedin.status === 'error') && free.length > 0;
    const tone = linkedin.status === 'active' ? 'success' : linkedin.status === 'error' ? 'destructive' : linkedin.status === 'ready' ? 'info' : needsConnection ? 'warning' : 'secondary';
    const enable = () =>
        enableLinkedIn.mutate(chosen === '' ? null : chosen, {
            onSuccess: () => {
                setAccount(null);
                toast.success(t('capture.ads.linkedin.enabled'));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    return (
        <Card className="igr:min-w-0">
            <PlatformHeader brand="linkedin" name={t('capture.ads.linkedin.name')} status={t(`capture.ads.linkedin.status.${linkedin.status}`)} tone={tone} message={linkedin.message} />
            <CardContent className="igr:space-y-4 igr:empty:hidden">
                {linkedin.accounts.length > 0 ? (
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {linkedin.accounts.map((source) => (
                            <LinkedInSourceRow key={source.id} source={source} canManage={canManage} onForms={() => onForms(source)} />
                        ))}
                    </ul>
                ) : null}
                {canManage && canAdd ? (
                    <div className="igr:space-y-1.5">
                        <label htmlFor="li-lead-account" className="igr:text-support igr:font-medium">
                            {t('capture.ads.linkedin.account')}
                        </label>
                        <Select id="li-lead-account" value={chosen} onChange={(e) => setAccount(e.target.value)}>
                            {free.map((a) => (
                                <option key={a.urn} value={a.urn}>
                                    {a.name || a.urn}
                                </option>
                            ))}
                        </Select>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('capture.ads.linkedin.accountHelp')}</p>
                    </div>
                ) : null}
            </CardContent>
            {canManage && (needsConnection || canAdd) ? (
                <CardFooter>
                    {needsConnection ? (
                        <Button asChild>
                            <Link to={`/w/${workspace.id}/conexiones?tarjeta=linkedin`}>
                                {linkedin.status === 'not_connected' ? t('capture.ads.linkedin.connect') : t('capture.ads.linkedin.reconnect')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    ) : (
                        <Button variant={linkedin.accounts.length === 0 ? 'default' : 'outline'} loading={enableLinkedIn.isPending} disabled={chosen === ''} onClick={enable}>
                            <Plus aria-hidden />
                            {t('capture.ads.linkedin.enable')}
                        </Button>
                    )}
                </CardFooter>
            ) : null}
        </Card>
    );
}

function LinkedInSourceRow({ source, canManage, onForms }: { source: LeadAdSource; canManage: boolean; onForms: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { disableLinkedIn, syncLinkedIn } = useLeadAdsMutations(workspace.id);
    const [confirm, setConfirm] = useState(false);
    const sync = linkedinSyncLine(source);
    return (
        <li className="igr:space-y-2 igr:p-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <p className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{source.name ?? source.ad_account}</p>
                {/* «Recibiendo» ya lo dice la tarjeta: aquí solo sale lo que se sale de lo normal. */}
                {source.status === 'active' ? null : <Badge variant={source.status === 'error' ? 'destructive' : 'secondary'}>{t(`capture.ads.sourceStatus.${source.status}`)}</Badge>}
            </div>
            <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                {t('capture.ads.sourceStats', {
                    leads: formatNumber(source.leads_30d, workspace.locale),
                    consent: formatNumber(source.with_consent_30d, workspace.locale),
                })}
                {' · '}
                {source.last_lead_at ? t('capture.ads.lastLead', { when: formatRelative(source.last_lead_at, workspace.locale) }) : t('capture.ads.noLeadsYet')}
            </p>
            <p className="igr:text-caption igr:text-muted-foreground">
                {sync.key === 'syncedAt'
                    ? t('capture.ads.linkedin.syncedAt', { when: formatRelative(sync.at, workspace.locale) })
                    : sync.key === 'notSynced'
                      ? t('capture.ads.linkedin.notSynced')
                      : null}
                {sync.key !== 'syncError' ? ' · ' : null}
                {sync.key !== 'syncError' ? (source.webhook === 'active' ? t('capture.ads.linkedin.webhookOn') : t('capture.ads.linkedin.webhookOff')) : null}
            </p>
            {sync.key === 'syncError' ? (
                <p className="igr:text-caption igr:text-destructive">{sync.error}</p>
            ) : source.last_error ? (
                <p className="igr:text-caption igr:text-destructive">{source.last_error}</p>
            ) : null}
            {sync.key === 'syncError' || source.last_error ? <GuideHelpLink card="linkedin" problem="page_role" /> : null}
            {canManage ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button size="sm" variant="outline" onClick={onForms}>
                        <ListChecks aria-hidden />
                        {t('capture.ads.formsButton', { count: source.forms_mapped })}
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        loading={syncLinkedIn.isPending}
                        onClick={() => syncLinkedIn.mutate(source.id, { onSuccess: () => toast.info(t('capture.ads.linkedin.syncing')), onError: (e) => toast.error(errorMessage(e, t)) })}
                    >
                        <RefreshCw aria-hidden />
                        {t('capture.ads.linkedin.syncNow')}
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => setConfirm(true)}>
                        <Unplug aria-hidden />
                        {t('capture.ads.linkedin.stop')}
                    </Button>
                </div>
            ) : null}
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                title={t('capture.ads.linkedin.stopTitle', { name: source.name ?? '' })}
                description={t('capture.ads.linkedin.stopBody')}
                confirmLabel={t('capture.ads.linkedin.stop')}
                tone="danger"
                loading={disableLinkedIn.isPending}
                onConfirm={() =>
                    disableLinkedIn.mutate(source.id, {
                        onSuccess: () => {
                            setConfirm(false);
                            toast.info(t('capture.ads.linkedin.stopped'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </li>
    );
}

const PLATFORM_FILTERS = ['all', 'meta', 'google', 'linkedin'] as const;
type PlatformFilter = (typeof PLATFORM_FILTERS)[number];

function RecentLeads() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const [platform, setPlatform] = useState<PlatformFilter>('all');
    const [status, setStatus] = useState('');
    const leads = useAdLeads(workspace.id, platform === 'all' ? '' : platform, status);
    const filtered = platform !== 'all' || status !== '';
    const rows = leads.data?.data ?? [];
    // «Guardar en una hoja» (0.90.0): la lista junta varios formularios; si hay más de uno, el asistente pregunta cuál.
    const sheet = useSaveToSheet({ subject: 'form', form: 'ad' });

    // Sin leads todavía no hay nada que filtrar: una línea que dice cuándo aparecen, no una tabla.
    if (leads.isSuccess && rows.length === 0 && !filtered) {
        return (
            <Card className="igr:mt-4">
                <EmptyState size="compact" illustration="customers" title={t('capture.ads.leads.emptyTitle')} description={t('capture.ads.leads.emptyBody')} />
            </Card>
        );
    }
    return (
        <Card className="igr:mt-4 igr:overflow-hidden">
            <CardHeading id="ultimos-leads" title={t('capture.ads.leads.title')} description={t('capture.ads.leads.help')} action={sheet.button} />
            {sheet.dialog}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:px-4 igr:pb-4 igr:sm:px-5">
                <SegmentedControl
                    size="sm"
                    label={t('capture.ads.leads.platform')}
                    value={platform}
                    onChange={setPlatform}
                    options={PLATFORM_FILTERS.map((p) => ({ value: p, label: t(`capture.ads.leads.platforms.${p}`) }))}
                />
                <Select aria-label={t('capture.ads.leads.status')} className="igr:w-auto" value={status} onChange={(e) => setStatus(e.target.value)}>
                    <option value="">{t('capture.ads.leads.anyStatus')}</option>
                    {(['processed', 'failed', 'received', 'test'] as const).map((s) => (
                        <option key={s} value={s}>
                            {t(`capture.ads.leads.statuses.${s}`)}
                        </option>
                    ))}
                </Select>
            </div>
            <StaleLine query={leads} className="igr:m-3" />
            {blockedByError(leads) ? (
                <CardContent>
                    <ErrorState error={leads.error} onRetry={() => void leads.refetch()} />
                </CardContent>
            ) : leads.isPending ? (
                <CardContent className="igr:space-y-2">
                    {[0, 1, 2].map((i) => (
                        <Skeleton key={i} className="igr:h-11" />
                    ))}
                </CardContent>
            ) : rows.length === 0 ? (
                <EmptyState size="compact" illustration="search" title={t('capture.ads.leads.emptyFiltered')} description={t('capture.ads.leads.emptyFilteredBody')} />
            ) : phone ? (
                <ul className={CARD_ROWS} aria-labelledby="ultimos-leads">
                    {rows.map((row) => (
                        <LeadItem key={row.id} row={row} />
                    ))}
                </ul>
            ) : (
                <Table>
                    <LeadsHead />
                    <TBody>
                        {rows.map((row) => (
                            <LeadRow key={row.id} row={row} />
                        ))}
                    </TBody>
                </Table>
            )}
        </Card>
    );
}

function LeadsHead() {
    const { t } = useTranslation();
    return (
        <THead>
            <TR>
                <TH>{t('capture.ads.leads.when')}</TH>
                <TH>{t('capture.ads.leads.who')}</TH>
                <TH>{t('capture.ads.leads.from')}</TH>
                <TH>{t('capture.ads.leads.consent')}</TH>
                <TH>{t('capture.ads.leads.state')}</TH>
            </TR>
        </THead>
    );
}

function whoOf(row: LeadAdLeadRow): string | null {
    return row.contact ? (row.contact.name ?? row.contact.email ?? row.contact.phone) : null;
}

const PLATFORM_BRAND: Record<LeadAdLeadRow['platform'], Brand> = { meta: 'meta', google: 'google', linkedin: 'linkedin' };

/** De dónde vino: el logo con el nombre de la red para quien no lo ve, el formulario y, debajo, la campaña y el anuncio. */
function LeadOrigin({ row }: { row: LeadAdLeadRow }) {
    const { t } = useTranslation();
    const campaign = [row.campaign.name, row.ad.name].filter((v): v is string => v !== null && v !== '').join(' · ');
    return (
        <>
            <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                <BrandGlyph brand={PLATFORM_BRAND[row.platform]} className="igr:size-3.5" />
                <span className="igr:sr-only">{t(`capture.ads.leads.platforms.${row.platform}`)}:</span>
                <span className="igr:truncate">{row.form_name ?? row.form_id ?? '—'}</span>
            </span>
            {campaign ? <span className="igr:mt-0.5 igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{campaign}</span> : null}
        </>
    );
}

/** El estado: «Procesado» es lo normal y va como texto; con color, lo que falló o está de prueba, con su motivo y el reintento. */
function LeadState({ row }: { row: LeadAdLeadRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageServices');
    const { retryLead } = useLeadAdsMutations(workspace.id);
    const status = t(`capture.ads.leads.statuses.${row.status}`);
    return (
        <>
            <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                {row.status === 'failed' ? (
                    <Badge variant="destructive">{status}</Badge>
                ) : row.status === 'test' ? (
                    <Badge variant="info">{status}</Badge>
                ) : (
                    <span className="igr:text-muted-foreground">{status}</span>
                )}
                {row.is_test && row.status !== 'test' ? <Badge variant="info">{t('capture.ads.leads.statuses.test')}</Badge> : null}
                {row.recovered ? <span className="igr:text-muted-foreground">· {t('capture.ads.leads.recovered')}</span> : null}
            </span>
            {row.error ? <p className={cn('igr:mt-1 igr:max-w-xs igr:text-caption', row.status === 'skipped' ? 'igr:text-muted-foreground' : 'igr:text-destructive')}>{row.error}</p> : null}
            {(row.warnings ?? []).map((w) => (
                <p key={w} className="igr:mt-1 igr:max-w-xs igr:text-caption igr:text-muted-foreground">
                    {w}
                </p>
            ))}
            {row.status === 'failed' && canManage ? (
                <Button
                    size="sm"
                    variant="outline"
                    className="igr:mt-1.5"
                    loading={retryLead.isPending && retryLead.variables === row.id}
                    onClick={() => retryLead.mutate(row.id, { onSuccess: () => toast.success(t('capture.ads.leads.retried')), onError: (e) => toast.error(errorMessage(e, t)) })}
                >
                    <RefreshCw aria-hidden />
                    {t('capture.ads.leads.retry')}
                </Button>
            ) : null}
        </>
    );
}

function LeadWho({ row }: { row: LeadAdLeadRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSeeLeads = useCan('useLeads');
    const who = whoOf(row);
    return (
        <>
            {who ? <span className="igr:font-medium">{who}</span> : <span className="igr:text-muted-foreground">{row.is_test ? t('capture.ads.leads.testPerson') : '—'}</span>}
            {row.lead_id && canSeeLeads ? (
                <Link to={`/w/${workspace.id}/leads?lead=${row.lead_id}`} className="igr:ml-2 igr:text-caption igr:font-medium igr:text-primary igr:hover:underline">
                    {t('capture.ads.leads.openLead')}
                </Link>
            ) : null}
        </>
    );
}

/** Un lead en el celular: quién y cuándo, de dónde vino, su permiso y su estado, sin columnas que se corten. */
function LeadItem({ row }: { row: LeadAdLeadRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <li className="igr:space-y-1.5 igr:px-4 igr:py-3 igr:text-support">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                <span className="igr:min-w-0 igr:text-body">
                    <LeadWho row={row} />
                </span>
                <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{formatRelative(row.received_at, workspace.locale)}</span>
            </div>
            <LeadOrigin row={row} />
            <ConsentBadges channels={row.consents} empty={t('capture.ads.leads.noConsent')} />
            <LeadState row={row} />
        </li>
    );
}

function LeadRow({ row }: { row: LeadAdLeadRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <TR>
            <TD className="igr:whitespace-nowrap igr:text-muted-foreground igr:tabular-nums">{formatDateTime(row.received_at, workspace.locale, workspace.timezone)}</TD>
            <TD className="igr:min-w-40">
                <LeadWho row={row} />
            </TD>
            <TD className="igr:max-w-72 igr:min-w-48">
                <LeadOrigin row={row} />
            </TD>
            <TD>
                <ConsentBadges channels={row.consents} empty={t('capture.ads.leads.noConsent')} />
            </TD>
            <TD className="igr:min-w-40">
                <LeadState row={row} />
            </TD>
        </TR>
    );
}

function FormsSheet({ source, canManage, onClose }: { source: LeadAdSource; canManage: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const forms = useLeadAdForms(workspace.id, source.id);
    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent className="igr:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{t('capture.ads.forms.title', { name: source.name ?? '' })}</SheetTitle>
                    <SheetDescription>{t('capture.ads.forms.description')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-4">
                    <StaleLine query={forms} />
                    {blockedByError(forms) ? (
                        <ErrorState error={forms.error} onRetry={() => void forms.refetch()} />
                    ) : forms.isPending ? (
                        <>
                            <Skeleton className="igr:h-40" />
                            <Skeleton className="igr:h-40" />
                        </>
                    ) : forms.data.data.length === 0 ? (
                        <p className="igr:text-support igr:text-muted-foreground">
                            {source.platform === 'google' ? t('capture.ads.forms.emptyGoogle') : source.platform === 'linkedin' ? t('capture.ads.forms.emptyLinkedIn') : t('capture.ads.forms.empty')}
                        </p>
                    ) : (
                        forms.data.data.map((form) => <FormMapping key={form.id} source={source} form={form} canManage={canManage} />)
                    )}
                </SheetBody>
            </SheetContent>
        </Sheet>
    );
}

function FormMapping({ source, form, canManage }: { source: LeadAdSource; form: LeadAdForm; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { saveFormMapping } = useLeadAdsMutations(workspace.id);
    const initial = Object.fromEntries(form.mapping.consent.map((c) => [c.key, c.channel])) as Record<string, ConsentChannel>;
    const [consent, setConsent] = useState<Record<string, ConsentChannel | ''>>(initial);
    const [service, setService] = useState(form.mapping.service_key ?? '');
    const [skip, setSkip] = useState<string[]>(form.mapping.skip ?? []);
    const optional = answerQuestions(form);
    // En Meta, las casillas personalizadas; en Google, las preguntas (una pregunta de sí o no puede dar el permiso).
    const boxes =
        form.checkboxes.length > 0
            ? form.checkboxes.map((c) => ({ key: c.key, text: c.text, preChecked: c.checked_by_default }))
            : form.questions.map((q) => ({ key: q.key, text: q.label, preChecked: false }));
    const save = () =>
        saveFormMapping.mutate(
            {
                source: source.id,
                form: form.id,
                data: {
                    consent: Object.entries(consent)
                        .filter((e): e is [string, ConsentChannel] => e[1] !== '')
                        .map(([key, channel]) => ({ key, channel })),
                    service_key: service === '' ? null : service,
                    skip,
                },
            },
            { onSuccess: () => toast.success(t('capture.ads.forms.saved')) },
        );
    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    {form.name}
                    {form.status ? <Badge variant="outline">{t(`capture.ads.formStatus.${form.status.toLowerCase()}`, { defaultValue: form.status })}</Badge> : null}
                </CardTitle>
            </CardHeader>
            <CardContent className="igr:space-y-4">
                <fieldset disabled={!canManage} className="igr:space-y-3">
                    <legend className="igr:text-support igr:font-medium">{t('capture.ads.forms.consentTitle')}</legend>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('capture.ads.forms.consentHelp')}</p>
                    {boxes.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('capture.ads.forms.noBoxes')}</p> : null}
                    {boxes.map((box) => (
                        <div key={box.key} className="igr:grid igr:gap-2 igr:sm:grid-cols-[minmax(0,1fr)_160px] igr:sm:items-center">
                            <p className="igr:text-support">
                                {box.text}
                                {box.preChecked ? <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-warning">{t('capture.ads.forms.preChecked')}</span> : null}
                            </p>
                            <Select
                                aria-label={t('capture.ads.forms.channelFor', { text: box.text })}
                                value={consent[box.key] ?? ''}
                                disabled={box.preChecked}
                                onChange={(e) => setConsent({ ...consent, [box.key]: e.target.value as ConsentChannel | '' })}
                            >
                                <option value="">{t('capture.ads.forms.noChannel')}</option>
                                {(['whatsapp', 'email', 'sms'] as const).map((c) => (
                                    <option key={c} value={c}>
                                        {t(`capture.channels.${c}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    ))}
                    {form.questions.length > 0 ? (
                        <div className="igr:space-y-1.5">
                            <label htmlFor={`svc-${form.id}`} className="igr:text-support igr:font-medium">
                                {t('capture.ads.forms.service')}
                            </label>
                            <Select id={`svc-${form.id}`} value={service} onChange={(e) => setService(e.target.value)}>
                                <option value="">{t('capture.ads.forms.noService')}</option>
                                {form.questions.map((q) => (
                                    <option key={q.key} value={q.key}>
                                        {q.label}
                                    </option>
                                ))}
                            </Select>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('capture.ads.forms.serviceHelp')}</p>
                        </div>
                    ) : null}
                    {optional.length > 0 ? (
                        <div className="igr:space-y-1.5">
                            <p className="igr:text-support igr:font-medium">{t('capture.ads.forms.keepTitle')}</p>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('capture.ads.forms.keepHelp')}</p>
                            {optional.map((q) => (
                                <label key={q.key} className="igr:flex igr:items-start igr:gap-2 igr:py-0.5 igr:text-support">
                                    <input
                                        type="checkbox"
                                        className="igr:mt-0.5 igr:size-4"
                                        checked={!skip.includes(q.key) || !!consent[q.key]}
                                        disabled={!!consent[q.key]}
                                        onChange={(e) => setSkip(e.target.checked ? skip.filter((k) => k !== q.key) : [...skip, q.key])}
                                    />
                                    <span className="igr:min-w-0">{q.label}</span>
                                </label>
                            ))}
                        </div>
                    ) : null}
                </fieldset>
                {saveFormMapping.isError && saveFormMapping.variables.form === form.id ? <FieldError message={errorMessage(saveFormMapping.error, t)} /> : null}
            </CardContent>
            {canManage ? (
                <CardFooter className="igr:flex-wrap igr:items-start igr:gap-2">
                    <Button size="sm" loading={saveFormMapping.isPending && saveFormMapping.variables.form === form.id} onClick={save}>
                        {t('capture.ads.forms.save')}
                    </Button>
                    {source.platform === 'meta' ? <RecoverLeads sourceId={source.id} form={form} /> : null}
                </CardFooter>
            ) : null}
        </Card>
    );
}
