import {
    AlertTriangle,
    ArrowLeftRight,
    CheckCircle2,
    Clock3,
    Database,
    ExternalLink,
    KeyRound,
    Pause,
    Pencil,
    Play,
    RefreshCw,
    RotateCcw,
    Target,
    Trash2,
    Unplug,
} from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { businessKind } from '@/features/flows/business';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatNumber, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type BaseConnectionInfo,
    type BaseOverview,
    type BaseSource,
    type BaseSyncRow,
    useBaseOverview,
    useConnectBase,
    useDisconnectBase,
    useRemoveBaseSync,
    useRetryBaseSync,
    useRetryWebhook,
    useRunBaseSync,
    useToggleBaseSync,
} from './api';
import { baseUrlProblem, missingGrowthId, syncProgress, type SyncState, syncState, tokenProblem, twoWayCount, visibleSources, webhookState } from './logic';
import { SOURCE_LOOK } from './look';
import { SyncEditor } from './SyncEditor';

/**
 * Imagina Base (0.64.0, modulos.md M19): conectar con la llave y llevar los clientes, los leads y los pedidos cada uno a
 * su lista, de ida y vuelta. Cada tarjeta dice a qué lista va, cuántos ya están en Base y qué necesita atención.
 */

const STATE_LOOK: Record<SyncState, { variant: 'success' | 'warning' | 'destructive' | 'info' | 'secondary'; dot: 'success' | 'warning' | 'destructive' | 'info' | 'muted' }> = {
    ok: { variant: 'success', dot: 'success' },
    syncing: { variant: 'info', dot: 'info' },
    waiting: { variant: 'warning', dot: 'warning' },
    error: { variant: 'destructive', dot: 'destructive' },
    paused: { variant: 'secondary', dot: 'muted' },
};

/** La marca de Base: la misma «B» esmeralda de la tarjeta del ecosistema. */
function BaseMark({ className }: { className?: string }) {
    return (
        <span
            aria-hidden
            className={cn(
                'igr:grid igr:size-10 igr:shrink-0 igr:place-items-center igr:rounded-xl igr:bg-emerald-500/12 igr:text-body igr:font-bold igr:text-emerald-700 igr:ring-1 igr:ring-inset igr:ring-emerald-500/25 igr:dark:text-emerald-300',
                className,
            )}
        >
            B
        </span>
    );
}

