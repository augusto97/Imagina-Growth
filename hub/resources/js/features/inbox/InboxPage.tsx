import { BarChart3, Bell, BellOff, Bot, MoreHorizontal, RefreshCw, Settings2 } from 'lucide-react';
import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { inboxQualityFilter } from '@/features/agent/quality';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { PageHeader } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useAgentSettings } from '@/features/agent/api';
import { agentChipState } from '@/features/agent/aiUnavailable';
import { PHONE_QUERY, useMedia, XL_QUERY } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/cn';
import { usePrivateChannel } from '@/lib/realtime';
import { applyInboxBatch, createEventBatcher, type ListFilters, useConversations, usePresence } from './api';
import { CalmCenter } from './Calm';
import { ChatPane } from './ChatPane';
import { useInboxPremium } from './ChatPremium';
import { ContactPanel } from './ContactPanel';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { accountsNeedingAttention } from './lib';
import { NewChatButton, useContactParamChat } from './NewChat';
import { LazyPrefsDialog } from './LazyPrefsDialog';
import { useChatPrefs } from './prefs';
import { installPwa } from './pwa';
import type { InboxAccount } from './types';

// Llamadas de WhatsApp (0.35.0): solo con las llamadas activadas en un número y el permiso «Contestar llamadas»; se
// descarga aparte.
const CallsHost = lazy(() => import('./calls/CallsHost'));
// Métricas y Ajustes (0.42.0): se bajan al abrir su pestaña; las conversaciones no cargan sus gráficos ni formularios.
const MetricsTab = lazy(() => import('./MetricsTab').then((m) => ({ default: m.MetricsTab })));
const SettingsTab = lazy(() => import('./SettingsTab').then((m) => ({ default: m.SettingsTab })));

