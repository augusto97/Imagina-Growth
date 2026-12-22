import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { Callout } from '@/components/ui/callout';
import { Checkbox } from '@/components/ui/input';
import {
    type Connection,
    errorReason,
    GA4_ACKNOWLEDGEMENT,
    type GoogleAssets,
    type LinkedInAssets,
    type MetaAssets,
    type Option,
    type TikTokAssets,
    useChooseLinkedIn,
    useConnectionAssets,
    useStartConnection,
    useUseForMeasurement,
    useUseForSocial,
} from './api';
import { actionsFor, type GoogleAction } from './googleActions';
import { metaHints } from './metaPicker';
import { SelectField } from './bits';

/** Después de autorizar: elegir las cuentas que usa cada función. */
export function AssetsDialog({ connection, onClose }: { connection: Connection | null; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={connection !== null} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('connections.pick.title', { provider: connection ? t(`connections.provider.${connection.provider}.name`) : '' })}</DialogTitle>
                    <DialogDescription>{t('connections.pick.description')}</DialogDescription>
                </DialogHeader>
                {connection?.provider === 'google' ? <GooglePicker connection={connection} onDone={onClose} /> : null}
                {connection?.provider === 'meta' ? <MetaPicker connection={connection} onDone={onClose} /> : null}
                {connection?.provider === 'tiktok' ? <TikTokPicker connection={connection} onDone={onClose} /> : null}
                {connection?.provider === 'linkedin' ? <LinkedInPicker connection={connection} onDone={onClose} /> : null}
            </DialogContent>
        </Dialog>
    );
}

function Loading() {
    return (
        <div className="igr:space-y-2">
            <Skeleton className="igr:h-8" />
            <Skeleton className="igr:h-8" />
        </div>
    );
}

const opt = (list: Option[]) => list.map((o) => ({ value: o.id, label: o.name === o.id ? o.id : `${o.name} (${o.id})` }));

function useSave(onDone: () => void, quiet: (reason: string | null) => boolean = () => false) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useUseForMeasurement(workspace.id);
    return {
        save,
        run: (body: Parameters<typeof save.mutate>[0]) =>
            save.mutate(body, {
                onSuccess: () => {
                    toast.success(t('connections.pick.saved'));
                    onDone();
                },
                onError: (e) => {
                    if (quiet(errorReason(e))) return;
                    toast.error(t('connections.pick.saveError'), isApiError(e) ? e.message : undefined);
                },
            }),
    };
}

/** Google no entregó una de las listas (0.77.0): se dice cuál y por qué, y lo demás se puede elegir y guardar. */
function PartProblem({ title, message, onRetry, retrying }: { title: string; message: string; onRetry: () => void; retrying: boolean }) {
    const { t } = useTranslation();
    return (
        <Callout
            tone="warning"
            title={title}
            action={
                <Button type="button" size="sm" variant="outline" loading={retrying} onClick={onRetry}>
                    {t('common.retry')}
                </Button>
            }
        >
            {message}
        </Callout>
    );
}

