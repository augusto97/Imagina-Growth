import { Archive, CalendarClock, Copy, Monitor, MoreHorizontal, Pause, Play, Save, Smartphone, Trash2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Card, CardContent } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input, Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { SegmentedControl } from '@/components/ui/segmented';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { isoToWall, wallToIso } from '@/features/campaigns/time';
import { errorMessage } from '@/features/contacts/errors';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useOnsiteOptions, useWidget, useWidgetActions } from './api';
import { ContentEditor } from './editors/ContentEditor';
import { Field, Section } from './editors/fields';
import { ConsentEditor, CouponEditor } from './editors/OfferEditors';
import { QuizEditor } from './editors/QuizEditor';
import { StoreEditor, StoreOldPlugin } from './editors/StoreEditors';
import { TargetingEditor } from './editors/TargetingEditor';
import { WaOldPlugin } from './editors/WaButtonEditor';
import { LauncherOldPlugin } from './editors/LauncherFields';
import { WebChatEditor } from './editors/WebChatEditor';
import { KindLabel, StatusBadge } from './labels';
import { type ChatSection, SECTION_STATE } from './launcher';
import { LivePreview } from './LivePreview';
import { draftFrom, isGift, payload } from './model';
import { useAudience } from './audience';
import { describeTargeting, rulesSentence } from './rules';
import { pluginNotice } from './popup';
import { CHAT_STATES, Preview, type PreviewDevice, type PreviewState } from './Preview';
import { StatsPanel } from './StatsPanel';
import { isConversion } from './store';
import type { OnsiteOptions, WidgetDetail, WidgetDraft, WidgetKind } from './types';
import { WhereItAppears } from './WhereItAppears';
import { AutoBreadcrumbs } from '@/components/ui/page-header';

export function WidgetEditorPage() {
    const { widgetId } = useParams();
    const { workspace } = useWorkspace();
    const widget = useWidget(workspace.id, widgetId);

    if (widget.isError) return <ErrorState error={widget.error} onRetry={() => void widget.refetch()} />;
    if (widget.isPending) {
        return (
            <div className="igr:space-y-3" aria-busy>
                <Skeleton className="igr:h-8 igr:w-64" />
                <Skeleton className="igr:h-[480px]" />
            </div>
        );
    }
    return <Editor key={widget.data.id} widget={widget.data} />;
}

