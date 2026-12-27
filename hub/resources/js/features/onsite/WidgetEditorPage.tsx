import { Archive, Copy, Monitor, MoreHorizontal, Pause, Play, Smartphone, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams, useSearchParams } from 'react-router';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Card } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input, Select } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { SegmentedControl } from '@/components/ui/segmented';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { CarryItem, CarryNotice } from '@/features/agency-rollout/Carry';
import { errorMessage } from '@/features/contacts/errors';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { sayActivated } from './activated';
import { useOnsiteOptions, useWidget, useWidgetActions } from './api';
import { ContentEditor } from './editors/ContentEditor';
import { DesignEditor } from './editors/DesignEditor';
import { ConsentEditor, CouponEditor } from './editors/OfferEditors';
import { PluginNotice } from './editors/PluginNotice';
import { QuizEditor } from './editors/QuizEditor';
import { ScheduleEditor } from './editors/ScheduleEditor';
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
import { describeTargeting } from './rules';
import { pluginNotice } from './popup';
import { CHAT_STATES, Preview, type PreviewDevice, type PreviewState } from './Preview';
import { StatsPanel } from './StatsPanel';
import { isConversion } from './store';
import type { OnsiteOptions, WidgetContent, WidgetDetail, WidgetDraft, WidgetKind } from './types';
import { waOldSites } from './waButton';
import { LeftOutNotice } from './LeftOutNotice';
import { couponsWork, leftOut } from './webs';
import { WhereItAppears } from './WhereItAppears';
import { MissingOrError } from './Missing';
import { SaveError } from './SaveError';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { blockedByError } from '@/lib/staleQuery';