function GooglePicker({ connection, onDone }: { connection: Connection; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const assets = useConnectionAssets<GoogleAssets>(workspace.id, connection.id);
    const [customer, setCustomer] = useState('');
    const [actions, setActions] = useState({ purchase: '', lead: '', lead_won: '', contact: '' });
    const [property, setProperty] = useState('');
    const [stream, setStream] = useState('');
    const chosen = assets.data?.ads_customers.find((c) => c.id === customer);
    const conversions = useConnectionAssets<{ conversion_actions: GoogleAction[] }>(
        workspace.id,
        connection.id,
        chosen ? { customer: chosen.id, ...(chosen.login_customer_id ? { login: chosen.login_customer_id } : {}) } : {},
        chosen !== undefined,
    );
    const streams = useConnectionAssets<{ streams: (Option & { measurement_id: string })[] }>(workspace.id, connection.id, { property }, property !== '');
    const [needsAck, setNeedsAck] = useState(false);
    const [ack, setAck] = useState(false);
    const { save, run } = useSave(onDone, (reason) => {
        if (reason !== GA4_ACKNOWLEDGEMENT) return false;
        setNeedsAck(true);
        return true;
    });

    if (assets.isPending) return <Loading />;
    if (assets.isError) return <ErrorState error={assets.error} onRetry={() => void assets.refetch()} />;
    const data = assets.data;
    const allActions = conversions.data?.conversion_actions ?? [];
    const problem = (part: 'ads' | 'analytics') => {
        const found = data.problems?.find((p) => p.part === part);
        return found ? (
            <PartProblem
                title={t(`connections.pick.google.${part}Problem`)}
                message={`${found.message} ${t(`connections.pick.google.${part}ProblemHelp`)}`}
                onRetry={() => void assets.refetch()}
                retrying={assets.isFetching}
            />
        ) : null;
    };
    const failed = (part: 'ads' | 'analytics') => data.problems?.some((p) => p.part === part) === true;
    const reason = (error: unknown) => (isApiError(error) ? error.message : t('errors.generic'));

    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                run({
                    id: connection.id,
                    ads_customer_id: customer || null,
                    ads_login_customer_id: chosen?.login_customer_id ?? null,
                    conversion_action_purchase: actions.purchase || null,
                    conversion_action_lead: actions.lead || null,
                    conversion_action_lead_won: actions.lead_won || null,
                    conversion_action_contact: actions.contact || null,
                    ga4_stream: stream || null,
                    ...(needsAck && stream !== '' ? { ga4_acknowledge: ack } : {}),
                });
            }}
        >
            <section className="igr:space-y-3">
                <h3 className="igr:text-[13px] igr:font-semibold">{t('connections.pick.google.ads')}</h3>
                {!data.scopes.ads || !data.scopes.data_manager ? <p className="igr:text-xs igr:text-warning">{t('connections.pick.google.missingAds')}</p> : null}
                {problem('ads') ?? (
                    <SelectField
                        id="g-customer"
                        label={t('connections.pick.google.customer')}
                        value={customer}
                        onChange={setCustomer}
                        placeholder={t('connections.pick.none')}
                        options={data.ads_customers.filter((c) => !c.manager).map((c) => ({ value: c.id, label: `${c.name} (${c.id})` }))}
                        help={data.ads_customers.length === 0 ? t('connections.pick.google.noCustomers') : undefined}
                    />
                )}
                {chosen && conversions.isError ? (
                    <PartProblem title={t('connections.pick.google.actionsProblem')} message={reason(conversions.error)} onRetry={() => void conversions.refetch()} retrying={conversions.isFetching} />
                ) : null}
                {chosen ? (
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        {(['purchase', 'lead', 'lead_won', 'contact'] as const).map((k) => {
                            const fit = actionsFor(k, allActions);
                            const missing = fit.missing ? t(k === 'lead_won' ? 'connections.pick.google.noImportAction' : 'connections.pick.google.noWebAction') : null;
                            return (
                                <SelectField
                                    key={k}
                                    id={`g-action-${k}`}
                                    label={t(`connections.pick.google.action.${k}`)}
                                    value={actions[k]}
                                    onChange={(v) => setActions({ ...actions, [k]: v })}
                                    placeholder={conversions.isPending ? t('common.loading') : t('connections.pick.none')}
                                    options={opt(fit.options)}
                                    disabled={conversions.isPending}
                                    help={missing ?? (k === 'contact' ? t('connections.pick.google.contactHelp') : undefined)}
                                />
                            );
                        })}
                    </div>
                ) : null}
            </section>
            <section className="igr:space-y-3">
                <h3 className="igr:text-[13px] igr:font-semibold">{t('connections.pick.google.analytics')}</h3>
                {!data.scopes.analytics ? <p className="igr:text-xs igr:text-warning">{t('connections.pick.google.missingAnalytics')}</p> : null}
                {problem('analytics')}
                {property !== '' && streams.isError ? (
                    <PartProblem title={t('connections.pick.google.streamsProblem')} message={reason(streams.error)} onRetry={() => void streams.refetch()} retrying={streams.isFetching} />
                ) : null}
                <div className={failed('analytics') ? 'igr:hidden' : 'igr:grid igr:gap-3 igr:sm:grid-cols-2'}>
                    <SelectField
                        id="g-property"
                        label={t('connections.pick.google.property')}
                        value={property}
                        onChange={(v) => {
                            setProperty(v);
                            setStream('');
                            setNeedsAck(false);
                            setAck(false);
                        }}
                        placeholder={t('connections.pick.none')}
                        options={data.properties.map((p) => ({ value: p.id, label: `${p.name} · ${p.account}` }))}
                    />
                    <SelectField
                        id="g-stream"
                        label={t('connections.pick.google.stream')}
                        value={stream}
                        onChange={setStream}
                        placeholder={streams.isFetching ? t('common.loading') : t('connections.pick.none')}
                        options={(streams.data?.streams ?? []).map((s) => ({ value: s.id, label: `${s.name} (${s.measurement_id})` }))}
                        disabled={property === ''}
                        help={t('connections.pick.google.streamHelp')}
                    />
                </div>
                {needsAck && stream !== '' ? (
                    <Callout tone="warning" title={t('connections.pick.google.ackTitle')}>
                        <p>{t('connections.pick.google.ackWhy')}</p>
                        <label className="igr:mt-2 igr:flex igr:items-start igr:gap-2">
                            <Checkbox className="igr:mt-0.5" checked={ack} onChange={(e) => setAck(e.target.checked)} />
                            <span>{t('connections.pick.google.ackText')}</span>
                        </label>
                    </Callout>
                ) : null}
            </section>
            <DialogFooter>
                <Button variant="outline" type="button" onClick={onDone}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending} disabled={(customer === '' && stream === '') || (needsAck && stream !== '' && !ack)}>
                    {t('connections.pick.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

function MetaPicker({ connection, onDone }: { connection: Connection; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const assets = useConnectionAssets<MetaAssets>(workspace.id, connection.id);
    const [dataset, setDataset] = useState('');
    const [account, setAccount] = useState('');
    const { save, run } = useSave(onDone);
    const social = useUseForSocial(workspace.id);
    const start = useStartConnection(workspace.id);

    if (assets.isPending) return <Loading />;
    if (assets.isError) return <ErrorState error={assets.error} onRetry={() => void assets.refetch()} />;
    const data = assets.data;
    const hints = metaHints(data);
    const reconnect = (
        <Button
            size="sm"
            variant="outline"
            loading={start.isPending}
            onClick={() => start.mutate({ provider: 'meta', returnTo: 'conexiones' }, { onError: (e) => toast.error(t('connections.toast.startError'), isApiError(e) ? e.message : undefined) })}
        >
            {t('connections.pick.meta.reconnect')}
        </Button>
    );
    const connectPage = (channel: 'messenger' | 'instagram', pageId: string) =>
        social.mutate(
            { id: connection.id, channel, page_id: pageId },
            {
                onSuccess: (r) => {
                    toast.success(t(`connections.pick.meta.${channel}Connected`));
                    if (r.data.last_error) toast.info(r.data.last_error);
                },
                onError: (e) => toast.error(t('connections.pick.saveError'), isApiError(e) ? e.message : undefined),
            },
        );

    // Messenger e Instagram primero (lo que más se conecta); los anuncios después, y sin el permiso solo el aviso (0.59.2).
    const adsBlocked = hints.adsCode === 'ads_scope' || hints.adsCode === 'ads_none_picked';
    const adsHelp =
        hints.adsCode === null
            ? null
            : hints.adsCode === 'ads_access'
              ? t('connections.pick.meta.adsAccess', { message: hints.ads ?? '' })
              : t(`connections.pick.meta.${hints.adsCode === 'ads_scope' ? 'adsScope' : 'adsNonePicked'}`);
    const adsAdminHelp = me.user.is_platform_admin && hints.adsCode !== null && hints.adsCode !== 'ads_none_picked' ? t(`connections.pick.meta.${hints.adsCode === 'ads_scope' ? 'adsScopeAdmin' : 'adsAccessAdmin'}`) : null;

    return (
        <div className="igr:space-y-5">
            <section className="igr:space-y-2">
                <h3 className="igr:text-[13px] igr:font-semibold">{t('connections.pick.meta.pages')}</h3>
                {hints.pages !== null ? (
                    <Callout tone="warning" title={t('connections.pick.meta.pagesProblem')} action={reconnect}>
                        {hints.pages}
                    </Callout>
                ) : data.pages.length === 0 ? (
                    <Callout tone="info" title={t('connections.pick.meta.noPages')} action={reconnect}>
                        {t('connections.pick.meta.noPagesHelp')}
                    </Callout>
                ) : null}
                {hints.missing.messenger.length > 0 || (data.pages.length > 0 && hints.missing.instagram.length > 0) ? (
                    <Callout tone="warning" title={t('connections.pick.meta.missingTitle')} action={data.pages.length > 0 && hints.pages === null ? reconnect : undefined}>
                        {hints.missing.messenger.length > 0
                            ? t('connections.pick.meta.missingMessenger', { scopes: hints.missing.messenger.join(', ') })
                            : t('connections.pick.meta.missingInstagram', { scopes: hints.missing.instagram.join(', ') })}
                    </Callout>
                ) : null}
                <ul className={data.pages.length === 0 ? 'igr:hidden' : 'igr:divide-y igr:rounded-md igr:border'}>
                    {data.pages.map((p) => (
                        <li key={p.id} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:p-2.5 igr:text-[13px]">
                            <span>
                                {p.name}
                                {p.instagram ? <span className="igr:text-muted-foreground"> · @{p.instagram.username ?? p.instagram.id}</span> : null}
                            </span>
                            <span className="igr:flex igr:gap-2">
                                <Button size="sm" variant="outline" loading={social.isPending} onClick={() => connectPage('messenger', p.id)}>
                                    {t('connections.pick.meta.useMessenger')}
                                </Button>
                                {p.instagram ? (
                                    <Button size="sm" variant="outline" loading={social.isPending} onClick={() => connectPage('instagram', p.id)}>
                                        {t('connections.pick.meta.useInstagram')}
                                    </Button>
                                ) : null}
                            </span>
                        </li>
                    ))}
                </ul>
                {hints.noInstagram ? <p className="igr:text-xs igr:text-muted-foreground">{t('connections.pick.meta.noInstagram')}</p> : null}
            </section>
            <form
                className="igr:space-y-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    run({ id: connection.id, dataset_id: dataset || null, ad_account_id: account || null });
                }}
            >
                <h3 className="igr:text-[13px] igr:font-semibold">{t('connections.pick.meta.ads')}</h3>
                {adsHelp !== null ? (
                    <Callout tone={adsBlocked ? 'info' : 'warning'} title={t(`connections.pick.meta.${adsBlocked ? 'adsOff' : 'adsProblem'}`)} action={adsBlocked ? reconnect : undefined}>
                        <p>{adsHelp}</p>
                        {adsAdminHelp !== null ? <p className="igr:mt-1.5">{adsAdminHelp}</p> : null}
                    </Callout>
                ) : null}
                {adsBlocked ? null : (
                    <>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <SelectField
                                id="m-dataset"
                                label={t('connections.pick.meta.dataset')}
                                value={dataset}
                                onChange={(v) => {
                                    setDataset(v);
                                    const owner = data.datasets.find((d) => d.id === v)?.ad_account_id;
                                    if (owner && account === '') setAccount(owner);
                                }}
                                placeholder={t('connections.pick.none')}
                                options={opt(data.datasets)}
                                help={data.datasets.length === 0 ? t('connections.pick.meta.noDatasets') : t('connections.pick.meta.datasetHelp')}
                            />
                            <SelectField
                                id="m-account"
                                label={t('connections.pick.meta.adAccount')}
                                value={account}
                                onChange={setAccount}
                                placeholder={t('connections.pick.none')}
                                options={opt(data.ad_accounts)}
                                help={t('connections.pick.meta.adAccountHelp')}
                            />
                        </div>
                        {/* Con una de las dos alcanza (0.77.0): se dice qué queda andando y qué falta. */}
                        <p className="igr:text-xs igr:text-muted-foreground" role="status">
                            {t(`connections.pick.meta.${(dataset === '') === (account === '') ? 'oneIsEnough' : dataset === '' ? 'onlyAccount' : 'onlyPixel'}`)}
                        </p>
                        <div className="igr:flex igr:justify-end">
                            <Button type="submit" size="sm" loading={save.isPending} disabled={dataset === '' && account === ''}>
                                {t('connections.pick.save')}
                            </Button>
                        </div>
                    </>
                )}
            </form>
            <DialogFooter>
                <Button variant="outline" onClick={onDone}>
                    {t('common.close')}
                </Button>
            </DialogFooter>
        </div>
    );
}

function TikTokPicker({ connection, onDone }: { connection: Connection; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const assets = useConnectionAssets<TikTokAssets>(workspace.id, connection.id);
    const [advertiser, setAdvertiser] = useState('');
    const [pixel, setPixel] = useState('');
    const pixels = useConnectionAssets<{ pixels: Option[] }>(workspace.id, connection.id, { advertiser }, advertiser !== '');
    const { save, run } = useSave(onDone);

    if (assets.isPending) return <Loading />;
    if (assets.isError) return <ErrorState error={assets.error} onRetry={() => void assets.refetch()} />;

    return (
        <form
            className="igr:space-y-3"
            onSubmit={(e) => {
                e.preventDefault();
                run({ id: connection.id, advertiser_id: advertiser, pixel_code: pixel });
            }}
        >
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <SelectField
                    id="t-advertiser"
                    label={t('connections.pick.tiktok.advertiser')}
                    value={advertiser}
                    onChange={(v) => {
                        setAdvertiser(v);
                        setPixel('');
                    }}
                    placeholder={t('connections.pick.none')}
                    options={opt(assets.data.advertisers)}
                />
                <SelectField
                    id="t-pixel"
                    label={t('connections.pick.tiktok.pixel')}
                    value={pixel}
                    onChange={setPixel}
                    placeholder={pixels.isFetching ? t('common.loading') : t('connections.pick.none')}
                    options={opt(pixels.data?.pixels ?? [])}
                    disabled={advertiser === ''}
                />
            </div>
            <DialogFooter>
                <Button variant="outline" type="button" onClick={onDone}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={save.isPending} disabled={advertiser === '' || pixel === ''}>
                    {t('connections.pick.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * LinkedIn (0.66.0): la cuenta publicitaria (leads de sus formularios y conversiones) y la página de empresa (para los
 * comentarios, más adelante). «Actualizar la lista» vuelve a preguntarle a LinkedIn. Si la conexión tiene la Conversions
 * API, el destino de Medición queda con esa cuenta.
 */
function LinkedInPicker({ connection, onDone }: { connection: Connection; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [refresh, setRefresh] = useState(false);
    const assets = useConnectionAssets<LinkedInAssets>(workspace.id, connection.id, refresh ? { refresh: '1' } : {});
    const [account, setAccount] = useState<string | null>(null);
    const [page, setPage] = useState<string | null>(null);
    const choose = useChooseLinkedIn(workspace.id);
    const measure = useUseForMeasurement(workspace.id);

    if (assets.isPending) return <Loading />;
    if (assets.isError) return <ErrorState error={assets.error} onRetry={() => void assets.refetch()} />;

    const data = assets.data;
    const chosenAccount = account ?? data.ad_account ?? '';
    const chosenPage = page ?? data.page ?? '';
    const missing = connection.linkedin?.missing_products ?? [];
    const conversions = connection.uses.includes('conversions');
    const save = () =>
        choose.mutate(
            { id: connection.id, ad_account: chosenAccount === '' ? null : chosenAccount, page: chosenPage === '' ? null : chosenPage },
            {
                onSuccess: () => {
                    const id = data.ad_accounts.find((a) => a.urn === chosenAccount)?.id;
                    if (!conversions || id === undefined) {
                        toast.success(t('connections.pick.saved'));
                        onDone();
                        return;
                    }
                    measure.mutate(
                        { id: connection.id, ad_account_id: id },
                        {
                            onSuccess: () => {
                                toast.success(t('connections.pick.linkedin.savedConversions'));
                                onDone();
                            },
                            onError: (e) => toast.error(t('connections.pick.saveError'), isApiError(e) ? e.message : undefined),
                        },
                    );
                },
                onError: (e) => toast.error(t('connections.pick.saveError'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                save();
            }}
        >
            {missing.length > 0 ? (
                <Callout tone="warning" title={t('connections.pick.linkedin.missingTitle')}>
                    {t('connections.pick.linkedin.missingBody', { products: missing.map((p) => p.product).join(', ') })}
                </Callout>
            ) : null}
            <div className="igr:grid igr:gap-4">
                <SelectField
                    id="li-account"
                    label={t('connections.pick.linkedin.account')}
                    value={chosenAccount}
                    onChange={setAccount}
                    placeholder={t('connections.pick.none')}
                    options={data.ad_accounts.map((a) => ({ value: a.urn, label: a.test ? `${a.name} (${a.id}) · ${t('connections.pick.linkedin.test')}` : `${a.name} (${a.id})` }))}
                    help={data.ad_accounts.length === 0 ? t('connections.pick.linkedin.noAccounts') : t('connections.pick.linkedin.accountHelp')}
                />
                <SelectField
                    id="li-page"
                    label={t('connections.pick.linkedin.page')}
                    value={chosenPage}
                    onChange={setPage}
                    placeholder={t('connections.pick.none')}
                    options={data.pages.map((p) => ({ value: p.urn, label: p.name === p.id ? p.id : `${p.name} (${p.id})` }))}
                    help={data.pages.length === 0 ? t('connections.pick.linkedin.noPages') : t('connections.pick.linkedin.pageHelp')}
                />
            </div>
            <DialogFooter className="igr:flex-col-reverse igr:flex-nowrap igr:sm:flex-row igr:sm:items-center igr:sm:justify-between">
                <Button
                    variant="ghost"
                    type="button"
                    loading={refresh && assets.isFetching}
                    onClick={() => {
                        if (refresh) void assets.refetch();
                        else setRefresh(true);
                    }}
                >
                    {t('connections.pick.linkedin.refresh')}
                </Button>
                <div className="igr:flex igr:flex-col-reverse igr:gap-2 igr:sm:flex-row">
                    <Button variant="outline" type="button" onClick={onDone}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" loading={choose.isPending || measure.isPending} disabled={chosenAccount === '' && chosenPage === ''}>
                        {t('connections.pick.save')}
                    </Button>
                </div>
            </DialogFooter>
        </form>
    );
}
