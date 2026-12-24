import { Activity, AlertTriangle, BarChart3, Bell, BellOff, Bot, MessagesSquare, MoreHorizontal, RefreshCw, Settings2, X } from 'lucide-react';
import { lazy, startTransition, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { inboxQualityFilter } from '@/features/agent/quality';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { HelpTip } from '@/components/ui/help-tip';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useAgentSettings } from '@/features/agent/api';
import { agentChipState } from '@/features/agent/aiUnavailable';
import { PhoneStrip } from '@/features/phone/PhoneStrip';
import { PANEL_QUERY, PHONE_QUERY, useMedia, XL_QUERY } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Tooltip } from '@/components/ui/tooltip';
import { cn } from '@/lib/cn';
import { usePrivateChannel, useRealtimeBack } from '@/lib/realtime';
import { applyInboxBatch, createEventBatcher, type ListFilters, useChatGone, useConversations } from './api';
import { CalmCenter } from './Calm';
import { withoutFigure } from './calm';
import { sendToComposer } from './chatBus';
import { ChatPane } from './ChatPane';
import { useInboxPremium } from './ChatPremium';
import { ContactPanel } from './ContactPanel';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { incidentFilters, IncidentStrip } from './incidents/IncidentStrip';
import { accountsNoticeKey, dismissNotice, noticeDismissed, panelColumnShown, useInboxLayout } from './inboxLayout';
import { accountsNeedingAttention } from './lib';
import { MyStatusControl } from './MyStatus';
import { useMyStatus } from './myStatus';
import { NewChatButton, useContactParamChat } from './NewChat';
import { NobodyAvailable } from './NobodyAvailable';
import { LazyPrefsDialog } from './LazyPrefsDialog';
import { METRICS_PARAMS } from './metricsPeriod';
import { useChatPrefs } from './prefs';
import { PushLostNotice } from './PushLostNotice';
import { installPwa } from './pwa';
import type { InboxAccount } from './types';

// Llamadas de WhatsApp (0.35.0): solo con las llamadas activadas en un número y el permiso «Contestar llamadas»; se
// descarga aparte.
const CallsHost = lazy(() => import('./calls/CallsHost'));
// Métricas y Ajustes (0.42.0): se bajan al abrir su pestaña; las conversaciones no cargan sus gráficos ni formularios. Desde la 0.88.0,
// Métricas trae también «Calidad».
const MetricsTab = lazy(() => import('./quality/MetricsViews').then((m) => ({ default: m.MetricsViews })));
const SettingsTab = lazy(() => import('./SettingsTab').then((m) => ({ default: m.SettingsTab })));
const NowTab = lazy(() => import('./now/NowTab').then((m) => ({ default: m.NowTab })));

const TABS = ['conversaciones', 'ahora', 'metricas', 'ajustes'] as const;
type Tab = (typeof TABS)[number];
/** «Ahora» (0.88.0) tiene sus textos aparte. */
const TAB_TEXT: Record<Tab, string> = { conversaciones: 'inbox.tabs.conversaciones', ahora: 'inboxNow.tab', metricas: 'inbox.tabs.metricas', ajustes: 'inbox.tabs.ajustes' };

/** Los filtros que pide el enlace con que se llega («Desempeño», el estudio del agente o un aviso). */
function linkedFilters(params: URLSearchParams): ListFilters {
    const { view, status, ...q } = inboxQualityFilter(params);
    const base: ListFilters = { ...DEFAULT_FILTERS, ...(view ? { view } : {}), ...(status ? { status } : {}) };
    return q.quality || q.topic ? { ...base, ...q, status: 'all' } : base;
}

/**
 * Bandeja de WhatsApp, Messenger e Instagram (modulos.md M11): lista, chat y perfil al lado, métricas y ajustes. La lista
 * se pide aquí (una sola consulta para la lista, los contadores y el estado de las cuentas que conversan).
 */
