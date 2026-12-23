import { ArrowRight, BellRing, Clock, Cookie, Gauge, ShieldCheck, ShoppingBag, Smartphone, Workflow, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { LockedState } from '@/components/ui/locked-state';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { usePushOverview, useSavePushSettings } from './api';
import { CountedField } from './PushFields';
import { NotificationPreviewPanel, StorePushPreview, type StoreScene } from './PushPreview';
import {
    clickRate,
    hasPushActivity,
    limitsOf,
    newTotal,
    pluginOf,
    PROMPT_FIELDS,
    promptLimit,
    promptProblems,
    rateLimitedRecently,
    serverFieldErrors,
    settingsBody,
    settingsDirty,
    settingsOf,
    statsOf,
    type PromptField,
    type PushLimits,
    type PushOverview,
    type PushSettings,
    type PushStats,
} from './push';

/**
 * «Avisos del navegador» (0.57.0, En tu web): el interruptor, dónde se pregunta (la tarjeta del carrito y el botón de
 * «Avísame»), los textos de la tarjeta con su vista previa, lo que hay que saber (iPhone, el límite de Chrome), las
 * cifras de 30 días y los avisos de un plugin anterior o de un navegador que frenó los envíos. Ver: cualquiera que
 * entra; cambiar: quien administra el marketing (`GET|PUT onsite/push`).
 */
export function PushPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const overview = usePushOverview(workspace.id);

    return (
        <>
            <PageHeader title={t('webPush.title')} description={t('webPush.description')} />
            <StaleLine query={overview} />
            {blockedByError(overview) ? (
                <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />
            ) : overview.isPending ? (
                <div className="igr:space-y-5" aria-busy="true">
                    <Skeleton className="igr:h-24 igr:rounded-xl" />
                    <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                        <Skeleton className="igr:h-96 igr:rounded-xl" />
                        <Skeleton className="igr:h-96 igr:rounded-xl" />
                    </div>
                </div>
            ) : (
                <PushContent data={overview.data} />
            )}
        </>
    );
}

function PushContent({ data }: { data: PushOverview }) {
    const { workspace } = useWorkspace();
    if (!data.available) {
        return <Unavailable reason={data.unavailable_reason} />;
    }
    const limits = limitsOf(data.limits);
    const stats = statsOf(data.stats, workspace.currency);
    const saved = settingsOf(data.settings);
    const plugin = pluginOf(data.plugin);

    return (
        <div className="igr:space-y-4">
            <RateLimitNotice at={stats.rate_limited_at} />
            {plugin.old_sites.length > 0 ? <OldPluginNotice version={plugin.min} sites={plugin.old_sites} /> : null}
            <Stats stats={stats} />
            {/* La respuesta de guardar reemplaza los datos: el formulario vuelve a partir de lo que quedó en el hub. */}
            <SettingsForm key={JSON.stringify(saved)} saved={saved} limits={limits} />
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-2">
                <Notes limits={limits} />
                <WhereUsed />
            </div>
        </div>
    );
}