export function ImaginaBasePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const ws = workspace.id;
    const allowed = useCan('manageApi');
    const overview = useBaseOverview(ws);
    const [changingKey, setChangingKey] = useState(false);
    const [leaving, setLeaving] = useState(false);
    const [editing, setEditing] = useState<BaseSource | null>(null);
    const disconnect = useDisconnectBase(ws);
    const retryWebhook = useRetryWebhook(ws);
    const connection = overview.data?.connection ?? null;
    const sources = visibleSources(businessKind(workspace) !== 'services', overview.data?.sources ?? []);
    // El siguiente paso: la primera que falta lleva el botón lleno; las demás, con borde.
    const next = sources.find((source) => overview.data?.sources.some((s) => s.source === source && s.available && s.sync === null));

    const header = (
        <PageHeader
            title={t('imaginaBase.title')}
            description={t('imaginaBase.description')}
            breadcrumb={[{ label: t('integrations.title'), to: `/w/${ws}/integraciones` }]}
            actions={
                connection && (
                    <>
                        <Button variant="outline" asChild>
                            <a href={connection.base_url} target="_blank" rel="noopener noreferrer">
                                {t('imaginaBase.open')}
                                <ExternalLink aria-hidden />
                            </a>
                        </Button>
                        <MoreMenu label={t('imaginaBase.more')}>
                            <DropdownMenuItem
                                onSelect={() =>
                                    retryWebhook.mutate(undefined, {
                                        onSuccess: () => toast.success(t('imaginaBase.webhook.retried')),
                                        onError: (e) => toast.error(errorMessage(e, t)),
                                    })
                                }
                            >
                                <RefreshCw aria-hidden />
                                {t('imaginaBase.menu.webhook')}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => setChangingKey(true)}>
                                <KeyRound aria-hidden />
                                {t('imaginaBase.menu.changeKey')}
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem className="igr:text-destructive igr:[&_svg]:text-destructive" onSelect={() => setLeaving(true)}>
                                <Unplug aria-hidden />
                                {t('imaginaBase.menu.disconnect')}
                            </DropdownMenuItem>
                        </MoreMenu>
                    </>
                )
            }
        />
    );

    if (!allowed) {
        return (
            <>
                {header}
                <Callout tone="info" title={t('imaginaBase.noAccess')} />
            </>
        );
    }

    return (
        <>
            {header}
            <StaleLine query={overview} />
            {blockedByError(overview) ? (
                <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />
            ) : overview.isPending ? (
                <div aria-busy className="igr:space-y-4">
                    <Skeleton className="igr:h-20 igr:rounded-xl" />
                    <div className="igr:grid igr:gap-4 igr:lg:grid-cols-3">
                        <Skeleton className="igr:h-72 igr:rounded-xl" />
                        <Skeleton className="igr:h-72 igr:rounded-xl" />
                        <Skeleton className="igr:h-72 igr:rounded-xl igr:max-lg:hidden" />
                    </div>
                </div>
            ) : connection === null ? (
                <ConnectPanel ws={ws} defaultUrl={overview.data.default_url} />
            ) : (
                <div className="igr:space-y-4">
                    <ConnectionStrip connection={connection} overview={overview.data} onChangeKey={() => setChangingKey(true)} retrying={retryWebhook.isPending} onRetryWebhook={() =>
                        retryWebhook.mutate(undefined, {
                            onSuccess: () => toast.success(t('imaginaBase.webhook.retried')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    } />
                    <div className={cn('igr:grid igr:gap-4', sources.length === 3 ? 'igr:lg:grid-cols-3' : 'igr:md:grid-cols-2')}>
                        {sources.map((source) => {
                            const row = overview.data.sources.find((s) => s.source === source);
                            return (
                                <SourceCard
                                    key={source}
                                    ws={ws}
                                    source={source}
                                    available={row?.available ?? false}
                                    sync={row?.sync ?? null}
                                    hasContactsSync={overview.data.sources.some((s) => s.source === 'contacts' && s.sync !== null)}
                                    next={source === next}
                                    onEdit={() => setEditing(source)}
                                />
                            );
                        })}
                    </div>
                </div>
            )}
            {changingKey && connection && overview.data && <ChangeKeyDialog ws={ws} connection={connection} defaultUrl={overview.data.default_url} onClose={() => setChangingKey(false)} />}
            {editing && overview.data && connection && (
                <SyncEditor
                    key={editing}
                    ws={ws}
                    source={editing}
                    overview={overview.data}
                    sync={overview.data.sources.find((s) => s.source === editing)?.sync ?? null}
                    onClose={() => setEditing(null)}
                />
            )}
            <ConfirmDialog
                open={leaving}
                onOpenChange={setLeaving}
                tone="danger"
                title={t('imaginaBase.disconnect.title')}
                description={t('imaginaBase.disconnect.body')}
                confirmLabel={t('imaginaBase.disconnect.confirm')}
                loading={disconnect.isPending}
                onConfirm={() =>
                    disconnect.mutate(undefined, {
                        onSuccess: () => {
                            toast.success(t('imaginaBase.disconnect.done'));
                            setLeaving(false);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </>
    );
}

/** Sin conexión: tres pasos cortos, la llave y, si hace falta, otra dirección de Base. */
function ConnectPanel({ ws, defaultUrl }: { ws: string; defaultUrl: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
            <Card className="igr:p-4 igr:sm:p-5">
                <div className="igr:flex igr:items-start igr:gap-3">
                    <BaseMark />
                    <div className="igr:min-w-0">
                        <h2 className="igr:text-body igr:font-semibold">{t('imaginaBase.connect.title')}</h2>
                        <p className="igr:text-support igr:text-muted-foreground">{t('imaginaBase.connect.body')}</p>
                    </div>
                </div>
                <ol className="igr:mt-5 igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:text-support igr:marker:font-semibold igr:marker:text-muted-foreground">
                    {(['one', 'two', 'three'] as const).map((step) => (
                        <li key={step}>
                            {t(`imaginaBase.connect.steps.${step}`)}
                            {/* Lo que casi siempre falta va en el paso donde se elige, no en un párrafo aparte. */}
                            {step === 'two' ? <span className="igr:block igr:text-muted-foreground">{t('imaginaBase.connect.roleTip')}</span> : null}
                        </li>
                    ))}
                </ol>
                <KeyForm ws={ws} defaultUrl={defaultUrl} submitLabel={t('imaginaBase.connect.submit')} doneMessage={t('imaginaBase.connect.done')} className="igr:mt-5" />
            </Card>
            <Card className="igr:p-4 igr:sm:p-5">
                <h2 className="igr:text-body igr:font-semibold">{t('imaginaBase.connect.what.title')}</h2>
                <ul className="igr:mt-3 igr:space-y-3 igr:text-support igr:text-muted-foreground">
                    {(['one', 'two', 'three'] as const).map((k) => (
                        <li key={k} className="igr:flex igr:gap-2">
                            <CheckCircle2 aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" />
                            <span>{t(`imaginaBase.connect.what.${k}`)}</span>
                        </li>
                    ))}
                </ul>
            </Card>
        </div>
    );
}

/** La llave (y la dirección opcional): la misma forma para conectar y para cambiarla. */
function KeyForm({
    ws,
    defaultUrl,
    currentUrl,
    submitLabel,
    doneMessage,
    onDone,
    className,
}: {
    ws: string;
    defaultUrl: string;
    currentUrl?: string;
    submitLabel: string;
    doneMessage: string;
    onDone?: () => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const connect = useConnectBase(ws);
    const [token, setToken] = useState('');
    const custom = currentUrl !== undefined && currentUrl.replace(/\/+$/, '') !== defaultUrl.replace(/\/+$/, '');
    const [otherUrl, setOtherUrl] = useState(custom);
    const [url, setUrl] = useState(custom ? currentUrl : '');
    const [tried, setTried] = useState(false);
    const tokenIssue = tokenProblem(token);
    const urlIssue = otherUrl ? baseUrlProblem(url) : null;
    const server = isApiError(connect.error) ? connect.error.fieldErrors : {};

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        setTried(true);
        if (tokenIssue !== null || urlIssue !== null) return;
        connect.mutate(
            { token: token.trim(), base_url: otherUrl && url.trim() !== '' ? url.trim() : null },
            {
                onSuccess: () => {
                    toast.success(doneMessage);
                    setToken('');
                    onDone?.();
                },
            },
        );
    };

    const tokenError = (tried && tokenIssue ? t(`imaginaBase.connect.tokenProblem.${tokenIssue}`) : undefined) ?? server.token;
    const urlError = (tried && urlIssue ? t(`imaginaBase.connect.urlProblem.${urlIssue}`) : undefined) ?? server.base_url;
    const general = connect.isError && !server.token && !server.base_url ? errorMessage(connect.error, t) : null;

    return (
        <form onSubmit={submit} className={cn('igr:space-y-3', className)} noValidate>
            <div className="igr:space-y-1.5">
                <Label htmlFor="ib-token">{t('imaginaBase.connect.token')}</Label>
                <Input
                    id="ib-token"
                    type="password"
                    autoComplete="off"
                    spellCheck={false}
                    value={token}
                    onChange={(e) => setToken(e.target.value)}
                    placeholder="ib_pat_…"
                    className="igr:font-mono"
                    aria-invalid={tokenError !== undefined}
                    aria-describedby="ib-token-hint"
                />
                <p id="ib-token-hint" className="igr:text-caption igr:text-muted-foreground">
                    {t('imaginaBase.connect.tokenHint')}
                </p>
                <FieldError message={tokenError} />
            </div>
            <label className="igr:flex igr:w-fit igr:cursor-pointer igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                <input type="checkbox" checked={otherUrl} onChange={(e) => setOtherUrl(e.target.checked)} className="igr:size-4 igr:accent-primary" />
                {t('imaginaBase.connect.otherUrl')}
            </label>
            {otherUrl && (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="ib-url">{t('imaginaBase.connect.baseUrl')}</Label>
                    <Input id="ib-url" type="url" inputMode="url" value={url} onChange={(e) => setUrl(e.target.value)} placeholder={defaultUrl} aria-invalid={urlError !== undefined} />
                    <FieldError message={urlError} />
                </div>
            )}
            {general && <Callout tone="danger" title={general} />}
            <Button type="submit" loading={connect.isPending}>
                {submitLabel}
            </Button>
        </form>
    );
}

function ChangeKeyDialog({ ws, connection, defaultUrl, onClose }: { ws: string; connection: BaseConnectionInfo; defaultUrl: string; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('imaginaBase.connect.changeTitle')}</DialogTitle>
                    <DialogDescription>{t('imaginaBase.connect.changeBody')}</DialogDescription>
                </DialogHeader>
                <KeyForm
                    ws={ws}
                    defaultUrl={defaultUrl}
                    currentUrl={connection.base_url}
                    submitLabel={t('imaginaBase.connect.changeSubmit')}
                    doneMessage={t('imaginaBase.connect.changed')}
                    onDone={onClose}
                />
            </DialogContent>
        </Dialog>
    );
}

/** La conexión en una línea: la empresa, quién, la llave y si los cambios de Base llegan. */
function ConnectionStrip({
    connection,
    overview,
    onChangeKey,
    onRetryWebhook,
    retrying,
}: {
    connection: BaseConnectionInfo;
    overview: BaseOverview;
    onChangeKey: () => void;
    onRetryWebhook: () => void;
    retrying: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const hook = webhookState(
        connection,
        overview.sources.map((s) => s.sync),
    );
    const broken = connection.status === 'error';
    return (
        <div className="igr:space-y-3">
            <Card className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-3 igr:p-4">
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-3">
                    <BaseMark />
                    <div className="igr:min-w-0">
                        <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-0.5">
                            <span className="igr:truncate igr:text-body igr:font-semibold">{connection.tenant_name}</span>
                            {broken ? (
                                <Badge variant="destructive">{t('imaginaBase.state.error')}</Badge>
                            ) : (
                                <span className="igr:inline-flex igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                                    <StatusDot tone="success" />
                                    {t('integrations.ecosystem.connected')}
                                </span>
                            )}
                        </p>
                        <p className="igr:mt-0.5 igr:truncate igr:text-caption igr:text-muted-foreground">
                            {[
                                connection.connected_as ? t('imaginaBase.strip.as', { name: connection.connected_as }) : null,
                                t('imaginaBase.strip.key', { hint: connection.token_hint }),
                                connection.connected_at ? t('imaginaBase.strip.since', { date: formatDate(connection.connected_at, workspace.locale) }) : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </div>
                </div>
                {hook === 'active' && (
                    <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        <ArrowLeftRight aria-hidden className="igr:size-3.5 igr:shrink-0 igr:text-success-icon" />
                        <span>
                            {t('imaginaBase.webhook.active')}
                            {connection.webhook.last_event_at ? ` · ${t('imaginaBase.webhook.lastEvent', { when: formatRelative(connection.webhook.last_event_at, workspace.locale) })}` : null}
                        </span>
                    </p>
                )}
            </Card>
            {broken && (
                <Callout
                    tone="danger"
                    title={t('imaginaBase.error.title')}
                    action={
                        <Button size="sm" variant="outline" onClick={onChangeKey}>
                            <KeyRound aria-hidden />
                            {t('imaginaBase.error.action')}
                        </Button>
                    }
                >
                    {connection.last_error ?? t('imaginaBase.error.fallback')}
                </Callout>
            )}
            {hook === 'unavailable' && <Callout tone="warning" title={t('imaginaBase.webhook.unavailable')}>{t('imaginaBase.webhook.unavailableHelp')}</Callout>}
            {hook === 'failed' && (
                <Callout
                    tone="warning"
                    title={t('imaginaBase.webhook.failed')}
                    action={
                        <Button size="sm" variant="outline" onClick={onRetryWebhook} loading={retrying}>
                            <RefreshCw aria-hidden />
                            {t('imaginaBase.webhook.retry')}
                        </Button>
                    }
                >
                    {t('imaginaBase.webhook.failedHelp')}
                </Callout>
            )}
        </div>
    );
}

/** Una fuente (clientes, leads o pedidos): sin lista, la invitación; con lista, en qué va. */
function SourceCard({
    ws,
    source,
    available,
    sync,
    hasContactsSync,
    next,
    onEdit,
}: {
    ws: string;
    source: BaseSource;
    available: boolean;
    sync: BaseSyncRow | null;
    hasContactsSync: boolean;
    next: boolean;
    onEdit: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const look = SOURCE_LOOK[source];
    const [removing, setRemoving] = useState(false);
    const toggle = useToggleBaseSync(ws);
    const remove = useRemoveBaseSync(ws);
    const retry = useRetryBaseSync(ws);
    const run = useRunBaseSync(ws);
    const title = t(`imaginaBase.sources.${source}.title`);

    return (
        <Card data-testid={`base-source-${source}`} className={cn('igr:flex igr:flex-col igr:p-4 igr:sm:p-5', !available && 'igr:bg-muted/30')}>
            <div className="igr:flex igr:items-start igr:gap-3">
                <IconTile icon={look.icon} tone={look.tone} />
                <div className="igr:min-w-0 igr:flex-1">
                    <h2 className="igr:text-body igr:font-semibold">{title}</h2>
                    {sync ? <StateBadge sync={sync} /> : <p className="igr:text-support igr:text-muted-foreground">{t(`imaginaBase.sources.${source}.body`)}</p>}
                </div>
                {sync && (
                    <MoreMenu label={t('imaginaBase.more')} size="sm">
                        <DropdownMenuItem
                            onSelect={() =>
                                toggle.mutate(
                                    { source, enabled: !sync.enabled },
                                    {
                                        onSuccess: () => toast.success(sync.enabled ? t('imaginaBase.paused') : t('imaginaBase.resumed')),
                                        onError: (e) => toast.error(errorMessage(e, t)),
                                    },
                                )
                            }
                        >
                            {sync.enabled ? <Pause aria-hidden /> : <Play aria-hidden />}
                            {sync.enabled ? t('imaginaBase.card.pause') : t('imaginaBase.card.resume')}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem className="igr:text-destructive igr:[&_svg]:text-destructive" onSelect={() => setRemoving(true)}>
                            <Trash2 aria-hidden />
                            {t('imaginaBase.card.remove')}
                        </DropdownMenuItem>
                    </MoreMenu>
                )}
            </div>

            {!available ? (
                <div className="igr:mt-4 igr:flex igr:flex-1 igr:flex-col igr:justify-between igr:gap-3">
                    <p className="igr:text-support igr:text-muted-foreground">{t('imaginaBase.sources.leads.locked')}</p>
                    <Button variant="outline" size="sm" asChild className="igr:w-fit">
                        <Link to={`/w/${ws}/facturacion#planes`}>{t('imaginaBase.sources.leads.seePlans')}</Link>
                    </Button>
                </div>
            ) : sync === null ? (
                <div className="igr:mt-4 igr:flex igr:flex-1 igr:flex-col igr:justify-end igr:gap-3">
                    {source !== 'contacts' && !hasContactsSync && <p className="igr:text-caption igr:text-muted-foreground">{t('imaginaBase.card.needsContacts')}</p>}
                    <Button variant={next ? 'default' : 'outline'} onClick={onEdit} className="igr:w-full">
                        {t('imaginaBase.card.start')}
                    </Button>
                </div>
            ) : (
                <SyncBody ws={ws} source={source} sync={sync} locale={workspace.locale} onEdit={onEdit} onRetry={() =>
                    retry.mutate(source, {
                        onSuccess: () => toast.success(t('imaginaBase.card.retried')),
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                } retrying={retry.isPending} onRun={() =>
                    run.mutate(source, {
                        onSuccess: () => toast.success(t('imaginaBase.card.queued')),
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                } running={run.isPending} />
            )}

            <ConfirmDialog
                open={removing}
                onOpenChange={setRemoving}
                tone="danger"
                title={t('imaginaBase.remove.title', { what: title.toLowerCase() })}
                description={t('imaginaBase.remove.body', { list: sync?.list.name ?? '' })}
                confirmLabel={t('imaginaBase.remove.confirm')}
                loading={remove.isPending}
                onConfirm={() =>
                    remove.mutate(source, {
                        onSuccess: () => {
                            toast.success(t('imaginaBase.remove.done'));
                            setRemoving(false);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </Card>
    );
}

function StateBadge({ sync }: { sync: BaseSyncRow }) {
    const { t } = useTranslation();
    const state = syncState(sync);
    const look = STATE_LOOK[state];
    // Lo normal va sin color de fondo; la insignia queda para lo que pide atención.
    if (state === 'ok' || state === 'paused') {
        return (
            <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                <StatusDot tone={look.dot} />
                {t(`imaginaBase.state.${state}`)}
            </p>
        );
    }
    return (
        <Badge variant={look.variant} className="igr:mt-0.5">
            {t(`imaginaBase.state.${state}`)}
        </Badge>
    );
}

function SyncBody({
    source,
    sync,
    locale,
    onEdit,
    onRetry,
    retrying,
    onRun,
    running,
}: {
    ws: string;
    source: BaseSource;
    sync: BaseSyncRow;
    locale: string;
    onEdit: () => void;
    onRetry: () => void;
    retrying: boolean;
    onRun: () => void;
    running: boolean;
}) {
    const { t } = useTranslation();
    const state = syncState(sync);
    const pct = syncProgress(sync.counts);
    const both = twoWayCount(sync.fields);
    const scope =
        source === 'contacts' && sync.options.segment_name
            ? t('imaginaBase.card.segment', { name: sync.options.segment_name })
            : source === 'leads' && sync.options.pipeline_name
              ? t('imaginaBase.card.pipeline', { name: sync.options.pipeline_name })
              : source === 'orders' && sync.options.only_paid
                ? t('imaginaBase.card.onlyPaid')
                : null;

    return (
        <div className="igr:mt-4 igr:flex igr:flex-1 igr:flex-col">
            <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                    <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                        <Database aria-hidden className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" />
                        <span className="igr:truncate">{sync.list.name}</span>
                    </span>
                    {sync.list.url && (
                        <a
                            href={sync.list.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-primary igr:hover:underline"
                        >
                            {t('imaginaBase.card.openList')}
                            <ExternalLink aria-hidden className="igr:size-3" />
                        </a>
                    )}
                </div>
                <Progress value={pct / 100} tone={state === 'ok' ? 'success' : 'brand'} className="igr:mt-3" label={t('imaginaBase.card.progress', { linked: formatNumber(sync.counts.linked, locale), total: formatNumber(sync.counts.total, locale) })} />
                <p className="igr:mt-1.5 igr:flex igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                    <span>{t('imaginaBase.card.progress', { linked: formatNumber(sync.counts.linked, locale), total: formatNumber(sync.counts.total, locale) })}</span>
                    <span className="igr:tabular-nums">{pct} %</span>
                </p>
            </div>

            <ul className="igr:mt-3 igr:space-y-1.5 igr:text-caption igr:text-muted-foreground">
                <li className="igr:flex igr:items-center igr:gap-1.5">
                    <ArrowLeftRight aria-hidden className="igr:size-3.5 igr:shrink-0" />
                    {t('imaginaBase.card.fields', { count: sync.fields.length })}
                    {both > 0 && <> · {t('imaginaBase.card.twoWay', { count: both })}</>}
                </li>
                {scope && (
                    <li className="igr:flex igr:items-center igr:gap-1.5">
                        <Target aria-hidden className="igr:size-3.5 igr:shrink-0" />
                        {scope}
                    </li>
                )}
                {sync.create_from_base && (
                    <li className="igr:flex igr:items-center igr:gap-1.5">
                        <CheckCircle2 aria-hidden className="igr:size-3.5 igr:shrink-0" />
                        {t('imaginaBase.card.createFromBase')}
                        {sync.counts.from_base > 0 && <> · {t('imaginaBase.card.fromBase', { count: sync.counts.from_base })}</>}
                    </li>
                )}
                <li className="igr:flex igr:items-center igr:gap-1.5">
                    <Clock3 aria-hidden className="igr:size-3.5 igr:shrink-0" />
                    {sync.last_synced_at ? t('imaginaBase.card.lastSynced', { when: formatRelative(sync.last_synced_at, locale) }) : t('imaginaBase.card.never')}
                </li>
            </ul>

            {state === 'error' && sync.last_error && <Callout tone="danger" className="igr:mt-3" title={sync.last_error} />}
            {missingGrowthId(sync.fields) && (
                <p className="igr:mt-3 igr:flex igr:items-start igr:gap-1.5 igr:rounded-md igr:bg-warning-soft igr:px-2.5 igr:py-2 igr:text-caption igr:text-warning">
                    <AlertTriangle aria-hidden className="igr:mt-px igr:size-3.5 igr:shrink-0" />
                    {t('imaginaBase.card.noGrowthId')}
                </p>
            )}
            {state === 'waiting' && sync.paused_until && (
                <p className="igr:mt-3 igr:rounded-md igr:bg-warning-soft igr:px-2.5 igr:py-2 igr:text-caption igr:text-warning">
                    {t('imaginaBase.waitingHelp', { when: formatRelative(sync.paused_until, locale) })}
                </p>
            )}
            {(sync.counts.failed > 0 || sync.counts.deleted > 0) && (
                <div className="igr:mt-3 igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:rounded-md igr:border igr:border-warning-line igr:bg-warning-soft igr:px-2.5 igr:py-2">
                    <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption">
                        <AlertTriangle aria-hidden className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-warning-icon" />
                        <span>
                            {[
                                sync.counts.failed > 0 ? t('imaginaBase.card.failed', { count: sync.counts.failed }) : null,
                                sync.counts.deleted > 0 ? t('imaginaBase.card.deleted', { count: sync.counts.deleted }) : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                            {sync.counts.deleted > 0 && <span className="igr:block igr:text-muted-foreground">{t('imaginaBase.card.deletedHelp')}</span>}
                        </span>
                    </p>
                    <Button size="sm" variant="outline" onClick={onRetry} loading={retrying}>
                        <RotateCcw aria-hidden />
                        {t('imaginaBase.card.retry')}
                    </Button>
                </div>
            )}

            <div className="igr:min-h-4 igr:flex-1" aria-hidden />
            <div className="igr:flex igr:flex-wrap igr:gap-2 igr:border-t igr:pt-3">
                <Button variant="outline" size="sm" onClick={onEdit}>
                    <Pencil aria-hidden />
                    {t('imaginaBase.card.edit')}
                </Button>
                <Button variant="ghost" size="sm" onClick={onRun} loading={running} disabled={!sync.enabled}>
                    <RefreshCw aria-hidden />
                    {t('imaginaBase.card.runNow')}
                </Button>
            </div>
        </div>
    );
}