export function InboxPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const canCall = useCan('answerCalls') && workspace.calls?.enabled === true;
    const [params, setParams] = useSearchParams();
    const { conversation } = useParams();
    const navigate = useNavigate();
    const raw = params.get('tab');
    // «Ahora» (0.88.0): para quien ve todos los chats, si atienden dos personas o más. Mientras no se sabe, se espera: un enlace a ella no
    // pasa antes por «Conversaciones».
    const seesAll = useCan('viewAllContacts');
    const team = useMyStatus(workspace.id)?.team;
    const canNow = seesAll && team === true;
    const waitingTeam = seesAll && team === undefined;
    const tab: Tab = raw === 'metricas' || (raw === 'ajustes' && canManage) || (raw === 'ahora' && (canNow || waitingTeam)) ? raw : 'conversaciones';
    // «Desempeño» llega con `?nota=baja` o `?tema=act_…` (0.18.0): se abre con ese filtro y todos los estados. Las cifras
    // del estudio del agente (0.32.0) llegan con `?vista=ia|por-atender` y, si piden todos los estados, `?estado=todos`.
    const [filters, setFilters] = useState<ListFilters>(() => linkedFilters(params));
    // Un aviso que se toca estando ya aquí («Te pasaron 3 chats», 0.88.0) también cambia la lista. Se aplica una vez y se quita de la
    // dirección: con «Atrás» no vuelve a ponerse encima de lo que la persona eligió después.
    const linked = params.get('vista');
    useEffect(() => {
        if (linked === null) return;
        startTransition(() => setFilters(linkedFilters(params)));
        const p = new URLSearchParams(params);
        p.delete('vista');
        p.delete('estado');
        setParams(p, { replace: true });
    }, [linked, params, setParams]);
    // «Ver los chats» de un aviso o de «Para hoy» (0.93.0, `?problema=inc_…`): justo los que escriben por eso, una vez y sin dejarlo en la dirección.
    const problem = params.get('problema');
    useEffect(() => {
        if (problem === null) return;
        startTransition(() => setFilters({ ...DEFAULT_FILTERS, ...incidentFilters({ id: problem }) }));
        const p = new URLSearchParams(params);
        p.delete('problema');
        setParams(p, { replace: true });
    }, [problem, params, setParams]);
    const list = useConversations(workspace.id, filters);
    // El perfil del contacto (0.59.0): desde xl, una columna que se abre y se cierra (abierta por defecto desde 1440 px y
    // recordada al cambiarla); por debajo, una hoja aparte que se abre para la conversación actual.
    const wide = useMedia(XL_QUERY);
    const roomy = useMedia(PANEL_QUERY);
    const phone = useMedia(PHONE_QUERY);
    const panelPref = useInboxLayout((s) => s.panel);
    const setPanelPref = useInboxLayout((s) => s.setPanel);
    // Un chat que ya no está para esta persona lo dice el chat: el perfil no se abre para repetirlo (0.84.0).
    const hasChat = !useChatGone(workspace.id, conversation) && conversation !== undefined;
    const panelColumn = panelColumnShown({ wide, roomy, pref: panelPref, hasChat });
    const [panelFor, setPanelFor] = useState<string | null>(null);
    const sheetOpen = !wide && hasChat && panelFor === conversation;
    // En el celular, con un chat abierto, el chat ocupa la pantalla (debajo de la barra del menú): sin encabezado ni pestañas.
    const chatOnly = conversation !== undefined && tab === 'conversaciones';
    const chatRef = useRef<HTMLDivElement>(null);
    // Al cerrar la hoja del perfil, el foco vuelve al botón que la abrió (la hoja no usa Dialog.Trigger).
    const panelOpener = useRef<HTMLElement | null>(null);
    const togglePanel = useCallback(() => {
        if (wide) {
            setPanelPref(!(panelPref ?? roomy));
            return;
        }
        panelOpener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        setPanelFor((v) => (v === conversation || conversation === undefined ? null : conversation));
    }, [conversation, wide, roomy, panelPref, setPanelPref]);

    useEffect(() => installPwa(), []);
    // Celular: al abrir un chat la lista queda oculta, así que el foco pasa al chat (y al volver, a la conversación en la
    // lista). En el computador, solo si la fila se abrió con el teclado (0.84.0): lo primero que sigue es «Ir a la caja de
    // escribir» en vez de recorrer toda la lista; Escape en la caja vuelve a la fila.
    useEffect(() => {
        if (conversation === undefined) return;
        const row = document.activeElement;
        const byKeyboard = row instanceof HTMLElement && row.dataset.conversation === conversation && row.matches(':focus-visible');
        if (phone || byKeyboard) {
            chatRef.current?.focus({ preventScroll: true });
        }
    }, [phone, conversation]);
    // Tiempo real: un cambio de una conversación vuelve a pedir la lista y ese chat (el evento solo trae IDs); un cambio de
    // estado de un mensaje (`delivery`), solo ese chat. Con el freno de la 0.42.0, los eventos de una ventana corta se
    // juntan en una sola consulta de la lista (`createEventBatcher`).
    const queryClient = useQueryClient();
    const realtimeBatch = useMemo(() => createEventBatcher((batch) => applyInboxBatch(queryClient, workspace.id, batch)), [queryClient, workspace.id]);
    useEffect(() => () => realtimeBatch.cancel(), [realtimeBatch]);
    usePrivateChannel(`workspace.${workspace.id}.inbox`, 'inbox.updated', (payload) => realtimeBatch.push(payload ?? {}));
    // Al volver la conexión: la lista y el chat abierto, por lo que llegó durante el corte (0.78.0).
    useRealtimeBack(() => realtimeBatch.push({}));

    const setTab = (next: string) => {
        const p = new URLSearchParams(params);
        if (next === 'conversaciones') p.delete('tab');
        else p.set('tab', next);
        for (const name of METRICS_PARAMS) p.delete(name);
        setParams(p, { replace: true });
    };
    // 0.19.0: J/K y «?», presencia, precarga y gestos de la lista; `open` mide cuánto tarda en verse el chat.
    const premium = useInboxPremium(conversation, list.data?.data, (id) => void navigate(id ? `/w/${workspace.id}/bandeja/${id}` : `/w/${workspace.id}/bandeja`), tab === 'conversaciones');
    const open = premium.open;
    const back = useCallback(() => open(null), [open]);
    const attention = accountsNeedingAttention(list.data?.accounts);
    // `bandeja?contacto={id}` (C1, 0.27.0): abre o crea el chat de esa persona.
    const openingContact = useContactParamChat();
    const tabs = TABS.filter((k) => (k === 'ajustes' ? canManage : k === 'ahora' ? canNow || (waitingTeam && tab === 'ahora') : true));
    // Una cifra de «Ahora» o de «Métricas» abre esos chats en la lista; con «Atrás» se vuelve a la cifra.
    const showChats = (patch: Partial<ListFilters>) => {
        setFilters({ ...DEFAULT_FILTERS, ...patch });
        void navigate(`/w/${workspace.id}/bandeja`);
    };

    return (
        /*
         * La ruta llena el alto y el ancho de la pantalla, de borde a borde (`handle: { fill: true }`, 0.59.0): una barra
         * fina arriba (título, pestañas y las acciones como íconos) y la lista, el chat y el perfil hasta abajo, cada uno
         * con su propio desplazamiento. Celular: la lista o el chat (con «Volver»); tableta: lista y chat; desde xl, también
         * el perfil, que se abre y se cierra.
         */
        <Tabs value={tab} onValueChange={setTab} className="igr:flex igr:min-h-0 igr:flex-1 igr:flex-col">
            {canCall ? (
                <Suspense fallback={null}>
                    <CallsHost />
                </Suspense>
            ) : null}
            {phone ? (
                // Celular (0.27.0, C8): una sola línea arriba: título, «Disponible», nuevo chat y «Más» con lo demás. Desde la
                // 0.84.0 los avisos y el agente también van en «Más», con su nombre: arriba eran cinco íconos sin texto. Con un
                // chat abierto, nada: el chat ocupa la pantalla.
                <div className={cn('igr:flex igr:h-12 igr:shrink-0 igr:items-center igr:gap-1 igr:border-b igr:bg-card igr:px-3', chatOnly && 'igr:hidden')}>
                    <h1 className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-section igr:font-semibold igr:tracking-tight">{tab === 'conversaciones' ? t('inbox.title') : t(TAB_TEXT[tab])}</h1>
                    <MyStatusControl compact />
                    <NewChatButton accounts={list.data?.accounts} compact />
                    <InboxMoreMenu canManage={canManage} canNow={canNow} tab={tab} onTab={setTab} />
                </div>
            ) : (
                <div className="igr:flex igr:h-12 igr:shrink-0 igr:items-center igr:gap-3 igr:border-b igr:bg-card igr:pr-3 igr:pl-4 igr:lg:pr-4">
                    <h1 className="igr:shrink-0 igr:text-section igr:font-semibold igr:tracking-tight">{t('inbox.title')}</h1>
                    <span aria-hidden className="igr:h-5 igr:w-px igr:shrink-0 igr:bg-border" />
                    <TabsList className="igr:h-12 igr:gap-0 igr:shadow-none">
                        {tabs.map((k) => (
                            <TabsTrigger key={k} value={k} className="igr:flex igr:h-12 igr:items-center igr:px-2.5 igr:py-0">
                                {t(TAB_TEXT[k])}
                            </TabsTrigger>
                        ))}
                    </TabsList>
                    <div className="igr:ml-auto igr:flex igr:shrink-0 igr:items-center igr:gap-1">
                        <MyStatusControl />
                        <AlertsButton />
                        <AgentLink />
                        <span aria-hidden className="igr:mx-1 igr:h-5 igr:w-px igr:bg-border" />
                        <NewChatButton accounts={list.data?.accounts} />
                    </div>
                </div>
            )}
            {attention.length > 0 ? <AccountsNotice accounts={attention} className={cn(chatOnly && 'igr:max-md:hidden')} /> : null}
            <PushLostNotice className={cn(chatOnly && 'igr:max-md:hidden')} />
            <PhoneStrip className={cn(chatOnly && 'igr:max-md:hidden')} />
            {/* Un canal caído va primero: con él abajo no entra nada que repartir. En «Ahora» ya es una de las líneas de arriba. */}
            {attention.length === 0 && tab !== 'ahora' ? <NobodyAvailable count={list.data?.counts.nobody ?? 0} className={cn(chatOnly && 'igr:max-md:hidden')} /> : null}
            {/* Muchos escriben por lo mismo (0.93.0). En «Ahora» va en su tarjeta y, si ya se están viendo esos chats, encima de la lista. */}
            {tab !== 'ahora' ? <IncidentStrip showing={tab === 'conversaciones' ? filters.incident : undefined} onShow={showChats} className={cn(chatOnly && 'igr:max-md:hidden')} /> : null}
            {phone && tab !== 'conversaciones' ? (
                <TabsList className="igr:shrink-0 igr:bg-card igr:px-3">
                    {tabs.map((k) => (
                        <TabsTrigger key={k} value={k}>
                            {t(TAB_TEXT[k])}
                        </TabsTrigger>
                    ))}
                </TabsList>
            ) : null}
            <TabsContent value="conversaciones" className="igr:min-h-0 igr:flex-1 igr:pt-0">
                <div
                    className={cn(
                        'igr:grid igr:h-full igr:min-h-72 igr:grid-rows-[minmax(0,1fr)] igr:overflow-hidden igr:bg-card',
                        'igr:grid-cols-1 igr:md:grid-cols-[300px_minmax(0,1fr)]',
                        panelColumn ? 'igr:xl:grid-cols-[320px_minmax(0,1fr)_300px] igr:2xl:grid-cols-[340px_minmax(0,1fr)_320px]' : 'igr:xl:grid-cols-[320px_minmax(0,1fr)] igr:2xl:grid-cols-[340px_minmax(0,1fr)]',
                        chatOnly && 'igr:max-md:min-h-0',
                    )}
                >
                    {/* En el celular el chat se pinta encima de la lista, que sigue montada e invisible: al volver conserva filtros y posición. */}
                    <div className={cn('igr:col-start-1 igr:row-start-1 igr:min-h-0 igr:md:border-r', conversation !== undefined && 'igr:max-md:invisible')}>
                        <ConversationListPane selected={conversation} onSelect={open} list={list} filters={filters} onFiltersChange={setFilters} extras={premium.extras} />
                    </div>
                    <div
                        ref={chatRef}
                        tabIndex={-1}
                        role="region"
                        aria-label={t('inbox.chatRegion')}
                        className={cn(
                            'igr:col-start-1 igr:row-start-1 igr:min-h-0 igr:min-w-0 igr:flex-col igr:bg-card igr:outline-none igr:md:col-start-2',
                            conversation !== undefined ? 'igr:flex' : 'igr:hidden igr:md:flex',
                        )}
                    >
                        {conversation !== undefined ? <SkipToEditor conversation={conversation} /> : null}
                        {conversation !== undefined ? (
                            <ChatPane key={conversation} id={conversation} onBack={back} onTogglePanel={togglePanel} panelOpen={panelColumn || sheetOpen} aiAgents={list.data?.ai_agents} />
                        ) : (
                            <CalmCenter
                                list={list.data}
                                filters={filters}
                                opening={openingContact}
                                onOpen={open}
                                onView={(view) => setFilters((f) => ({ ...withoutFigure(f), view, status: 'open' }))}
                                onShortcuts={premium.showShortcuts}
                            />
                        )}
                    </div>
                    {conversation !== undefined && panelColumn ? (
                        <aside className="igr:col-start-3 igr:row-start-1 igr:min-h-0 igr:overflow-y-auto igr:border-l igr:bg-card" aria-label={t('inbox.panel.title')}>
                            <ContactPanel id={conversation} />
                        </aside>
                    ) : null}
                </div>
                {/* Perfil del contacto por debajo de xl: cajón a todo el alto (0.25.1; antes era un diálogo que en el
                    celular quedaba corto y en la tableta empezaba a mitad de pantalla). */}
                <Sheet open={sheetOpen} onOpenChange={(o) => setPanelFor(o && conversation !== undefined ? conversation : null)}>
                    <SheetContent
                        side="right"
                        aria-describedby={undefined}
                        onCloseAutoFocus={(e) => {
                            e.preventDefault();
                            panelOpener.current?.focus();
                        }}
                        className="igr:max-w-sm igr:overflow-hidden igr:max-sm:max-w-none igr:max-sm:rounded-none igr:max-sm:border-l-0"
                    >
                        <div className="igr:flex igr:h-12 igr:shrink-0 igr:items-center igr:border-b igr:pr-12 igr:pl-4">
                            <SheetTitle className="igr:text-body">{t('inbox.panel.title')}</SheetTitle>
                        </div>
                        <div className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:overscroll-contain">{conversation !== undefined ? <ContactPanel id={conversation} /> : null}</div>
                    </SheetContent>
                </Sheet>
                {premium.sheet}
            </TabsContent>
            {tab === 'ahora' ? (
                <TabsContent value="ahora" className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:pt-0">
                    <div className={TAB_PAGE}>
                        <Suspense fallback={<TabLoading />}>{canNow ? <NowTab onShow={showChats} /> : <TabLoading />}</Suspense>
                    </div>
                </TabsContent>
            ) : null}
            <TabsContent value="metricas" className="igr:relative igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:pt-0">
                <div className={TAB_PAGE}>
                    <Suspense fallback={<TabLoading />}>
                        <MetricsTab onShow={showChats} />
                    </Suspense>
                </div>
            </TabsContent>
            {canManage ? (
                <TabsContent value="ajustes" className="igr:relative igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:pt-0">
                    <div className={TAB_PAGE}>
                        <Suspense fallback={<TabLoading />}>
                            <SettingsTab />
                        </Suspense>
                    </div>
                </TabsContent>
            ) : null}
        </Tabs>
    );
}