/** Sin tienda o fuera del plan: qué hace y qué le falta (el mismo bloqueo que enseña de las demás pantallas). */
function Unavailable({ reason }: { reason: PushOverview['unavailable_reason'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canBill = useCan('manageBilling');
    if (reason === 'plan') {
        return (
            <LockedState
                variant="plan"
                planName={workspace.upgrade_plans?.onsite ?? null}
                title={t('webPush.unavailable.plan.title')}
                description={t('webPush.unavailable.plan.body')}
                action={
                    canBill ? (
                        <Button asChild variant="brand" size="lg">
                            <Link to={`/w/${workspace.id}/facturacion`}>
                                {t('ui.locked.plan.action')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    ) : undefined
                }
                note={canBill ? undefined : t('webPush.unavailable.askAdmin')}
            />
        );
    }
    return <LockedState illustration="web" title={t('webPush.unavailable.no_store.title')} description={t('webPush.unavailable.no_store.body')} />;
}

function RateLimitNotice({ at }: { at: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (!rateLimitedRecently(at)) return null;
    return (
        <Callout tone="warning" title={t('webPush.rateLimited.title')}>
            {t('webPush.rateLimited.body', { date: formatDateTime(at, workspace.locale, workspace.timezone) })}
        </Callout>
    );
}

/** Los sitios con un plugin anterior a la 0.1.20 no traen el service worker ni la tarjeta: el aviso con la descarga. */
function OldPluginNotice({ version, sites }: { version: string; sites: PushOverview['plugin']['old_sites'] }) {
    const { t } = useTranslation();
    return (
        <Callout tone="info" title={t('webPush.plugin.title', { version })} action={<PluginDownloadButton size="sm" />}>
            <p>{t('webPush.plugin.body', { count: sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {sites.map((s) => (
                    <li key={s.id}>{s.plugin_version ? t('webPush.plugin.site', { name: s.name, version: s.plugin_version }) : t('webPush.plugin.siteUnknown', { name: s.name })}</li>
                ))}
            </ul>
        </Callout>
    );
}

function Stats({ stats }: { stats: PushStats }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (v: number) => formatNumber(v, workspace.locale);
    const rate = clickRate(stats);
    if (!hasPushActivity(stats)) {
        // Sin suscritos ni avisos en el periodo: una sola explicación en lugar de cuatro ceros (0.61.0).
        return (
            <section aria-labelledby="push-stats" className="igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:bg-muted/60 igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                <BellRing className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                <p>
                    <span id="push-stats" className="igr:font-medium igr:text-foreground">
                        {t('webPush.stats.title', { days: stats.days })}:
                    </span>{' '}
                    {t('webPush.stats.none')}
                </p>
            </section>
        );
    }
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('webPush.stats.title', { days: stats.days })} />
            <FigureStrip bleed label={t('webPush.stats.title', { days: stats.days })}>
                <FigureItem
                    size="lg"
                    label={t('webPush.stats.active')}
                    value={n(stats.active)}
                    hint={t('webPush.stats.activeHint', { count: newTotal(stats) })}
                    help={t('webPush.stats.activeHelp', { cart: n(stats.new.cart), watch: n(stats.new.watch) })}
                />
                <FigureItem
                    size="lg"
                    label={t('webPush.stats.sent')}
                    value={n(stats.sent)}
                    hint={t('webPush.stats.sentHint', { unsubscribed: n(stats.unsubscribed), expired: n(stats.expired) })}
                    help={t('webPush.stats.sentHelp')}
                />
                <FigureItem
                    size="lg"
                    label={t('webPush.stats.clicked')}
                    value={n(stats.clicked)}
                    hint={rate === null ? undefined : t('webPush.stats.clickedHint', { rate: formatPercent(rate, workspace.locale, 1) })}
                />
                <FigureItem
                    size="lg"
                    label={t('webPush.stats.sales')}
                    value={formatMoney(stats.sales.amount, stats.sales.currency, workspace.locale)}
                    hint={t('webPush.stats.salesHint', { count: stats.sales.count })}
                    help={t('webPush.stats.salesHelp')}
                />
            </FigureStrip>
        </Card>
    );
}

function SettingsForm({ saved, limits }: { saved: PushSettings; limits: PushLimits }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const save = useSavePushSettings(workspace.id);
    const [draft, setDraft] = useState<PushSettings>(saved);
    const [serverErrors, setServerErrors] = useState<Partial<Record<PromptField | 'enabled' | 'ask', string>>>({});
    const problems = promptProblems(draft.prompt, limits);
    const dirty = settingsDirty(draft, saved);
    const blocked = Object.keys(problems).length > 0;
    const disabled = !canManage || save.isPending;

    const setPrompt = (field: PromptField, value: string) => {
        setDraft((d) => ({ ...d, prompt: { ...d.prompt, [field]: value } }));
        setServerErrors((e) => ({ ...e, [field]: undefined }));
    };
    const fieldError = (field: PromptField): string | null => {
        const p = problems[field];
        if (p) return p.problem === 'required' ? t('webPush.prompt.required') : t('webPush.prompt.tooLong', { max: p.max });
        return serverErrors[field] ?? null;
    };
    const submit = () =>
        save.mutate(settingsBody(draft), {
            onSuccess: () => toast.success(t('webPush.settings.saved')),
            onError: (error) => {
                if (isApiError(error, 'validation')) setServerErrors(serverFieldErrors(error.fieldErrors));
                toast.error(errorMessage(error, t));
            },
        });
    useUnsaved(canManage && dirty, blocked ? undefined : submit);

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle>{t('webPush.settings.title')}</CardTitle>
                </CardHeader>
                <CardContent className="igr:space-y-6">
                    <Switch
                        checked={draft.enabled}
                        onCheckedChange={(enabled) => setDraft((d) => ({ ...d, enabled }))}
                        disabled={disabled}
                        label={t('webPush.enabled.label')}
                        description={t(draft.enabled ? 'webPush.enabled.on' : 'webPush.enabled.off')}
                    />
                    <fieldset className="igr:space-y-3">
                        <legend className="igr:text-support igr:font-medium">{t('webPush.ask.title')}</legend>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('webPush.ask.help')}</p>
                        <Switch
                            size="sm"
                            checked={draft.ask.cart}
                            onCheckedChange={(cart) => setDraft((d) => ({ ...d, ask: { ...d.ask, cart } }))}
                            disabled={disabled}
                            label={t('webPush.ask.cart')}
                            description={t('webPush.ask.cartHelp')}
                        />
                        <Switch
                            size="sm"
                            checked={draft.ask.watch}
                            onCheckedChange={(watch) => setDraft((d) => ({ ...d, ask: { ...d.ask, watch } }))}
                            disabled={disabled}
                            label={t('webPush.ask.watch')}
                            description={t('webPush.ask.watchHelp')}
                        />
                        {draft.enabled && !draft.ask.cart && !draft.ask.watch ? <Callout tone="warning">{t('webPush.ask.none')}</Callout> : null}
                        {serverErrors.ask ? <p className="igr:text-caption igr:text-destructive">{serverErrors.ask}</p> : null}
                    </fieldset>
                    <fieldset className="igr:space-y-3">
                        <legend className="igr:text-support igr:font-medium">{t('webPush.prompt.title')}</legend>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('webPush.prompt.help')}</p>
                        {PROMPT_FIELDS.filter((f) => f === 'title' || f === 'body').map((field) => (
                            <CountedField
                                key={field}
                                id={`push-prompt-${field}`}
                                label={t(`webPush.prompt.fields.${field}`)}
                                value={draft.prompt[field]}
                                max={promptLimit(field, limits)}
                                multiline={field === 'body'}
                                disabled={disabled}
                                error={fieldError(field)}
                                onChange={(v) => setPrompt(field, v)}
                            />
                        ))}
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            {(['accept', 'dismiss'] as const).map((field) => (
                                <CountedField
                                    key={field}
                                    id={`push-prompt-${field}`}
                                    label={t(`webPush.prompt.fields.${field}`)}
                                    value={draft.prompt[field]}
                                    max={promptLimit(field, limits)}
                                    disabled={disabled}
                                    error={fieldError(field)}
                                    onChange={(v) => setPrompt(field, v)}
                                />
                            ))}
                        </div>
                    </fieldset>
                    {canManage ? null : <p className="igr:text-caption igr:text-muted-foreground">{t('webPush.settings.readOnly')}</p>}
                </CardContent>
                {canManage ? (
                    <SaveBar
                        dirty={dirty}
                        saving={save.isPending}
                        onSave={submit}
                        onDiscard={() => {
                            setDraft(saved);
                            setServerErrors({});
                        }}
                        disabled={blocked}
                        className="igr:mx-3 igr:mt-0 igr:mb-3"
                    />
                ) : null}
            </Card>
            <PreviewCard draft={draft} />
        </div>
    );
}

function PreviewCard({ draft }: { draft: PushSettings }) {
    const { t } = useTranslation();
    const scenes = (['cart', 'watch'] as const).filter((s) => draft.ask[s]);
    const [picked, setPicked] = useState<StoreScene>('cart');
    const scene = scenes.includes(picked) ? picked : scenes[0];

    return (
        <Card className="igr:lg:sticky igr:lg:top-4">
            <CardHeader>
                <CardTitle>{t('webPush.preview.title')}</CardTitle>
                <CardDescription>{t('webPush.preview.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-5">
                {scene === undefined ? (
                    <Callout tone="neutral">{t('webPush.preview.noScene')}</Callout>
                ) : (
                    <div className="igr:space-y-3">
                        {scenes.length > 1 ? (
                            <SegmentedControl
                                size="sm"
                                label={t('webPush.preview.scene')}
                                value={scene}
                                onChange={setPicked}
                                options={scenes.map((s) => ({ value: s, label: t(`webPush.preview.scenes.${s}`) }))}
                            />
                        ) : null}
                        <StorePushPreview scene={scene} prompt={draft.prompt} />
                    </div>
                )}
                <div className="igr:space-y-2">
                    <h3 className="igr:text-support igr:font-medium">{t('webPush.preview.notification')}</h3>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('webPush.preview.notificationHelp')}</p>
                    <NotificationPreviewPanel title={t('webPush.sample.cartTitle')} body={t('webPush.sample.cartBody', { business: '{{ tienda.nombre }}' })} />
                </div>
            </CardContent>
        </Card>
    );
}

function Notes({ limits }: { limits: PushLimits }) {
    const { t } = useTranslation();
    const items: { key: string; icon: LucideIcon; text: string }[] = [
        { key: 'iphone', icon: Smartphone, text: t('webPush.notes.iphone') },
        { key: 'frequency', icon: Gauge, text: t('webPush.notes.frequency', { count: limits.per_day, perWeek: limits.per_week }) },
        { key: 'legal', icon: Clock, text: t('webPush.notes.legal') },
        { key: 'consent', icon: Cookie, text: t('webPush.notes.consent') },
        { key: 'privacy', icon: ShieldCheck, text: t('webPush.notes.privacy') },
    ];
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('webPush.notes.title')}</CardTitle>
            </CardHeader>
            <CardContent>
                <ul className="igr:space-y-3">
                    {items.map(({ key, icon: Icon, text }) => (
                        <li key={key} data-push-note={key} className="igr:flex igr:gap-2.5 igr:text-support">
                            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span>{text}</span>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function WhereUsed() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const base = `/w/${workspace.id}`;
    const rows: { key: 'cart' | 'watch' | 'flows'; icon: LucideIcon; to: string }[] = [
        { key: 'cart', icon: ShoppingBag, to: `${base}/flujos?tab=biblioteca` },
        { key: 'watch', icon: BellRing, to: `${base}/en-el-sitio/avisos` },
        { key: 'flows', icon: Workflow, to: `${base}/flujos` },
    ];
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('webPush.where.title')}</CardTitle>
            </CardHeader>
            <CardContent>
                <ul className="igr:divide-y">
                    {rows.map(({ key, icon: Icon, to }) => (
                        <li key={key} className="igr:flex igr:items-start igr:gap-3 igr:py-3 igr:first:pt-0 igr:last:pb-0">
                            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-support igr:font-medium">{t(`webPush.where.${key}`)}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">{t(`webPush.where.${key}Help`)}</p>
                            </div>
                            <Button asChild variant="ghost" size="sm">
                                <Link to={to} aria-label={`${t('webPush.where.open')}: ${t(`webPush.where.${key}`)}`}>
                                    {t('webPush.where.open')}
                                </Link>
                            </Button>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}