export function WidgetEditorPage() {
    const { t } = useTranslation();
    const { widgetId } = useParams();
    const { workspace } = useWorkspace();
    const widget = useWidget(workspace.id, widgetId);

    if (blockedByError(widget)) {
        return (
            <>
                <AutoBreadcrumbs />
                <MissingOrError
                    error={widget.error}
                    onRetry={() => void widget.refetch()}
                    title={t('onsite.missing.title')}
                    description={t('onsite.missing.description')}
                    back={`/w/${workspace.id}/en-el-sitio`}
                    backLabel={t('onsite.missing.back')}
                />
            </>
        );
    }
    if (widget.isPending) {
        return (
            <div className="igr:space-y-3" aria-busy>
                <Skeleton className="igr:h-8 igr:w-64" />
                <Skeleton className="igr:h-[480px] igr:rounded-xl" />
            </div>
        );
    }
    return (
        <>
            <StaleLine query={widget} />
            <Editor key={widget.data.id} widget={widget.data} />
        </>
    );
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
    // El enlace a una parte del chat (`?parte=quien`, desde «Acciones» en la bandeja, 0.90.0) la abre de una vez.
    const [params] = useSearchParams();
    const linked = widget.kind === 'web_chat' && params.get('parte') === 'quien' ? 'who' : null;
    const [tab, setTab] = useState(widget.status === 'draft' || linked !== null ? 'content' : 'stats');
    const [variant, setVariant] = useState(0);
    // En el celular la vista previa abre en celular: la página de computador saldría en miniatura (0.84.0).
    const phone = useMedia(PHONE_QUERY);
    const [picked, setDevice] = useState<PreviewDevice | null>(null);
    const device = picked ?? (phone ? 'mobile' : 'desktop');
    // El chat de la web (0.21.0): su propio editor y vista previa, sin consentimiento en un formulario ni cupón.
    const chat = widget.kind === 'web_chat';
    // Los de conversión en la tienda (0.55.0): sin campos, consentimiento ni cupón, y con su vista previa de ejemplo.
    const conversion = isConversion(widget.kind);
    // Los momentos solo son del chat: los demás widgets se usan en la vista previa como en la tienda (W1, 0.30.0).
    const [state, setState] = useState<PreviewState>(linked !== null ? SECTION_STATE[linked] : 'chat_home');
    // La parte del editor del chat (0.59.0): al cambiarla, la vista previa muestra su momento.
    const [chatSection, setChatSection] = useState<ChatSection>(linked ?? 'look');
    const goSection = (next: ChatSection) => {
        setChatSection(next);
        setState(SECTION_STATE[next]);
    };
    const [confirmDelete, setConfirmDelete] = useState(false);
    const audience = useAudience();
    // Sin una web que cree cupones (0.95.0: la tienda con WooCommerce y nuestro plugin), la pestaña solo se ve si el widget ya traía uno.
    const giving = widget.kind === 'spin_wheel' || (isGift(draft.coupon_config) && draft.coupon_config.enabled);
    const showCoupon = widget.kind !== 'wa_widget' && !chat && !conversion && ((audience.store && (!options.data || couponsWork(options.data))) || giving);
    const out = leftOut(options.data, widget.kind, draft.site_id, giving);
    const rules = describeTargeting(widget.kind, draft.targeting, t, options.data);
    const dirty = JSON.stringify(payload(draft)) !== JSON.stringify(payload(initial));
    const error = actions.save.error ?? actions.activate.error;
    const base = `/w/${workspace.id}/en-el-sitio`;
    const current = draft.variants[variant] ?? draft.variants[0];
    // Diseño en su pestaña (0.59.0): el chat y el botón de WhatsApp tienen su propio editor; los de conversión, el suyo corto.
    const designTab = !chat && !conversion && widget.kind !== 'wa_widget';

    const save = (then?: () => void) =>
        actions.save.mutate(payload(draft), {
            onSuccess: () => {
                toast.success(t('onsite.editor.saved'));
                then?.();
            },
        });
    useUnsaved(canManage && dirty, () => save());
    // «Ya se muestra» solo si es cierto: con un plugin anterior o sin sitio conectado, se dice qué falta (0.84.0).
    const turnOn = () => actions.activate.mutate(undefined, { onSuccess: (w) => sayActivated(t, w, options.data) });
    const activate = () => (dirty ? save(turnOn) : turnOn());
    // «Fuera de horario» solo si el chat dice «en línea» según el horario (0.59.0); «Comprobar quién es», encendido o en su parte (0.90.0).
    const shown: Partial<Record<PreviewState, boolean>> = { chat_away: Boolean(current?.content.status_hours), chat_check: Boolean(current?.content.verify) || chatSection === 'who' };
    const states: PreviewState[] = chat ? CHAT_STATES.filter((st) => shown[st] !== false) : [];

    // Un solo aviso del plugin, junto a la vista previa: dice por qué en la web se ve distinto (0.84.0).
    const notice = out ? <LeftOutNotice out={out} /> : <EditorNotice kind={widget.kind} current={current} options={options.data} siteId={draft.site_id} />;
    const results = tab === 'stats';

    return (
        <>
            <AutoBreadcrumbs className="igr:mb-1.5" />
            {/* En el celular los botones van al lado del estado, no en otro renglón. */}
            <header className="igr:mb-5 igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-1 igr:sm:gap-x-6">
                <div className="igr:min-w-0 igr:max-sm:col-span-2">
                    {/* El nombre se cambia aquí mismo; la pantalla igual lo lleva de título. */}
                    {canManage ? <h1 className="igr:sr-only">{widget.name}</h1> : null}
                    {canManage ? (
                        // Se lee como el título de la página y se escribe encima.
                        <Input
                            value={draft.name}
                            aria-label={t('onsite.editor.name')}
                            maxLength={160}
                            className="igr:-ml-2.5 igr:h-9 igr:w-[calc(100%+0.625rem)] igr:max-w-2xl igr:border-transparent igr:bg-transparent igr:px-2.5 igr:text-title igr:font-semibold igr:shadow-none igr:hover:border-border igr:focus-visible:border-input igr:focus-visible:bg-card"
                            onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                        />
                    ) : (
                        <h1 className="igr:text-title igr:font-semibold">{widget.name}</h1>
                    )}
                </div>
                <div className="igr:col-start-1 igr:row-start-2 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:text-support">
                    <StatusBadge status={widget.status} live={widget.live} />
                    <KindLabel kind={widget.kind} />
                </div>
                {canManage ? (
                    <div className="igr:col-start-2 igr:row-start-2 igr:flex igr:items-center igr:gap-1 igr:sm:row-span-2 igr:sm:row-start-1 igr:sm:gap-2">
                        {widget.status === 'active' ? (
                            <Button variant="outline" loading={actions.pause.isPending} onClick={() => actions.pause.mutate()}>
                                <Pause />
                                {t('onsite.actions.pause')}
                            </Button>
                        ) : (
                            // Con cambios, el botón lleno es «Guardar cambios», abajo.
                            <Button variant={dirty ? 'outline' : 'default'} loading={actions.activate.isPending} onClick={activate}>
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
                                <CarryItem kind="widget" id={widget.id} disabled={dirty} />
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
            </header>
            <SaveError error={error} />
            {canManage ? <CarryNotice kind="widget" id={widget.id} busy={dirty} saved={payload(initial)} className="igr:mb-4" /> : null}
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
                        onSuccess: () => {
                            dropUnsaved();
                            void navigate(base);
                        },
                        onError: (e) => {
                            setConfirmDelete(false);
                            toast.error(errorMessage(e, t));
                        },
                    })
                }
            />

            {/* Los resultados ocupan la página: la vista previa es para editar. */}
            <div className={cn('igr:grid igr:gap-x-6 igr:gap-y-4', results ? null : chat ? 'igr:xl:grid-cols-[minmax(0,1fr)_420px]' : 'igr:xl:grid-cols-[minmax(0,1fr)_minmax(420px,0.85fr)]')}>
                <Tabs value={tab} onValueChange={setTab} className="igr:min-w-0">
                    <TabsList className="igr:mb-4">
                        <TabsTrigger value="content">{t('onsite.editor.tabs.content')}</TabsTrigger>
                        {designTab ? <TabsTrigger value="design">{t('onsite.editor.tabs.design')}</TabsTrigger> : null}
                        <TabsTrigger value="targeting">{t('onsite.editor.tabs.targeting')}</TabsTrigger>
                        {widget.kind !== 'wa_widget' && !chat && !conversion ? <TabsTrigger value="consent">{t('onsite.editor.tabs.consent')}</TabsTrigger> : null}
                        {showCoupon ? <TabsTrigger value="coupon">{widget.kind === 'spin_wheel' ? t('onsite.editor.tabs.prizes') : t('onsite.editor.tabs.coupon')}</TabsTrigger> : null}
                        {widget.kind === 'quiz' ? <TabsTrigger value="quiz">{t('onsite.editor.tabs.quiz')}</TabsTrigger> : null}
                        <TabsTrigger value="stats">{t('onsite.editor.tabs.stats')}</TabsTrigger>
                    </TabsList>
                    <Card className={cn('igr:p-4 igr:sm:p-5', results && 'igr:hidden')}>
                        <fieldset disabled={!canManage} className="igr:min-w-0">
                            <TabsContent value="content" className="igr:pt-0">
                                {chat ? (
                                    <WebChatEditor draft={draft} variant={variant} options={options.data} onChange={setDraft} section={chatSection} onSection={goSection} />
                                ) : conversion ? (
                                    <StoreEditor kind={widget.kind} draft={draft} variant={variant} onChange={setDraft} onSchedule={() => setTab('targeting')} />
                                ) : (
                                    <ContentEditor
                                        kind={widget.kind}
                                        draft={draft}
                                        variant={variant}
                                        onVariant={setVariant}
                                        onChange={setDraft}
                                        hasWhatsapp={options.data?.web_chat?.has_whatsapp}
                                        options={options.data}
                                    />
                                )}
                            </TabsContent>
                            {designTab ? (
                                <TabsContent value="design" className="igr:pt-0">
                                    <DesignEditor
                                        kind={widget.kind}
                                        draft={draft}
                                        variant={variant}
                                        onVariant={setVariant}
                                        onChange={setDraft}
                                        options={options.data}
                                        widgetId={widget.id}
                                        canManage={canManage}
                                    />
                                </TabsContent>
                            ) : null}
                            <TabsContent value="targeting" className="igr:space-y-5 igr:pt-0">
                                <WhereItAppears kind={widget.kind} widgetId={widget.id} design={current?.design} sites={options.data?.sites} siteId={draft.site_id} />
                                <TargetingEditor
                                    kind={widget.kind}
                                    store={audience.store}
                                    summary={rules}
                                    targeting={draft.targeting}
                                    options={options.data}
                                    onChange={(targeting) => setDraft({ ...draft, targeting })}
                                />
                                <ScheduleEditor kind={widget.kind} draft={draft} options={options.data} onChange={setDraft} />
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
                        </fieldset>
                    </Card>
                    <TabsContent value="stats" className="igr:pt-0">
                        <div className="igr:mb-4 igr:empty:hidden">{notice}</div>
                        <StatsPanel widget={widget} sites={options.data?.sites} />
                    </TabsContent>
                    <SaveBar dirty={canManage && dirty} saving={actions.save.isPending} onSave={() => save()} onDiscard={() => setDraft(initial)} />
                </Tabs>

                {current && !results ? (
                    <aside className="igr:space-y-3 igr:xl:sticky igr:xl:top-4 igr:xl:self-start" aria-label={t('onsite.preview.title')}>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                            <p className="igr:text-support igr:font-medium">{t('onsite.preview.title')}</p>
                            <div className="igr:flex igr:items-center igr:gap-1">
                                {draft.variants.length > 1 ? (
                                    <Select aria-label={t('onsite.preview.variant')} value={variant} onChange={(e) => setVariant(Number(e.target.value))} className="igr:h-8 igr:w-auto">
                                        {draft.variants.map((v, i) => (
                                            <option key={v.key} value={i}>
                                                {t('onsite.editor.variants.name', { key: v.key.toUpperCase() })}
                                            </option>
                                        ))}
                                    </Select>
                                ) : null}
                                {states.length > 1 ? (
                                    <Select aria-label={t('onsite.preview.state')} value={state} onChange={(e) => setState(e.target.value as PreviewState)} className="igr:h-8 igr:w-auto">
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
                                <p className="igr:text-support igr:text-muted-foreground">
                                    {t(state === 'chat_check' && states.includes(state) ? 'chatVerify.preview.note' : canTryChat ? 'onsite.preview.noteChat' : 'onsite.preview.noteChatNoTry')}
                                </p>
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
                        {notice}
                    </aside>
                ) : null}
            </div>
        </>
    );
}

/** El aviso del plugin que toca a este tipo; el primero que aplique, nunca dos (0.84.0). */
function EditorNotice({ kind, current, options, siteId }: { kind: WidgetKind; current: WidgetDraft['variants'][number] | undefined; options: OnsiteOptions | undefined; siteId: string | null }) {
    if (isConversion(kind)) return <StoreOldPlugin options={options} siteId={siteId} />;
    if (kind === 'web_chat') {
        return chatPlugin(options, siteId, current?.content) ? (
            <OutdatedPlugin options={options} siteId={siteId} content={current?.content} />
        ) : (
            <LauncherOldPlugin kind={kind} design={current?.design} content={current?.content} options={options} siteId={siteId} />
        );
    }
    if (kind === 'wa_widget') {
        return waOldSites(options?.wa_button, siteId).length > 0 ? (
            <WaOldPlugin options={options} siteId={siteId} />
        ) : (
            <LauncherOldPlugin kind={kind} design={current?.design} content={current?.content} options={options} siteId={siteId} />
        );
    }
    return <OldStorePlugin kind={kind} options={options} siteId={siteId} />;
}

/**
 * Los widgets de la tienda de la 0.26.1 (clic en un elemento, barra que no tapa el menú, colores de la marca) llegan con
 * el plugin 0.1.9; el popup de la 0.30.0 («No, gracias», hoja inferior, aplicar al carrito, «Recíbelo por WhatsApp»),
 * con el 0.1.10 (`pluginNotice`).
 */
function OldStorePlugin({ kind, options, siteId }: { kind: WidgetKind; options: OnsiteOptions | undefined; siteId: string | null }) {
    const { t } = useTranslation();
    const notice = pluginNotice(kind, options, siteId);
    if (!notice) return null;
    const key = notice.popup ? 'onsite.popupPlugin' : 'onsite.storePlugin';
    return <PluginNotice title={t(`${key}.title`, { version: notice.plugin })} detail={t(`${key}.body`, { count: notice.sites.length })} sites={notice.sites} />;
}

/**
 * El chat llega con el plugin 0.1.6 (docs/diseno/chat-web.md §3.5): los sitios con uno anterior no lo muestran. Desde la 0.26.0
 * (§7.8), los del 0.1.6 o el 0.1.7 muestran el chat de antes, y los de antes de las fotos y la voz, sin eso. Con «Comprobar quién
 * es» encendido (0.90.0), la tarjeta pide el plugin más nuevo de todos: va antes que los demás. Con un sitio elegido solo cuenta ese;
 * para todos los sitios, cualquiera desactualizado.
 */
function chatPlugin(options: OnsiteOptions | undefined, siteId: string | null, content: WidgetContent | undefined) {
    const info = options?.web_chat;
    if (!info) return null;
    const mine = (s: { id: string }) => siteId === null || s.id === siteId;
    const cases = [
        { key: 'onsite.webChat.outdated', sites: (info.outdated_sites).filter(mine), version: info.min_plugin },
        { key: 'chatVerify.plugin', sites: content?.verify ? (info.check?.old_sites ?? []).filter(mine) : [], version: info.check?.plugin },
        { key: 'onsite.webChat.oldChat', sites: (info.old_chat_sites ?? []).filter(mine), version: info.redesign_plugin },
        { key: 'onsite.webChat.noMedia', sites: (info.no_media_sites ?? []).filter(mine), version: info.media_plugin },
    ] as const;
    return cases.find((c) => c.sites.length > 0) ?? null;
}

function OutdatedPlugin({ options, siteId, content }: { options: OnsiteOptions | undefined; siteId: string | null; content: WidgetContent | undefined }) {
    const { t } = useTranslation();
    const found = chatPlugin(options, siteId, content);
    if (!found) return null;
    const { key, sites, version } = found;
    const text = { title: t(`${key}.title`, { version }), sites };
    // Con el chat sin mostrarse, lo que pasa se lee de una vez; si solo cambia cómo se ve, va plegado.
    return key === 'onsite.webChat.outdated' ? (
        <PluginNotice {...text} tone="warning" lead={t('onsite.webChat.outdated.body', { count: sites.length })} />
    ) : (
        <PluginNotice {...text} detail={t(`${key}.body`, { count: sites.length })} />
    );
}