/**
 * Lo primero del chat para quien va con el teclado (0.84.0): se ve solo al enfocarlo. Entre la lista y la caja de escribir
 * hay unos 25 botones (la cabecera, la barra de la IA y los de cada mensaje).
 */
function SkipToEditor({ conversation }: { conversation: string }) {
    const { t } = useTranslation();
    return (
        <button
            type="button"
            onClick={() => sendToComposer(conversation, 'reply')}
            className="igr:sr-only igr:focus-visible:not-sr-only igr:focus-visible:absolute igr:focus-visible:z-20 igr:focus-visible:m-2 igr:focus-visible:rounded-md igr:focus-visible:bg-primary igr:focus-visible:px-3 igr:focus-visible:py-2 igr:focus-visible:text-support igr:focus-visible:font-medium igr:focus-visible:text-primary-foreground igr:focus-visible:shadow-md igr:focus-visible:outline-none"
        >
            {t('inbox.chat.skipToEditor')}
        </button>
    );
}

/** Métricas y Ajustes: debajo de la barra fina, con los márgenes de una página normal (y su propio desplazamiento). */
const TAB_PAGE = 'igr:mx-auto igr:w-full igr:max-w-[1760px] igr:px-3 igr:py-4 igr:md:px-6 igr:md:py-5 igr:lg:px-8';