function Editor({ widget }: { widget: WidgetDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canManage = useCan('manageMarketing') && widget.status !== 'archived';
    // Escribirle a tu agente desde la vista previa del chat usa «Pruébalo» (configurar Conversaciones).
    const canTryChat = useCan('manageInbox');
    const options = useOnsiteOptions(workspace.id);
    const actions = useWidgetActions(workspace.id, widget.id);
    const initial = useMemo(() => draftFrom(widget), [widget]);
    const [draft, setDraft] = useState<WidgetDraft>(initial);
    // Lo guardado (o lo que cambió en el servidor) pasa a ser el nuevo punto de partida.
    const [from, setFrom] = useState(initial);
    if (from !== initial) {
        setFrom(initial);
        setDraft(initial);
    }
    const [tab, setTab] = useState(widget.status === 'draft' ? 'content' : 'stats');
    const [variant, setVariant] = useState(0);
    const [device, setDevice] = useState<PreviewDevice>('desktop');
    // El chat de la web (0.21.0): su propio editor y vista previa, sin consentimiento en un formulario ni cupón.
    const chat = widget.kind === 'web_chat';
    // Los de conversión en la tienda (0.55.0): sin campos, consentimiento ni cupón, y con su vista previa de ejemplo.
    const conversion = isConversion(widget.kind);
    // Los momentos solo son del chat: los demás widgets se usan en la vista previa como en la tienda (W1, 0.30.0).
    const [state, setState] = useState<PreviewState>('chat_home');
    // La parte del editor del chat (0.59.0): al cambiarla, la vista previa muestra su momento.
    const [chatSection, setChatSection] = useState<ChatSection>('look');
    const goSection = (next: ChatSection) => {
        setChatSection(next);
        setState(SECTION_STATE[next]);
    };
    const [confirmDelete, setConfirmDelete] = useState(false);
    const audience = useAudience();
    // Sin tienda no hay cupones (los crea WooCommerce): la pestaña solo se ve si el widget ya traía uno.
    const showCoupon = widget.kind !== 'wa_widget' && !chat && !conversion && (audience.store || widget.kind === 'spin_wheel' || (isGift(draft.coupon_config) && draft.coupon_config.enabled));
    const rules = describeTargeting(widget.kind, draft.targeting, t, options.data);
    const dirty = JSON.stringify(payload(draft)) !== JSON.stringify(payload(initial));
    const error = actions.save.error ?? actions.activate.error;
    const base = `/w/${workspace.id}/en-el-sitio`;
    const current = draft.variants[variant] ?? draft.variants[0];
    const tz = workspace.timezone;

    useEffect(() => {
        if (!dirty) return;
        const warn = (e: BeforeUnloadEvent) => e.preventDefault();
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    const save = (then?: () => void) =>
        actions.save.mutate(payload(draft), {
            onSuccess: () => {
                toast.success(t('onsite.editor.saved'));
                then?.();
            },
        });
    const activate = () =>
        dirty
            ? save(() => actions.activate.mutate(undefined, { onSuccess: () => toast.success(t('onsite.editor.activated')) }))
            : actions.activate.mutate(undefined, { onSuccess: () => toast.success(t('onsite.editor.activated')) });
    // «Fuera de horario» solo si el chat dice «en línea» según el horario (0.59.0).
    const states: PreviewState[] = chat ? CHAT_STATES.filter((st) => st !== 'chat_away' || Boolean(current?.content.status_hours)) : [];

    return (
        <>
            <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <AutoBreadcrumbs className="igr:mb-1.5" />
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        {canManage ? (
                            <Input
                                value={draft.name}
                                aria-label={t('onsite.editor.name')}
                                maxLength={160}
                                className="igr:h-8 igr:w-72 igr:text-base igr:font-semibold"
                                onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                            />
                        ) : (
                            <h1 className="igr:text-lg igr:font-semibold">{widget.name}</h1>
                        )}
                        <StatusBadge status={widget.status} live={widget.live} />
                        <KindLabel kind={widget.kind} />
                    </div>
                </div>
                {canManage ? (
                    <div className="igr:flex igr:items-center igr:gap-2">
                        <Button variant="outline" disabled={!dirty} loading={actions.save.isPending} onClick={() => save()}>
                            <Save />
                            {t('onsite.editor.save')}
                        </Button>
                        {widget.status === 'active' ? (
                            <Button variant="outline" loading={actions.pause.isPending} onClick={() => actions.pause.mutate()}>
                                <Pause />
                                {t('onsite.actions.pause')}
                            </Button>
                        ) : (
                            <Button loading={actions.activate.isPending} onClick={activate}>
                                <Play />
                                {dirty ? t('onsite.actions.saveActivate') : t('onsite.actions.activate')}
                            </Button>
                        )}
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="ghost" size="icon" aria-label={t('onsite.actions.more')}>
                                    <MoreHorizontal />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem onSelect={() => actions.duplicate.mutate(undefined, { onSuccess: (copy) => void navigate(`${base}/${copy.id}`) })}>
                                    <Copy />
                                    {t('onsite.actions.duplicate')}
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => actions.archive.mutate(undefined, { onSuccess: () => toast.info(t('onsite.editor.archived')) })}>
                                    <Archive />
                                    {t('onsite.actions.archive')}
                                </DropdownMenuItem>
                                <DropdownMenuItem className="igr:text-destructive" onSelect={() => setConfirmDelete(true)}>
                                    <Trash2 />
                                    {t('onsite.actions.delete')}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                ) : null}
            </div>
            {error ? (
                <div className="igr:mb-3">
                    <FieldError message={errorMessage(error, t)} />
                </div>
            ) : null}
            {chat ? (
                <OutdatedPlugin options={options.data} siteId={draft.site_id} />
            ) : conversion ? (
                <StoreOldPlugin options={options.data} siteId={draft.site_id} />
            ) : widget.kind !== 'wa_widget' ? (
                <OldStorePlugin kind={widget.kind} options={options.data} siteId={draft.site_id} />
            ) : (
                <WaOldPlugin options={options.data} siteId={draft.site_id} />
            )}
            {chat || widget.kind === 'wa_widget' ? <LauncherOldPlugin kind={widget.kind} design={current?.design} content={current?.content} options={options.data} siteId={draft.site_id} /> : null}
            <Callout
                tone="neutral"
                icon={CalendarClock}
                className="igr:mb-4"
                title={t('onsite.rules.title')}
                action={
                    tab !== 'targeting' ? (
                        <Button size="sm" variant="ghost" onClick={() => setTab('targeting')}>
                            {t('onsite.rules.change')}
                        </Button>
                    ) : undefined
                }
            >
                {rulesSentence(rules)}
            </Callout>
            <ConfirmDialog
                open={confirmDelete}
                onOpenChange={setConfirmDelete}
                title={t('onsite.actions.deleteTitle', { name: widget.name })}
                description={t('onsite.actions.confirmDelete')}
                confirmLabel={t('onsite.actions.delete')}
                tone="danger"
                loading={actions.remove.isPending}
                onConfirm={() =>
                    actions.remove.mutate(undefined, {
                        onSuccess: () => void navigate(base),
                        onError: (e) => {
                            setConfirmDelete(false);
                            toast.error(errorMessage(e, t));
                        },
                    })
                }
            />

            <div className={cn('igr:grid igr:gap-4', chat ? 'igr:xl:grid-cols-[minmax(0,1fr)_420px]' : 'igr:xl:grid-cols-[minmax(0,1fr)_minmax(420px,0.85fr)]')}>
                <Tabs value={tab} onValueChange={setTab} className="igr:min-w-0">
                    <TabsList className="igr:mb-3">
                        <TabsTrigger value="content">{t('onsite.editor.tabs.content')}</TabsTrigger>
                        <TabsTrigger value="targeting">{t('onsite.editor.tabs.targeting')}</TabsTrigger>
                        {widget.kind !== 'wa_widget' && !chat && !conversion ? <TabsTrigger value="consent">{t('onsite.editor.tabs.consent')}</TabsTrigger> : null}
                        {showCoupon ? (
                            <TabsTrigger value="coupon">{widget.kind === 'spin_wheel' ? t('onsite.editor.tabs.prizes') : t('onsite.editor.tabs.coupon')}</TabsTrigger>
                        ) : null}
                        {widget.kind === 'quiz' ? <TabsTrigger value="quiz">{t('onsite.editor.tabs.quiz')}</TabsTrigger> : null}
                        <TabsTrigger value="schedule">{t('onsite.editor.tabs.schedule')}</TabsTrigger>
                        <TabsTrigger value="stats">{t('onsite.editor.tabs.stats')}</TabsTrigger>
                    </TabsList>
                    <Card>
                        <CardContent className="igr:pt-5">
                            <fieldset disabled={!canManage} className="igr:min-w-0">
                                <TabsContent value="content" className="igr:pt-0">
                                    {chat ? (
                                        <WebChatEditor draft={draft} variant={variant} options={options.data} onChange={setDraft} section={chatSection} onSection={goSection} />
                                    ) : conversion ? (
                                        <StoreEditor kind={widget.kind} draft={draft} variant={variant} onChange={setDraft} onSchedule={() => setTab('schedule')} />
                                    ) : (
                                        <ContentEditor kind={widget.kind} draft={draft} variant={variant} onVariant={setVariant} onChange={setDraft} hasWhatsapp={options.data?.web_chat?.has_whatsapp} options={options.data} widgetId={widget.id} canManage={canManage} />
                                    )}
                                </TabsContent>
                                <TabsContent value="targeting" className="igr:space-y-5 igr:pt-0">
                                    <WhereItAppears kind={widget.kind} widgetId={widget.id} design={current?.design} />
                                    <TargetingEditor
                                        kind={widget.kind}
                                        store={audience.store}
                                        summary={rules}
                                        targeting={draft.targeting}
                                        options={options.data}
                                        onChange={(targeting) => setDraft({ ...draft, targeting })}
                                    />
                                </TabsContent>
                                {!chat && !conversion ? (
                                    <>
                                        <TabsContent value="consent" className="igr:pt-0">
                                            <ConsentEditor draft={draft} options={options.data} onChange={(consent_config) => setDraft({ ...draft, consent_config })} />
                                        </TabsContent>
                                        <TabsContent value="coupon" className="igr:pt-0">
                                            <CouponEditor kind={widget.kind} coupon={draft.coupon_config} onChange={(coupon_config) => setDraft({ ...draft, coupon_config })} />
                                        </TabsContent>
                                    </>
                                ) : null}
                                {draft.quiz ? (
                                    <TabsContent value="quiz" className="igr:pt-0">
                                        <QuizEditor quiz={draft.quiz} options={options.data} onChange={(quiz) => setDraft({ ...draft, quiz })} widgetId={widget.id} canManage={canManage} />
                                    </TabsContent>
                                ) : null}
                                <TabsContent value="schedule" className="igr:pt-0">
                                    <Section title={t('onsite.schedule.title')} description={t('onsite.schedule.help')}>
                                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                                            <Field label={t('onsite.schedule.starts')}>
                                                {(id) => (
                                                    <Input
                                                        id={id}
                                                        type="datetime-local"
                                                        value={isoToWall(draft.starts_at, tz)}
                                                        onChange={(e) => setDraft({ ...draft, starts_at: e.target.value ? wallToIso(e.target.value, tz) : null })}
                                                    />
                                                )}
                                            </Field>
                                            <Field label={t('onsite.schedule.ends')}>
                                                {(id) => (
                                                    <Input
                                                        id={id}
                                                        type="datetime-local"
                                                        value={isoToWall(draft.ends_at, tz)}
                                                        onChange={(e) => setDraft({ ...draft, ends_at: e.target.value ? wallToIso(e.target.value, tz) : null })}
                                                    />
                                                )}
                                            </Field>
                                            <Field label={t('onsite.schedule.site')}>
                                                {(id) => (
                                                    <Select id={id} value={draft.site_id ?? ''} onChange={(e) => setDraft({ ...draft, site_id: e.target.value || null })}>
                                                        <option value="">{t('onsite.create.allSites')}</option>
                                                        {(options.data?.sites ?? []).map((s) => (
                                                            <option key={s.id} value={s.id}>
                                                                {s.name}
                                                            </option>
                                                        ))}
                                                    </Select>
                                                )}
                                            </Field>
                                            <Field label={t('onsite.schedule.priority')} help={t('onsite.schedule.priorityHelp')}>
                                                {(id) => (
                                                    <Input
                                                        id={id}
                                                        type="number"
                                                        min={0}
                                                        max={1000}
                                                        value={draft.priority}
                                                        onChange={(e) => setDraft({ ...draft, priority: Number(e.target.value) })}
                                                    />
                                                )}
                                            </Field>
                                        </div>
                                        <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.schedule.timezone', { tz })}</p>
                                    </Section>
                                </TabsContent>
                            </fieldset>
                            <TabsContent value="stats" className="igr:pt-0">
                                <StatsPanel widget={widget} />
                            </TabsContent>
                        </CardContent>
                    </Card>
                </Tabs>

                {current ? (
                    <aside className="igr:space-y-2 igr:xl:sticky igr:xl:top-4 igr:xl:self-start" aria-label={t('onsite.preview.title')}>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                            <p className="igr:text-[13px] igr:font-medium">{t('onsite.preview.title')}</p>
                            <div className="igr:flex igr:items-center igr:gap-1">
                                {draft.variants.length > 1 ? (
                                    <Select
                                        aria-label={t('onsite.preview.variant')}
                                        value={variant}
                                        onChange={(e) => setVariant(Number(e.target.value))}
                                        className="igr:h-8 igr:w-auto"
                                    >
                                        {draft.variants.map((v, i) => (
                                            <option key={v.key} value={i}>
                                                {t('onsite.editor.variants.name', { key: v.key.toUpperCase() })}
                                            </option>
                                        ))}
                                    </Select>
                                ) : null}
                                {states.length > 1 ? (
                                    <Select
                                        aria-label={t('onsite.preview.state')}
                                        value={state}
                                        onChange={(e) => setState(e.target.value as PreviewState)}
                                        className="igr:h-8 igr:w-auto"
                                    >
                                        {states.map((s) => (
                                            <option key={s} value={s}>
                                                {s === 'chat_away' ? t('onsiteLauncher.previewAway') : t(`onsite.preview.states.${s}`)}
                                            </option>
                                        ))}
                                    </Select>
                                ) : null}
                                <SegmentedControl
                                    iconOnly
                                    label={t('onsite.preview.device')}
                                    value={device}
                                    onChange={setDevice}
                                    options={[
                                        { value: 'desktop', label: t('onsite.devices.desktop'), icon: Monitor },
                                        { value: 'mobile', label: t('onsite.devices.mobile'), icon: Smartphone },
                                    ]}
                                />
                            </div>
                        </div>
                        {chat ? (
                            <>
                                <Preview
                                    kind={widget.kind}
                                    design={current.design}
                                    content={current.content}
                                    channels={draft.consent_config.channels}
                                    coupon={draft.coupon_config}
                                    quiz={draft.quiz}
                                    options={options.data}
                                    device={device}
                                    state={states.includes(state) ? state : 'chat_home'}
                                    chat={{ agentName: options.data?.web_chat?.agent_name || workspace.name, live: true }}
                                />
                                <p className="igr:text-xs igr:text-muted-foreground">{t(canTryChat ? 'onsite.preview.noteChat' : 'onsite.preview.noteChatNoTry')}</p>
                            </>
                        ) : conversion ? (
                            <Preview
                                kind={widget.kind}
                                design={current.design}
                                content={current.content}
                                channels={draft.consent_config.channels}
                                coupon={draft.coupon_config}
                                quiz={draft.quiz}
                                options={options.data}
                                device={device}
                                state="chat_home"
                                store={{ endsAt: draft.ends_at, siteId: draft.site_id }}
                            />
                        ) : (
                            <LivePreview widgetId={widget.id} kind={widget.kind} draft={draft} variant={variant} device={device} options={options.data} />
                        )}
                    </aside>
                ) : null}
            </div>
        </>
    );
}

/**
 * El chat llega con el plugin 0.1.6 (docs/diseno/chat-web.md §3.5): los sitios con uno anterior no lo muestran. Con un
 * sitio elegido solo cuenta ese; para todos los sitios, cualquiera desactualizado. Desde la 0.26.0 (§7.8), los sitios con
 * el 0.1.6 o el 0.1.7 muestran el chat de antes: un aviso más suave con el mismo botón de descarga.
 */
/**
 * Los widgets de la tienda de la 0.26.1 (clic en un elemento, barra que no tapa el menú, colores de la marca) llegan con
 * el plugin 0.1.9; el popup de la 0.30.0 («No, gracias», hoja inferior, aplicar al carrito, «Recíbelo por WhatsApp»),
 * con el 0.1.10 (`pluginNotice`).
 */
function OldStorePlugin({ kind, options, siteId }: { kind: WidgetKind; options: OnsiteOptions | undefined; siteId: string | null }) {
    const { t } = useTranslation();
    const notice = pluginNotice(kind, options, siteId);
    if (!notice) return null;
    const sites = notice.sites;
    const key = notice.popup ? 'onsite.popupPlugin' : 'onsite.storePlugin';
    return (
        <Callout tone="info" className="igr:mb-4" title={t(`${key}.title`, { version: notice.plugin })} action={<PluginDownloadButton size="sm" />}>
            <p>{t(`${key}.body`, { count: sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {sites.map((s) => (
                    <li key={s.id}>{s.plugin_version ? t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version }) : t('onsite.webChat.outdated.siteUnknown', { name: s.name })}</li>
                ))}
            </ul>
        </Callout>
    );
}

function OutdatedPlugin({ options, siteId }: { options: OnsiteOptions | undefined; siteId: string | null }) {
    const { t } = useTranslation();
    const info = options?.web_chat;
    const mine = (s: { id: string }) => siteId === null || s.id === siteId;
    const sites = (info?.outdated_sites ?? []).filter(mine);
    const old = (info?.old_chat_sites ?? []).filter(mine);
    const noMedia = (info?.no_media_sites ?? []).filter(mine);
    if (!info) return null;
    if (sites.length === 0 && old.length === 0 && noMedia.length > 0) {
        return (
            <Callout tone="info" className="igr:mb-4" title={t('onsite.webChat.noMedia.title', { version: info.media_plugin })} action={<PluginDownloadButton size="sm" />}>
                <p>{t('onsite.webChat.noMedia.body', { count: noMedia.length })}</p>
                <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                    {noMedia.map((s) => (
                        <li key={s.id}>{t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version })}</li>
                    ))}
                </ul>
            </Callout>
        );
    }
    if (sites.length === 0 && old.length > 0) {
        return (
            <Callout tone="info" className="igr:mb-4" title={t('onsite.webChat.oldChat.title', { version: info.redesign_plugin })} action={<PluginDownloadButton size="sm" />}>
                <p>{t('onsite.webChat.oldChat.body', { count: old.length })}</p>
                <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                    {old.map((s) => (
                        <li key={s.id}>{t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version })}</li>
                    ))}
                </ul>
            </Callout>
        );
    }
    if (sites.length === 0) return null;
    return (
        <Callout tone="warning" className="igr:mb-4" title={t('onsite.webChat.outdated.title', { version: info.min_plugin })} action={<PluginDownloadButton size="sm" />}>
            <p>{t('onsite.webChat.outdated.body', { count: sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {sites.map((s) => (
                    <li key={s.id}>{s.plugin_version ? t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version }) : t('onsite.webChat.outdated.siteUnknown', { name: s.name })}</li>
                ))}
            </ul>
        </Callout>
    );
}