const TABS = ['conversaciones', 'metricas', 'ajustes'] as const;
type Tab = (typeof TABS)[number];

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
    const tab: Tab = raw === 'metricas' || (raw === 'ajustes' && canManage) ? raw : 'conversaciones';
    // «Desempeño» llega con `?nota=baja` o `?tema=act_…` (0.18.0): se abre con ese filtro y todos los estados. Las cifras
    // del estudio del agente (0.32.0) llegan con `?vista=ia|por-atender` y, si piden todos los estados, `?estado=todos`.
    const [filters, setFilters] = useState<ListFilters>(() => {
        const { view, status, ...q } = inboxQualityFilter(params);
        const base: ListFilters = { ...DEFAULT_FILTERS, ...(view ? { view } : {}), ...(status ? { status } : {}) };
        return q.quality || q.topic ? { ...base, ...q, status: 'all' } : base;
    });
    const list = useConversations(workspace.id, filters);
    // El perfil del contacto: columna fija desde xl; por debajo, una hoja aparte que se abre para la conversación actual.
    const wide = useMedia(XL_QUERY);
    const phone = useMedia(PHONE_QUERY);
    const [panelFor, setPanelFor] = useState<string | null>(null);
    const sheetOpen = !wide && conversation !== undefined && panelFor === conversation;
    // En el celular, con un chat abierto, el chat ocupa la pantalla (debajo de la barra del menú): sin encabezado ni pestañas.
    const chatOnly = conversation !== undefined && tab === 'conversaciones';
    // En el celular, la lista de chats lleva una sola línea arriba (0.27.0, C8): título, «Disponible», avisos, agente, nuevo
    // chat y «Más» con Métricas y Ajustes; sin pestañas (los filtros van en una hoja, en la lista).
    const compactHeader = phone && tab === 'conversaciones';
    const chatRef = useRef<HTMLDivElement>(null);
    // Al cerrar la hoja del perfil, el foco vuelve al botón que la abrió (la hoja no usa Dialog.Trigger).
    const panelOpener = useRef<HTMLElement | null>(null);
    const togglePanel = useCallback(() => {
        panelOpener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        setPanelFor((v) => (v === conversation || conversation === undefined ? null : conversation));
    }, [conversation]);

    useEffect(() => installPwa(), []);
    // Celular: al abrir un chat la lista queda oculta, así que el foco pasa al chat (y al volver, a la conversación en la lista).
    useEffect(() => {
        if (phone && conversation !== undefined) {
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

    const setTab = (next: string) => {
        const p = new URLSearchParams(params);
        if (next === 'conversaciones') p.delete('tab');
        else p.set('tab', next);
        setParams(p, { replace: true });
    };
    // 0.19.0: J/K y «?», presencia, precarga y gestos de la lista; `open` mide cuánto tarda en verse el chat.
    const premium = useInboxPremium(conversation, list.data?.data, (id) => void navigate(id ? `/w/${workspace.id}/bandeja/${id}` : `/w/${workspace.id}/bandeja`), tab === 'conversaciones');
    const open = premium.open;
    const back = useCallback(() => open(null), [open]);
    const attention = accountsNeedingAttention(list.data?.accounts);
    // `bandeja?contacto={id}` (C1, 0.27.0): abre o crea el chat de esa persona.
    const openingContact = useContactParamChat();

    return (
        /*
         * La ruta llena el alto de la pantalla (`handle: { fill: true }`): la lista y el chat se desplazan cada uno por su
         * cuenta. Celular: la lista o el chat (con «Volver»); tableta: lista y chat; desde xl, también el perfil.
         */
        <div className="igr:flex igr:min-h-0 igr:flex-1 igr:flex-col">
            {canCall ? (
                <Suspense fallback={null}>
                    <CallsHost />
                </Suspense>
            ) : null}
            <div className={cn('igr:px-3 igr:pt-3 igr:md:p-0', compactHeader && 'igr:pt-2', chatOnly && 'igr:max-md:hidden')}>
                {compactHeader ? (
                    <div className="igr:mb-2 igr:flex igr:items-center igr:gap-1.5">
                        <h1 className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-section igr:font-semibold igr:tracking-tight">{t('inbox.title')}</h1>
                        <Availability compact />
                        <AlertsButton compact />
                        <AgentLink compact />
                        <NewChatButton accounts={list.data?.accounts} compact />
                        <InboxMoreMenu canManage={canManage} onTab={setTab} />
                    </div>
                ) : (
                    <PageHeader
                        title={t('inbox.title')}
                        // En las conversaciones, el chat necesita el alto: la descripción va en las otras pestañas.
                        description={tab === 'conversaciones' ? undefined : <span className="igr:max-md:hidden">{t('inbox.description')}</span>}
                        className="igr:max-md:mb-3"
                        actions={
                            <>
                                <Availability />
                                <AlertsButton />
                                <AgentLink />
                                <NewChatButton accounts={list.data?.accounts} />
                            </>
                        }
                    />
                )}
                {attention.length > 0 ? <AccountsNotice accounts={attention} compact={tab === 'conversaciones'} /> : null}
            </div>
            <Tabs value={tab} onValueChange={setTab} className="igr:flex igr:min-h-0 igr:flex-1 igr:flex-col">
                <TabsList className={cn('igr:max-md:px-3', (chatOnly || compactHeader) && 'igr:max-md:hidden')}>
                    {TABS.filter((k) => k !== 'ajustes' || canManage).map((k) => (
                        <TabsTrigger key={k} value={k}>
                            {t(`inbox.tabs.${k}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                <TabsContent value="conversaciones" className="igr:min-h-0 igr:flex-1 igr:max-md:pt-0 igr:md:pt-3">
                    <div
                        className={cn(
                            'igr:grid igr:h-full igr:min-h-72 igr:grid-rows-[minmax(0,1fr)] igr:overflow-hidden igr:bg-card igr:md:min-h-[440px] igr:md:rounded-xl igr:md:border igr:md:shadow-xs',
                            'igr:grid-cols-1 igr:md:grid-cols-[300px_minmax(0,1fr)] igr:xl:grid-cols-[320px_minmax(0,1fr)_280px]',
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
                            {conversation !== undefined ? (
                                <ChatPane key={conversation} id={conversation} onBack={back} onTogglePanel={togglePanel} aiAgents={list.data?.ai_agents} />
                            ) : (
                                <CalmCenter list={list.data} filters={filters} opening={openingContact} onOpen={open} onView={(view) => setFilters((f) => ({ ...f, view, status: 'open' }))} />
                            )}
                        </div>
                        {conversation !== undefined && wide ? (
                            <aside className="igr:col-start-3 igr:row-start-1 igr:min-h-0 igr:overflow-y-auto igr:border-l igr:bg-background/60" aria-label={t('inbox.panel.title')}>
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
                                <SheetTitle className="igr:text-sm">{t('inbox.panel.title')}</SheetTitle>
                            </div>
                            <div className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:overscroll-contain">{conversation !== undefined ? <ContactPanel id={conversation} /> : null}</div>
                        </SheetContent>
                    </Sheet>
                    {premium.sheet}
                </TabsContent>
                <TabsContent value="metricas" className="igr:pb-6 igr:max-md:px-3 igr:md:pt-4">
                    <Suspense fallback={<TabLoading />}>
                        <MetricsTab />
                    </Suspense>
                </TabsContent>
                {canManage ? (
                    <TabsContent value="ajustes" className="igr:pb-6 igr:max-md:px-3 igr:md:pt-4">
                        <Suspense fallback={<TabLoading />}>
                            <SettingsTab />
                        </Suspense>
                    </TabsContent>
                ) : null}
            </Tabs>
        </div>
    );
}

/** Mientras baja el código de Métricas o Ajustes (una vez): el mismo esqueleto de las pantallas que cargan. */
function TabLoading() {
    return (
        <div className="igr:space-y-3" aria-busy>
            <Skeleton className="igr:h-24 igr:w-full" />
            <Skeleton className="igr:h-48 igr:w-full" />
        </div>
    );
}

/** Una cuenta desconectada o con error: se lee el historial, pero para responder hay que reconectarla. */
function AccountsNotice({ accounts, compact }: { accounts: InboxAccount[]; compact: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canFix = useCan('manageWorkspace');
    const first = accounts[0];
    if (!first) return null;
    const name = `${t(`inbox.channel.${first.channel}`)}${first.identity ? ` ${first.identity}` : ''}`;
    return (
        <Callout
            tone="warning"
            className={compact ? 'igr:mb-3 igr:py-2' : 'igr:mb-4'}
            title={t(first.status === 'error' ? 'inbox.accounts.errorTitle' : 'inbox.accounts.disconnectedTitle', { name, count: accounts.length })}
            action={
                canFix ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/conexiones?tarjeta=${first.channel}`}>
                            <RefreshCw aria-hidden />
                            {t('inbox.accounts.reconnect')}
                        </Link>
                    </Button>
                ) : undefined
            }
        >
            {/* En las conversaciones, una sola línea: el chat necesita el alto. */}
            {compact ? null : <span className="igr:max-sm:hidden">{t(canFix ? 'inbox.accounts.body' : 'inbox.accounts.bodyAskAdmin')}</span>}
        </Callout>
    );
}

/** El agente con IA a la vista: qué está haciendo (apagado, sugiere o responde solo) y el enlace a su configuración. */
function AgentLink({ compact = false }: { compact?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const agent = useAgentSettings(workspace.id);
    // Prendido pero sin IA no responde (0.26.1): «Sin IA», no «Responde».
    const state = agentChipState(agent.data?.settings, agent.data?.ai_available);
    if (compact) {
        // Celular: el ícono con un punto del estado; el nombre y el estado van en el nombre accesible.
        const label = state ? `${t('inbox.aiAgentLink')}: ${t(`inbox.agentState.${state}`)}` : t('inbox.aiAgentLink');
        return (
            <Button asChild size="icon" variant="ghost" className="igr:relative igr:size-8">
                <Link to={`/w/${workspace.id}/bandeja/agente`} aria-label={label} title={label}>
                    <Bot aria-hidden />
                    {state ? (
                        <span
                            className={cn(
                                'igr:absolute igr:top-1 igr:right-1 igr:size-2 igr:rounded-full igr:ring-2 igr:ring-background',
                                state === 'off' ? 'igr:bg-muted-foreground' : state === 'noAi' ? 'igr:bg-warning' : 'igr:bg-success',
                            )}
                            aria-hidden
                        />
                    ) : null}
                </Link>
            </Button>
        );
    }
    return (
        <Button asChild size="sm" variant="outline">
            <Link to={`/w/${workspace.id}/bandeja/agente`}>
                <Bot aria-hidden />
                {t('inbox.aiAgentLink')}
                {state ? (
                    <span
                        title={state === 'noAi' ? t('inbox.agentNoAi') : undefined}
                        className={cn(
                            'igr:ml-0.5 igr:rounded-full igr:px-1.5 igr:py-px igr:text-[11px] igr:font-medium',
                            state === 'off' ? 'igr:bg-muted igr:text-muted-foreground' : state === 'noAi' ? 'igr:bg-warning/12 igr:text-warning' : 'igr:bg-success/12 igr:text-success',
                        )}
                    >
                        {t(`inbox.agentState.${state}`)}
                    </span>
                ) : null}
            </Link>
        </Button>
    );
}

/**
 * «Avisos»: cómo te enteras de los chats (sonido, aviso del sistema, push con la app cerrada, correo o WhatsApp) y cómo
 * se ve el chat (0.9.0). El ícono dice si el sonido está encendido.
 */
function AlertsButton({ compact = false }: { compact?: boolean }) {
    const { t } = useTranslation();
    const sound = useChatPrefs((s) => s.sound);
    const [open, setOpen] = useState(false);
    return (
        <>
            {compact ? (
                <Button size="icon" variant="ghost" className="igr:size-8" onClick={() => setOpen(true)} aria-label={t('inbox.prefs.button')} title={t('inbox.prefs.button')}>
                    {sound ? <Bell aria-hidden /> : <BellOff aria-hidden />}
                </Button>
            ) : (
                <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                    {sound ? <Bell aria-hidden /> : <BellOff aria-hidden />}
                    <span className="igr:max-sm:sr-only">{t('inbox.prefs.button')}</span>
                </Button>
            )}
            <LazyPrefsDialog open={open} onOpenChange={setOpen} initialTab="alerts" />
        </>
    );
}

/** «Disponible»: mientras está encendido, la asignación automática puede darle conversaciones (se avisa cada minuto). */
function Availability({ compact = false }: { compact?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const presence = usePresence(workspace.id);
    const storageKey = `igr:inbox:available:${workspace.id}`;
    const [available, setAvailable] = useState(() => localStorage.getItem(storageKey) === '1');
    const { mutate } = presence;
    const first = useRef(true);

    useEffect(() => {
        localStorage.setItem(storageKey, available ? '1' : '0');
        // Al entrar sin estar disponible no hay nada que avisar; al apagarlo sí (para dejar de recibir).
        if (available || !first.current) mutate(available);
        first.current = false;
        if (!available) return undefined;
        const timer = window.setInterval(() => mutate(true), 60_000);
        return () => window.clearInterval(timer);
    }, [available, storageKey, mutate]);

    if (compact) {
        // Celular: solo el interruptor (la bolita se mueve); el estado va en el nombre accesible y en el título.
        const label = available ? t('inbox.available') : t('inbox.unavailable');
        return (
            <span className="igr:flex igr:h-8 igr:items-center igr:px-1" title={label}>
                <Switch size="sm" checked={available} onCheckedChange={setAvailable} aria-label={t('inbox.available')} />
            </span>
        );
    }
    return (
        <div className="igr:flex igr:h-8 igr:items-center igr:gap-2 igr:rounded-md igr:border igr:bg-card igr:px-2.5 igr:shadow-xs">
            <Switch size="sm" checked={available} onCheckedChange={setAvailable} label={available ? t('inbox.available') : t('inbox.unavailable')} className="igr:items-center" />
        </div>
    );
}

/** «Más» de la cabecera del celular: las otras pestañas de la bandeja (Métricas y, con permiso, Ajustes). */
function InboxMoreMenu({ canManage, onTab }: { canManage: boolean; onTab: (tab: Tab) => void }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button size="icon" variant="ghost" className="igr:size-8" aria-label={t('inbox.calm.more')} title={t('inbox.calm.more')}>
                    <MoreHorizontal aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="igr:w-48">
                <DropdownMenuItem onSelect={() => onTab('metricas')}>
                    <BarChart3 aria-hidden />
                    {t('inbox.tabs.metricas')}
                </DropdownMenuItem>
                {canManage ? (
                    <DropdownMenuItem onSelect={() => onTab('ajustes')}>
                        <Settings2 aria-hidden />
                        {t('inbox.tabs.ajustes')}
                    </DropdownMenuItem>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