/** Mientras baja el código de Métricas o Ajustes (una vez): el mismo esqueleto de las pantallas que cargan. */
function TabLoading() {
    return (
        <div className="igr:space-y-3" aria-busy>
            <Skeleton className="igr:h-24 igr:w-full" />
            <Skeleton className="igr:h-48 igr:w-full" />
        </div>
    );
}

/**
 * Una cuenta desconectada o con error: se lee el historial, pero para responder hay que reconectarla. Una sola línea
 * delgada (0.59.0; antes, un recuadro de 50 px sobre la bandeja): qué pasa, el porqué en un «?», «Reconectar» y la X para
 * esconderla en esta sesión (vuelve si otra cuenta falla).
 */
function AccountsNotice({ accounts, className }: { accounts: InboxAccount[]; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canFix = useCan('manageWorkspace');
    const key = accountsNoticeKey(workspace.id, accounts);
    const [hidden, setHidden] = useState(() => noticeDismissed(key));
    const [seenKey, setSeenKey] = useState(key);
    if (seenKey !== key) {
        setSeenKey(key);
        setHidden(noticeDismissed(key));
    }
    const first = accounts[0];
    if (!first || hidden) return null;
    const name = `${t(`inbox.channel.${first.channel}`)}${first.identity ? ` ${first.identity}` : ''}`;
    return (
        <div role="status" className={cn('igr:flex igr:h-9 igr:shrink-0 igr:items-center igr:gap-2 igr:border-b igr:pointer-coarse:h-11 igr:border-warning-line igr:bg-warning-soft igr:pr-1.5 igr:pl-3 igr:text-caption igr:md:pl-4', className)}>
            <AlertTriangle className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:min-w-0 igr:truncate igr:font-medium igr:text-foreground">
                {t(first.status === 'error' ? 'inbox.accounts.errorTitle' : 'inbox.accounts.disconnectedTitle', { name, count: accounts.length })}
            </span>
            <HelpTip content={t(canFix ? 'inbox.accounts.body' : 'inbox.accounts.bodyAskAdmin')} label={t('inbox.accounts.why')} />
            <span className="igr:flex-1" />
            {canFix ? (
                <Button asChild size="sm" variant="ghost" className="igr:h-7 igr:shrink-0 igr:gap-1 igr:px-2 igr:text-caption igr:font-medium igr:text-foreground igr:pointer-coarse:h-10">
                    <Link to={`/w/${workspace.id}/conexiones?tarjeta=${first.channel}`}>
                        <RefreshCw className="igr:size-3.5" aria-hidden />
                        {t('inbox.accounts.reconnect')}
                    </Link>
                </Button>
            ) : null}
            <Button
                size="icon"
                variant="ghost"
                className="igr:size-7 igr:shrink-0 igr:text-muted-foreground igr:pointer-coarse:size-10"
                onClick={() => {
                    dismissNotice(key);
                    setHidden(true);
                }}
                aria-label={t('inbox.accounts.dismiss')}
                title={t('inbox.accounts.dismiss')}
            >
                <X aria-hidden />
            </Button>
        </div>
    );
}

/**
 * El agente con IA a la vista: un ícono con un punto del estado (apagado, sugiere, responde solo o sin IA) y el estado en
 * el tooltip y el nombre accesible (0.59.0: antes, un botón con texto e insignia que no cabía junto a los demás).
 */
function AgentLink() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const agent = useAgentSettings(workspace.id);
    // Prendido pero sin IA no responde (0.26.1): «Sin IA», no «Responde».
    const state = agentChipState(agent.data?.settings, agent.data?.ai_available);
    const label = state ? `${t('inbox.aiAgentLink')}: ${t(`inbox.agentState.${state}`)}` : t('inbox.aiAgentLink');
    return (
        <Tooltip content={state === 'noAi' ? `${label}. ${t('inbox.agentNoAi')}` : label} side="bottom">
            <Button asChild size="icon" variant="ghost" className="igr:relative igr:size-8">
                <Link to={`/w/${workspace.id}/bandeja/agente`} aria-label={label}>
                    <Bot aria-hidden />
                    {state ? (
                        <span
                            className={cn(
                                'igr:absolute igr:top-1 igr:right-1 igr:size-2 igr:rounded-full igr:ring-2 igr:ring-card',
                                state === 'off' ? 'igr:bg-muted-foreground/70' : state === 'noAi' ? 'igr:bg-warning-icon' : 'igr:bg-success-icon',
                            )}
                            aria-hidden
                        />
                    ) : null}
                </Link>
            </Button>
        </Tooltip>
    );
}

/**
 * «Avisos»: cómo te enteras de los chats (sonido, aviso del sistema, push con la app cerrada, correo o WhatsApp) y cómo
 * se ve el chat (0.9.0). El ícono dice si el sonido está encendido.
 */
function AlertsButton() {
    const { t } = useTranslation();
    const sound = useChatPrefs((s) => s.sound);
    const [open, setOpen] = useState(false);
    return (
        <>
            <Tooltip content={t('inbox.prefs.button')} side="bottom">
                <Button size="icon" variant="ghost" className="igr:size-8" onClick={() => setOpen(true)} aria-label={t('inbox.prefs.button')}>
                    {sound ? <Bell aria-hidden /> : <BellOff aria-hidden />}
                </Button>
            </Tooltip>
            <LazyPrefsDialog open={open} onOpenChange={setOpen} initialTab="alerts" />
        </>
    );
}

/**
 * «Más» de la cabecera del celular: el agente con su estado y los avisos, con su nombre (0.84.0), y las pestañas de la
 * bandeja (Conversaciones, Ahora, Métricas y, con permiso, Ajustes). El punto ámbar: el agente está prendido pero no responde.
 */
function InboxMoreMenu({ canManage, canNow, tab, onTab }: { canManage: boolean; canNow: boolean; tab: Tab; onTab: (tab: Tab) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const agent = useAgentSettings(workspace.id);
    const state = agentChipState(agent.data?.settings, agent.data?.ai_available);
    const sound = useChatPrefs((s) => s.sound);
    const [alerts, setAlerts] = useState(false);
    const label = state === 'noAi' ? `${t('inbox.calm.more')}. ${t('inbox.agentNoAi')}` : t('inbox.calm.more');
    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button size="icon" variant="ghost" className="igr:relative igr:size-8 igr:pointer-coarse:size-10" aria-label={label} title={t('inbox.calm.more')}>
                        <MoreHorizontal aria-hidden />
                        {state === 'noAi' ? <span className="igr:absolute igr:top-1.5 igr:right-1.5 igr:size-2 igr:rounded-full igr:bg-warning-icon igr:ring-2 igr:ring-card" aria-hidden /> : null}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="igr:w-60">
                    <DropdownMenuItem asChild>
                        <Link to={`/w/${workspace.id}/bandeja/agente`}>
                            <Bot aria-hidden />
                            <span className="igr:flex-1">{t('inbox.aiAgentLink')}</span>
                            {state ? <span className={cn('igr:text-caption', state === 'noAi' ? 'igr:font-medium igr:text-warning' : 'igr:text-muted-foreground')}>{t(`inbox.agentState.${state}`)}</span> : null}
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setAlerts(true)}>
                        {sound ? <Bell aria-hidden /> : <BellOff aria-hidden />}
                        {t('inbox.prefs.button')}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    {tab !== 'conversaciones' ? (
                        <DropdownMenuItem onSelect={() => onTab('conversaciones')}>
                            <MessagesSquare aria-hidden />
                            {t('inbox.tabs.conversaciones')}
                        </DropdownMenuItem>
                    ) : null}
                    {canNow && tab !== 'ahora' ? (
                        <DropdownMenuItem onSelect={() => onTab('ahora')}>
                            <Activity aria-hidden />
                            {t('inboxNow.tab')}
                        </DropdownMenuItem>
                    ) : null}
                    {tab !== 'metricas' ? (
                        <DropdownMenuItem onSelect={() => onTab('metricas')}>
                            <BarChart3 aria-hidden />
                            {t('inbox.tabs.metricas')}
                        </DropdownMenuItem>
                    ) : null}
                    {canManage && tab !== 'ajustes' ? (
                        <DropdownMenuItem onSelect={() => onTab('ajustes')}>
                            <Settings2 aria-hidden />
                            {t('inbox.tabs.ajustes')}
                        </DropdownMenuItem>
                    ) : null}
                </DropdownMenuContent>
            </DropdownMenu>
            <LazyPrefsDialog open={alerts} onOpenChange={setAlerts} initialTab="alerts" />
        </>
    );
}
