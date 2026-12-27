import { useQueryClient } from '@tanstack/react-query';
import {
    AlarmClock,
    ArrowLeft,
    Ban,
    Bell,
    Bot,
    BotOff,
    Check,
    CheckCircle2,
    ChevronDown,
    Circle,
    Clock,
    FlaskConical,
    Hand,
    Heart,
    ListChecks,
    MailOpen,
    MailX,
    MessageCircleOff,
    MoreHorizontal,
    Palette,
    PanelRight,
    Pause,
    PencilLine,
    Search,
    Settings2,
    Sparkles,
    Tag,
    UserCheck,
    UserRound,
    Users,
    UserX,
    X,
} from 'lucide-react';
import { memo, useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useMe } from '@/api/queries';
import { isMacPlatform } from '@/components/layout/Sidebar';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { HelpTip } from '@/components/ui/help-tip';
import { Tooltip } from '@/components/ui/tooltip';
import { EmptyState, ErrorState, StaleNotice } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { usePageVisible } from '@/hooks/usePageVisible';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useAgentSettings } from '@/features/agent/api';
import { useProcedureFromChat } from '@/features/agent/proceduresApi';
import { CaseStrip } from '@/features/cases/CaseStrip';
import { errorMessage } from '@/features/contacts/errors';
import { RelationshipMenu, relationshipIcon, relationshipLabel, useMarkRelationship } from '@/features/contacts/RelationshipMenu';
import { MAYBE_PERSONAL_LABEL, RELATIONSHIP_FLAGS, type Relationship, flagsOf, hasLimits, isBuiltin, isNonBusiness, useRelationshipTypes } from '@/features/contacts/relationship';
import { QuoteStrip } from '@/features/sales-quotes/QuoteStrip';
import { ActiveInstructions, HeaderCart, NoReplyNotice } from './AiChatExtras';
import { AiReviewCard } from './AiReview';
import { BlockedBar, useBlockDialog } from './Blocking';
import { CallButton } from './calls/CallButton';
import { inboxAgentLabel, inboxAgentOptions } from './aiAgents';
import { chatIsGone, inboxKeys, useConversation, useConversationActions, useFollowPerson, useInboxAgents } from './api';
import { ChannelBadge } from './ChannelIcon';
import { ChatIdentityLine } from './ChatIdentityLine';
import { ChatAdCard } from './ChatAd';
import { ChatMessages } from './ChatMessages';
import { ChatQuality, useTestFromChat } from './ChatQuality';
import { SnoozedBar } from './bulk/Snoozed';
import { useSnoozeDialog } from './bulk/SnoozeDialog';
import { ChatPremiumBridge } from './ChatPremium';
import { Composer } from './Composer';
import { FollowUpBar } from './FollowUpBar';
import { HoldCard } from './HoldCard';
import { LaterBar, useRemindDialog } from './Later';
import { LabelsMenu } from './LabelsMenu';
import { LazyPrefsDialog } from './LazyPrefsDialog';
import { accountBlock, type AiChatState, aiChatState, aiKeepsAfterHandoff, chatWhen, composerMode, formatLeft, handoffReasonKey, heldByOther, sellsOnline, WALLPAPER_CLASS, windowLeft } from './lib';
import { useNotAChatDialog } from './mail/NotAChat';
import { isGuest } from './mentions/guest';
import { GuestBar } from './mentions/GuestBar';
import { useNamedHere } from './mentions/useNamedHere';
import { OtherAssistantNotice } from './OtherAssistantNotice';
import { useCloseChat } from './outcomes/closing';
import { OutcomeDot } from './outcomes/OutcomeDot';
import { StatusMenu } from './outcomes/StatusMenu';
import { ChatRecapCard, ChatViewers, MenuKbd } from './Premium';
import { QualityInChat } from './quality/QualityInChat';
import { ChatSearchBar } from './search/ChatSearchBar';
import { openSearch } from './search/store';
import { ariaShortcut, shortcutOf, shortcutText } from './shortcuts';
import { isGone, teamAvailability, useInboxTeams, usePassToTeam } from './routing';
import { useUndoableActions } from './undo';
import { RenameContact } from './RenameContact';
import { PersonStatusLine } from './StatusMark';
import { TaskBar } from './TaskBar';
import { TeamQuestionCard } from './TeamQuestionCard';
import type { AiMode, AiSuggestion, ContactPanelData, ConversationDetail, ConversationStatus, InboxAiAgent } from './types';

/**
 * El chat de una conversación (memorizado desde la 0.42.0: la lista se refresca seguido y el chat no tiene que volver a
 * pintarse por eso): cabecera (contacto con su canal y nombre editable, la ventana en palabras, asignación,
 * estado y etiquetas), la barra de la IA, los mensajes con las notas internas en su lugar y el editor (0.9.0).
 */
export const ChatPane = memo(function ChatPane({
    id,
    onBack,
    onTogglePanel,
    panelOpen = false,
    aiAgents,
}: {
    id: string;
    onBack: () => void;
    onTogglePanel: () => void;
    /** El perfil del contacto está a la vista (columna o hoja): el botón del perfil se ve presionado (0.59.0). */
    panelOpen?: boolean;
    /** Los agentes de IA de la lista (0.23.0): nombres en la historia y «Cambiar de agente». */
    aiAgents?: InboxAiAgent[];
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useConversation(workspace.id, id);
    useFollowPerson(workspace.id, query.data);
    const actions = useConversationActions(workspace.id, id);
    const agent = useAgentSettings(workspace.id).data?.settings;
    const chatAgentOn = Boolean(agent?.enabled && agent.default_mode !== 'off');
    const relationshipTypes = useRelationshipTypes(workspace.id).data?.data;
    const [prefsOpen, setPrefsOpen] = useState(false);
    // «Sugerir respuesta» sobre un mensaje del cliente (0.16.0): la sugerencia va sobre el editor con sus fuentes.
    const [picked, setPicked] = useState<AiSuggestion | null>(null);
    // Estable (0.42.0): así las burbujas memorizadas del chat no se vuelven a pintar en cada render del panel.
    const { mutate: suggest } = actions.suggest;
    const suggestFor = useCallback(
        (messageId: string) =>
            suggest(messageId, {
                onSuccess: (r) =>
                    r.suggestion
                        ? setPicked({ id: `msg:${messageId}`, text: r.suggestion, flagged: false, sources: r.sources ?? [], files: r.files ?? [], message_id: messageId, asks: r.asks, wants: r.wants })
                        : toast.info(t('inbox.composer.noSuggestion')),
                onError: (e) => toast.error(errorMessage(e, t)),
            }),
        [suggest, t],
    );
    const { mutate: markRead } = actions.read;
    // Los mensajes sin leer son de quien lleva el chat: que lo abra quien solo nombraron no los deja leídos (0.88.0).
    const unread = isGuest(query.data) ? 0 : (query.data?.unread_count ?? 0);

    const visible = usePageVisible();
    // Leído solo si de verdad se ve (0.78.0): un mensaje que llega con la pestaña en segundo plano sigue sin leer.
    useEffect(() => {
        if (unread > 0 && visible) markRead();
    }, [unread, visible, markRead]);
    // A quien nombraron (0.88.0): abre en la nota y, al verla, deja de contar.
    const { mutate: seenByMe } = actions.named;
    useNamedHere(query.data, { fresh: query.isFetchedAfterMount, refetch: query.refetch, visible, onSeen: seenByMe });

    if (blockedByError(query)) {
        // El chat pasó a otra persona, se borró o el enlace es viejo: no es una falla ni hay nada que reintentar.
        if (chatIsGone(query.error)) {
            return (
                <div className="igr:flex igr:h-full igr:items-center igr:justify-center igr:p-6">
                    <EmptyState
                        size="compact"
                        bordered={false}
                        icon={MessageCircleOff}
                        title={t('inbox.chat.goneTitle')}
                        description={t('inbox.chat.goneBody')}
                        action={
                            <Button variant="outline" onClick={onBack}>
                                <ArrowLeft aria-hidden />
                                {t('inbox.chat.goneBack')}
                            </Button>
                        }
                    />
                </div>
            );
        }
        return (
            <div className="igr:p-4">
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            </div>
        );
    }
    if (!query.data) {
        return (
            <div className="igr:flex igr:h-full igr:flex-col">
                <div className="igr:flex igr:h-15 igr:items-center igr:gap-3 igr:border-b igr:px-4">
                    <Skeleton className="igr:size-9 igr:rounded-full" />
                    <div className="igr:flex-1 igr:space-y-2">
                        <Skeleton className="igr:h-3.5 igr:w-40" />
                        <Skeleton className="igr:h-3 igr:w-56" />
                    </div>
                </div>
                <div className={cn('igr:flex-1 igr:space-y-4 igr:p-5', WALLPAPER_CLASS.plain)}>
                    <Skeleton className="igr:h-14 igr:w-1/2 igr:rounded-2xl" />
                    <Skeleton className="igr:ml-auto igr:h-20 igr:w-3/5 igr:rounded-2xl" />
                    <Skeleton className="igr:h-10 igr:w-2/5 igr:rounded-2xl" />
                </div>
            </div>
        );
    }
    const c = query.data;
    const block = accountBlock(c.account);
    // En un correo manda lo que se eligió para los correos (0.96.0). Si ahí no hace nada, la barra de la IA no sale; pedirle una sugerencia sí se puede.
    const byMail = c.channel === 'email';
    const agentOn = byMail ? agent?.enabled === true : chatAgentOn;
    const mailCalm = byMail && c.ai_mode === 'off' && !c.ai_hold && (c.account?.mail?.ai ?? 'off') === 'off';
    const canSuggest = agentOn && !c.blocked && composerMode(c) === 'free' && block !== 'paused' && block !== 'off';
    // Con una acción en curso (0.79.0), la barra de la IA dice cómo va y deja detenerla, también en un chat personal.
    const task = c.task?.status === 'running' ? c.task : null;
    // La barra de la IA no sale en un chat bloqueado, con una acción en curso o de alguien a quien ella no atiende.
    const personal = Boolean(c.contact?.relationship) && c.contact?.relationship !== 'customer' && hasLimits(c.contact?.relationship, relationshipTypes);
    // Tampoco si lo contesta otro asistente (0.87.0): `OtherAssistantNotice` dice qué pasa y cómo recuperarlo.
    const showAi = !task && !c.blocked && !mailCalm && !heldByOther(c) && (!personal || flagsOf(c.contact?.relationship ?? '', relationshipTypes).ai);
    // A quien solo nombraron (0.88.0) se le quita lo que le toca a quien lleva el chat: su barra dice quién es.
    const guest = isGuest(c);

    return (
        <div className="igr:@container igr:flex igr:h-full igr:min-h-0 igr:flex-col">
            <ChatHeader c={c} onBack={onBack} onTogglePanel={onTogglePanel} panelOpen={panelOpen} onOpenPrefs={() => setPrefsOpen(true)} ai={showAi && agentOn && c.status !== 'closed'} />
            {showingStale(query) ? <StaleNotice /> : null}
            {guest ? <GuestBar c={c} /> : personal ? <PersonalBanner c={c} /> : <MaybePersonalBanner c={c} />}
            <OtherAssistantNotice c={c} />
            {showAi ? <AiBar c={c} agentOn={agentOn} aiAgents={aiAgents} /> : null}
            {task ? <TaskBar key={task.id} c={c} task={task} /> : null}
            {c.hold && !guest ? <HoldCard key={c.hold.id} c={c} hold={c.hold} /> : null}
            {/* Sus casos (0.91.0): cuál, en qué va y hasta cuándo se responde; un toque lo abre a un lado. A quien solo nombraron no le salen. */}
            {guest ? null : <CaseStrip key={c.id} chat={c.id} cases={c.cases ?? []} />}
            {/* En qué va su cotización y qué sigue (0.92.0): a quien solo nombraron no le toca. */}
            {guest ? null : <QuoteStrip quotes={c.quotes} />}
            {guest ? null : <QualityInChat c={c} />}
            <ChatRecapCard conversationId={c.id} />
            {c.ad ? <ChatAdCard key={c.ad.image ?? c.ad.at} ad={c.ad} /> : null}
            <ChatSearchBar conversationId={c.id} />
            <div className="igr:relative igr:flex igr:min-h-0 igr:flex-1 igr:flex-col">
                <ChatMessages
                    c={c}
                    onSuggest={canSuggest ? suggestFor : undefined}
                    suggestingId={actions.suggest.isPending ? (actions.suggest.variables ?? null) : null}
                    aiAgents={aiAgents}
                />
            </div>
            <AiReviewCard c={c} />
            <TeamQuestionCard c={c} />
            <SnoozedBar c={c} />
            <LaterBar c={c} />
            {guest ? null : <FollowUpBar c={c} />}
            {/* Bloqueada (0.80.0), no se le puede escribir: en lugar del editor, hasta dónde llega el bloqueo y «Desbloquear». */}
            {c.blocked ? (
                <BlockedBar c={c} blocked={c.blocked} />
            ) : (
                // En el celular se esconde mientras se le contesta a la IA (0.87.0): cabe la tarjeta con el teclado abierto y no hay dos cajas.
                <div className="igr:max-md:peer-focus-within/question:hidden">
                    <Composer c={c} agentOn={agentOn} picked={picked} onPickedDone={() => setPicked(null)} />
                </div>
            )}
            <ChatPremiumBridge c={c} agentOn={agentOn} canSuggest={canSuggest} />
            <LazyPrefsDialog open={prefsOpen} onOpenChange={setPrefsOpen} initialTab="look" />
        </div>
    );
});

/**
 * La cabecera del chat en una sola franja de 60 px (0.59.0; una sola desde la v5): avatar y nombre (los dos abren el
 * perfil), el lápiz para cambiar el nombre, la nota (0.88.0: antes iba abajo y casi nunca cabía) y, debajo, cuánto queda de
 * la ventana de 24 h, el carrito, la relación y las etiquetas; a la derecha, las acciones como íconos con su nombre en un tooltip y, al final, el botón del
 * perfil (también en el celular, 0.63.1). Las etiquetas cortas (a quién está asignado, el estado) solo salen cuando el
 * chat tiene ancho (consultas de contenedor: el ancho del chat cambia con la barra lateral y el perfil, no con la
 * pantalla), así nada se parte en dos renglones y el nombre nunca se pierde.
 */
export function ChatHeader({
    c,
    onBack,
    onTogglePanel,
    panelOpen,
    onOpenPrefs,
    ai = false,
}: {
    c: ConversationDetail;
    onBack: () => void;
    onTogglePanel: () => void;
    panelOpen: boolean;
    onOpenPrefs: () => void;
    /** La IA puede atender este chat: en el celular, sus opciones van en «Más» (0.81.0). */
    ai?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const me = useMe().data?.user.id;
    const undoable = useUndoableActions(c, me);
    const closer = useCloseChat(me);
    // Si el perfil del contacto ya se cargó, se sabe si tiene un lead abierto (marcarlo como personal lo saca del embudo).
    const panel = useQueryClient().getQueryData<ContactPanelData>(inboxKeys.panel(workspace.id, c.id));
    // Celular: la relación, las etiquetas y las notas van plegadas para dejarle la pantalla a los mensajes; se abren desde «Más».
    const [tools, setTools] = useState(false);
    // «Llamar» (0.36.0): con las llamadas de WhatsApp de la plataforma, el permiso «Contestar llamadas» y el número del chat.
    const canCall = useCan('answerCalls') && workspace.calls?.enabled === true;
    const panelLabel = t(panelOpen ? 'inbox.panel.hide' : 'inbox.panel.toggle');
    const guest = isGuest(c);
    // En el celular el chat ocupa la pantalla entera: el nombre es el título de la página (0.84.0).
    const Title = useMedia(PHONE_QUERY) ? 'h1' : 'h2';

    return (
        // Una cuadrícula y no dos franjas (v5): con ancho, la relación, las etiquetas y la nota van debajo del nombre, al
        // lado de la ventana de 24 h; sin ancho, en su propia línea (y en el celular, plegadas detrás de «Más»).
        <div className="igr:grid igr:min-h-15 igr:shrink-0 igr:grid-cols-[auto_minmax(0,1fr)_auto] igr:items-center igr:gap-x-2 igr:border-b igr:bg-card igr:px-2 igr:py-2 igr:md:gap-x-3 igr:md:px-4 igr:@2xl:grid-cols-[auto_auto_minmax(0,1fr)_auto]">
            <div className="igr:row-span-2 igr:flex igr:items-center igr:gap-1">
                <Button size="icon" variant="ghost" className="igr:size-8 igr:shrink-0 igr:pointer-coarse:size-10 igr:md:hidden" onClick={onBack} aria-label={t('inbox.back')}>
                    <ArrowLeft aria-hidden />
                </Button>
                <button
                    type="button"
                    onClick={onTogglePanel}
                    className="igr:relative igr:shrink-0 igr:rounded-full igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                    aria-label={panelLabel}
                    tabIndex={-1}
                >
                    <Avatar name={c.contact?.name} seed={c.contact?.id} className="igr:size-10 igr:text-support" />
                    <ChannelBadge channel={c.channel} />
                </button>
            </div>
            <div className="igr:group igr:flex igr:min-w-0 igr:items-center igr:gap-2 igr:self-end igr:@2xl:col-span-2">
                <Title className="igr:flex igr:min-w-0 igr:items-center igr:gap-0.5 igr:text-body igr:leading-6 igr:font-semibold igr:tracking-tight">
                    {/* Tocar el nombre también abre el perfil, como en WhatsApp (el botón de la derecha es el camino con teclado). */}
                    <button type="button" onClick={onTogglePanel} tabIndex={-1} className="igr:min-w-0 igr:truncate igr:text-left igr:outline-none">
                        {c.contact?.name ?? t('inbox.unknownContact')}
                    </button>
                    {/* En el celular el nombre se cambia desde el perfil: aquí le quitaba sitio al nombre. */}
                    {c.contact && !guest ? (
                        <RenameContact
                            conversationId={c.id}
                            name={c.contact.name}
                            className="igr:size-6 igr:shrink-0 igr:text-muted-foreground igr:opacity-0 igr:max-md:hidden igr:group-hover:opacity-100 igr:focus-visible:opacity-100 igr:pointer-coarse:opacity-60"
                        />
                    ) : null}
                </Title>
                <ChatQuality c={c} title />
            </div>
            <div className="igr:col-start-2 igr:row-start-2 igr:flex igr:h-5 igr:min-w-0 igr:items-center igr:gap-x-2 igr:self-start igr:overflow-hidden igr:@2xl:h-6">
                {/* En el celular el estado se cambia desde «Más»; si está en espera, se dice aquí. */}
                {c.status === 'pending' ? (
                    <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-foreground igr:md:hidden">
                        <Clock className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
                        {t('inbox.chat.statusValue.pending')}
                    </span>
                ) : null}
                {/* Sin ancho para los dos, primero si ya comprobó quién es (0.90.0): el sitio está en el perfil. */}
                <div className={cn('igr:contents', c.identity && !accountBlock(c.account) && 'igr:@max-2xl:hidden')}>
                    <WindowLine c={c} />
                </div>
                {c.identity ? <ChatIdentityLine identity={c.identity} /> : null}
                {sellsOnline(workspace) ? (
                    <span className="igr:min-w-0">
                        <HeaderCart conversationId={c.id} />
                    </span>
                ) : null}
            </div>
            {guest ? null : (
                <div
                    id={`chat-tools-${c.id}`}
                    className={cn(
                        'igr:col-span-full igr:row-start-3 igr:-mx-1.5 igr:flex igr:h-7 igr:min-w-0 igr:items-center igr:gap-1 igr:overflow-hidden igr:text-caption igr:@2xl:col-span-1 igr:@2xl:col-start-3 igr:@2xl:row-start-2 igr:@2xl:h-6 igr:@2xl:self-start',
                        !tools && 'igr:max-md:hidden',
                    )}
                >
                    {c.contact ? (
                        <RelationshipMenu
                            contactId={c.contact.id}
                            value={c.contact.relationship}
                            hasOpenLead={Boolean(panel?.lead)}
                            align="start"
                            className="igr:h-6 igr:shrink-0 igr:gap-1 igr:border-transparent igr:bg-transparent igr:px-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground igr:shadow-none igr:hover:border-transparent igr:hover:bg-accent igr:hover:text-foreground igr:[&_svg]:size-3.5"
                        />
                    ) : null}
                    <LabelsMenu c={c} />
                    <span className="igr:ml-auto igr:min-w-0 igr:shrink-0 igr:@2xl:ml-1">
                        <ChatQuality c={c} />
                    </span>
                </div>
            )}
            <div className="igr:col-start-3 igr:row-span-2 igr:row-start-1 igr:flex igr:shrink-0 igr:items-center igr:gap-0.5 igr:@2xl:col-start-4">
                <ChatViewers conversationId={c.id} me={me} />
                {canCall && !guest && c.account?.calls === true ? <CallButton conversationId={c.id} name={c.contact?.name ?? null} /> : null}
                {guest ? null : <AssigneeMenu c={c} onGone={onBack} />}
                {guest ? null : <StatusMenu c={c} me={me} onStatus={undoable.setStatus} />}
                <ChatMoreMenu
                    c={c}
                    onOpenPrefs={onOpenPrefs}
                    onLeave={onBack}
                    onStatus={(to) => (to === 'closed' ? closer.start(c) : undoable.setStatus(to))}
                    onOutcome={c.status === 'closed' && closer.settings && closer.counts(c) ? () => closer.reopen(c) : undefined}
                    tools={{ shown: tools, toggle: () => setTools((v) => !v) }}
                    ai={ai}
                />
                {/* El perfil siempre tiene su botón, también en el celular (0.63.1: en la 0.59.0 se quitó y el perfil quedó
                    escondido detrás de la foto). Para no quitarle espacio al nombre, «Relación, etiquetas y notas» pasó al
                    menú «Más» en el celular. */}
                <Tooltip content={panelLabel} side="bottom">
                    <Button size="icon" variant={panelOpen ? 'secondary' : 'ghost'} className="igr:size-8 igr:pointer-coarse:size-10" onClick={onTogglePanel} aria-label={panelLabel} aria-pressed={panelOpen}>
                        <PanelRight aria-hidden />
                    </Button>
                </Tooltip>
            </div>
        </div>
    );
}

/**
 * «Más» del chat (0.27.0, C8): lo que no se usa en cada mensaje sale de la cabecera. «Apariencia del chat» y, para quien
 * administra la bandeja, mejorar a la IA con este chat: «Convertir en procedimiento» (0.17.0: la IA redacta, sin datos
 * del cliente, cómo se resolvió; queda en «Por revisar» y no se usa hasta que lo apruebes) y «Guardar como caso de
 * prueba» (0.18.0). En el celular es el único «Más» del chat (0.81.0): también trae lo de la barra de la IA y, desde la
 * 0.84.0, cerrar el chat o dejarlo en espera, con su nombre (arriba era un círculo sin texto).
 */
export function ChatMoreMenu({
    c,
    onOpenPrefs,
    onLeave,
    onStatus,
    onOutcome,
    tools,
    ai = false,
}: {
    c: ConversationDetail;
    onOpenPrefs: () => void;
    /** Volver a la lista. */
    onLeave?: () => void;
    /** Cambiar el estado, con «Deshacer» (celular). */
    onStatus?: (status: ConversationStatus) => void;
    /** «Cambiar cómo terminó» un chat cerrado (celular, 0.88.0); en el computador va en el menú del estado. */
    onOutcome?: () => void;
    tools?: { shown: boolean; toggle: () => void };
    ai?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const toProcedure = useProcedureFromChat(workspace.id);
    const toTest = useTestFromChat(c);
    const remind = useRemindDialog(c);
    const snooze = useSnoozeDialog(c);
    const blocking = useBlockDialog(c);
    const notAChat = useNotAChatDialog(c);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const drafting = () => toast.info(t('inbox.calm.drafting'));
    const { unread } = useConversationActions(workspace.id, c.id);
    // A quien solo nombraron (0.88.0) le queda lo que no cambia el chat: cómo se ve y buscar.
    const guest = isGuest(c);
    // Lo que pone el cursor en otro campo corre cuando el menú ya se cerró: mientras está abierto, el foco es suyo.
    const after = useRef<(() => void) | null>(null);
    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button size="icon" variant="ghost" className="igr:size-8 igr:pointer-coarse:size-10" aria-label={t('inbox.calm.moreChat')} title={t('inbox.calm.moreChat')}>
                        <MoreHorizontal aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    align="end"
                    className="igr:w-72"
                    onCloseAutoFocus={(e) => {
                        const run = after.current;
                        if (run === null) return;
                        after.current = null;
                        e.preventDefault();
                        run();
                    }}
                >
                    {onStatus && !guest ? (
                        <div className="igr:md:hidden">
                            {STATUS_ACTIONS.filter((a) => a.to !== c.status).map(({ to, key, Icon }) => (
                                <DropdownMenuItem key={to} onSelect={() => onStatus(to)}>
                                    <Icon aria-hidden />
                                    {t(key)}
                                </DropdownMenuItem>
                            ))}
                            {c.status === 'closed' ? null : (
                                <DropdownMenuItem onSelect={snooze.open}>
                                    <AlarmClock aria-hidden />
                                    {t('inboxBulk.do.snooze')}
                                </DropdownMenuItem>
                            )}
                            {onOutcome ? (
                                <DropdownMenuItem onSelect={onOutcome}>
                                    <PencilLine aria-hidden />
                                    {t('closeChat.change')}
                                </DropdownMenuItem>
                            ) : null}
                            <DropdownMenuSeparator />
                        </div>
                    ) : null}
                    {tools && !guest ? (
                        // Celular: la franja de la relación, las etiquetas y la calidad va plegada; desde la 0.63.1 se abre aquí.
                        <DropdownMenuItem onSelect={tools.toggle} className="igr:md:hidden" aria-controls={`chat-tools-${c.id}`}>
                            <Tag aria-hidden />
                            {t(tools.shown ? 'inbox.chat.toolsHide' : 'inbox.chat.toolsShow')}
                        </DropdownMenuItem>
                    ) : null}
                    <DropdownMenuItem onSelect={() => (after.current = () => openSearch(c.id))}>
                        <Search aria-hidden />
                        {t('inboxSearch.title')}
                        <MenuKbd keys={shortcutOf('search')} />
                    </DropdownMenuItem>
                    {guest ? null : (
                        <DropdownMenuItem onSelect={remind.open}>
                            <Bell aria-hidden />
                            {t('inbox.later.remind')}
                        </DropdownMenuItem>
                    )}
                    {onLeave && !guest && c.status !== 'closed' ? (
                        // Sale del chat: si siguiera abierto, se volvería a marcar leído (0.78.0).
                        <DropdownMenuItem
                            onSelect={() => {
                                unread.mutate(undefined, { onError: fail });
                                onLeave();
                            }}
                        >
                            <MailOpen aria-hidden />
                            {t('inbox.chat.markUnread')}
                        </DropdownMenuItem>
                    ) : null}
                    <DropdownMenuItem onSelect={onOpenPrefs}>
                        <Palette aria-hidden />
                        {t('inbox.prefs.lookButton')}
                    </DropdownMenuItem>
                    {ai && !guest ? (
                        <div className="igr:md:hidden">
                            <DropdownMenuSeparator />
                            <DropdownMenuLabel>{t('inbox.aiBar.inChat')}</DropdownMenuLabel>
                            <AiModeItems c={c} />
                        </div>
                    ) : null}
                    {canManage ? (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuLabel>{t('inbox.calm.improveAi')}</DropdownMenuLabel>
                            <DropdownMenuItem
                                className="igr:items-start"
                                disabled={toProcedure.isPending}
                                onSelect={() => {
                                    drafting();
                                    toProcedure.mutate(c.id, {
                                        onSuccess: () => toast.success(t('inbox.chat.procedureDrafted'), t('inbox.chat.procedureDraftedHelp')),
                                        onError: fail,
                                    });
                                }}
                            >
                                <ListChecks className="igr:mt-0.5" aria-hidden />
                                <span>
                                    <span className="igr:block igr:font-medium">{t('inbox.chat.toProcedure')}</span>
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('inbox.calm.procedureHelp')}</span>
                                </span>
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                className="igr:items-start"
                                disabled={toTest.pending}
                                onSelect={() => {
                                    drafting();
                                    toTest.start();
                                }}
                            >
                                <FlaskConical className="igr:mt-0.5" aria-hidden />
                                <span>
                                    <span className="igr:block igr:font-medium">{t('inbox.chat.toTest')}</span>
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('inbox.calm.testHelp')}</span>
                                </span>
                            </DropdownMenuItem>
                        </>
                    ) : null}
                    {c.contact && !c.blocked && !guest ? (
                        <>
                            <DropdownMenuSeparator />
                            {c.channel === 'email' ? (
                                <DropdownMenuItem className="igr:items-start" onSelect={notAChat.open}>
                                    <MailX className="igr:mt-0.5" aria-hidden />
                                    <span>
                                        <span className="igr:block">{t('otherMail.not.action')}</span>
                                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('otherMail.not.actionHelp')}</span>
                                    </span>
                                </DropdownMenuItem>
                            ) : null}
                            <DropdownMenuItem onSelect={blocking.open} className="igr:text-destructive">
                                <Ban aria-hidden />
                                {t('inbox.block.action')}
                            </DropdownMenuItem>
                        </>
                    ) : null}
                </DropdownMenuContent>
            </DropdownMenu>
            {toTest.dialog}
            {remind.dialog}
            {snooze.dialog}
            {blocking.dialog}
            {notAChat.dialog}
        </>
    );
}

/**
 * A quién está asignado el chat: «Asignarme» primero, luego el equipo (con quién está disponible), «Pasar a un equipo»
 * (0.39.0; los equipos se piden al abrir el menú) y «Sin asignar». Sin dueño y en un equipo, dice «Cola de Ventas».
 */
function AssigneeMenu({ c, onGone }: { c: ConversationDetail; onGone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seesAll = useCan('viewAllContacts');
    const me = useMe().data?.user.id;
    const [open, setOpen] = useState(false);
    // Las personas se piden al montar (el menú abre con la lista) y se refrescan al abrirlo y cada minuto mientras está
    // abierto (0.42.0); cerrado no consulta.
    const agents = useInboxAgents(workspace.id, open);
    const onOpenChange = (next: boolean) => {
        setOpen(next);
        if (next && !agents.isFetching) void agents.refetch();
    };
    const teams = useInboxTeams(workspace.id, open || c.team != null);
    const pass = usePassToTeam(workspace.id, c.id);
    // Asignar se hace en el momento y el aviso ofrece «Deshacer» (0.19.0).
    const undoable = useUndoableActions(c, me);
    const assign = (id: string | null, name?: string | null) => undoable.assign(id, name);
    const toTeam = (teamId: string | null, name?: string) =>
        pass.mutate(teamId, {
            onSuccess: (data) => {
                toast.success(teamId ? t('inbox.teams.passed', { name: name ?? '' }) : t('inbox.teams.leftTeam'));
                if (isGone(data)) onGone();
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    const list = agents.data?.data ?? [];
    const teamList = teams.data?.data ?? [];
    const queue = c.assignee === null && c.team ? t('inbox.teams.queueOf', { name: c.team.name }) : null;
    const who = c.assignee ? (c.assignee.id === me ? t('inbox.chat.you') : (c.assignee.name ?? t('inbox.chat.team'))) : (queue ?? t('inbox.chat.unassigned'));
    return (
        <DropdownMenu open={open} onOpenChange={onOpenChange}>
            <DropdownMenuTrigger asChild>
                <Button
                    size="sm"
                    variant="ghost"
                    className="igr:h-8 igr:max-w-40 igr:gap-1 igr:px-1.5 igr:text-foreground igr:pointer-coarse:h-10 igr:pointer-coarse:min-w-10 igr:@2xl:gap-1.5 igr:@2xl:px-2"
                    aria-label={`${t('inbox.chat.assignee')}: ${who}`}
                    title={`${t('inbox.chat.assignee')}: ${who}`}
                >
                    {c.assignee ? <Avatar name={c.assignee.name} seed={c.assignee.id} size="xs" /> : queue ? <Users aria-hidden /> : <UserRound aria-hidden />}
                    <span className="igr:truncate igr:@max-2xl:sr-only">{who}</span>
                    <ChevronDown className="igr:size-3.5 igr:opacity-60 igr:@max-md:hidden" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="igr:w-60">
                <DropdownMenuLabel>{t('inbox.chat.assignee')}</DropdownMenuLabel>
                {me && c.assignee?.id !== me ? (
                    <DropdownMenuItem onSelect={() => assign(me)}>
                        <UserCheck aria-hidden />
                        {t('inbox.chat.assignMe')}
                        <MenuKbd keys={shortcutOf('assignMe')} />
                    </DropdownMenuItem>
                ) : null}
                {seesAll
                    ? list
                          .filter((a) => a.id !== me)
                          .map((a) => (
                              <DropdownMenuItem key={a.id} onSelect={() => assign(a.id, a.name)}>
                                  <Avatar name={a.name} seed={a.id} size="xs" />
                                  {/* 0.88.0: por qué no está y cuándo vuelve; se le puede asignar igual. */}
                                  <span className="igr:min-w-0 igr:flex-1">
                                      <span className="igr:block igr:truncate">{a.name}</span>
                                      <PersonStatusLine person={a} />
                                  </span>
                                  {c.assignee?.id === a.id ? <Check className="igr:text-primary" aria-hidden /> : null}
                              </DropdownMenuItem>
                          ))
                    : null}
                {teamList.length > 0 ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel>{t('inbox.teams.passTo')}</DropdownMenuLabel>
                        {teamList.map((tm) => (
                            <DropdownMenuItem key={tm.id} disabled={pass.isPending} onSelect={() => (c.team?.id === tm.id ? undefined : toTeam(tm.id, tm.name))}>
                                <Users aria-hidden />
                                <span className="igr:flex-1 igr:truncate">{tm.name}</span>
                                <span className="igr:text-caption igr:text-muted-foreground">{t('inbox.teams.onlineShort', { count: teamAvailability(tm).online })}</span>
                                {c.team?.id === tm.id ? <Check className="igr:text-primary" aria-hidden /> : null}
                            </DropdownMenuItem>
                        ))}
                        {c.team ? (
                            <DropdownMenuItem disabled={pass.isPending} onSelect={() => toTeam(null)}>
                                <X aria-hidden />
                                {t('inbox.teams.leave')}
                            </DropdownMenuItem>
                        ) : null}
                    </>
                ) : null}
                {c.assignee ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={() => assign(null)}>
                            <UserX aria-hidden />
                            {t('inbox.chat.unassign')}
                        </DropdownMenuItem>
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Lo que se hace con el estado, en palabras (el menú «Más» del celular). Cerrar va primero: es lo que más se usa. */
const STATUS_ACTIONS = [
    { to: 'closed', key: 'inbox.chat.statusDo.close', Icon: CheckCircle2 },
    { to: 'pending', key: 'inbox.chat.statusDo.hold', Icon: Clock },
    { to: 'open', key: 'inbox.chat.statusDo.open', Icon: Circle },
] as const;

/**
 * Un chat de familia, amigos, equipo o proveedores (lote 0.4.2): qué deja de pasar (lead, IA, marketing, métricas) y
 * cómo quitar la marca.
 */
function PersonalBanner({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { mark, pending } = useMarkRelationship();
    const types = useRelationshipTypes(workspace.id).data?.data;
    const relationship = c.contact?.relationship;
    if (!c.contact || !relationship || !hasLimits(relationship, types)) return null;
    const contactId = c.contact.id;
    const flags = flagsOf(relationship, types);
    const label = relationshipLabel(t, relationship, types);
    // Familia, equipo y proveedor dicen lo de siempre; un tipo propio dice qué tiene apagado (0.11.0).
    const off = RELATIONSHIP_FLAGS.filter((f) => !flags[f]).map((f) => t(`inbox.personal.effects.${f}`));
    const body = isBuiltin(relationship)
        ? t('inbox.personal.body')
        : `${new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(off)}. ${t('inbox.personal.youCan')}`;
    return (
        <div className="igr:border-b igr:px-3 igr:py-2 igr:md:px-4">
            <Callout
                tone="neutral"
                icon={relationshipIcon(relationship, types)}
                title={isNonBusiness(relationship, types) && isBuiltin(relationship) ? t('inbox.personal.title', { relationship: label }) : t('inbox.personal.customTitle', { name: label })}
                action={
                    <Button size="sm" variant="outline" loading={pending} onClick={() => mark(contactId, null)}>
                        {t('contacts.relationship.clear')}
                    </Button>
                }
            >
                {body}
            </Callout>
        </div>
    );
}

/**
 * La IA leyó el chat como charla de familia o amigos (`posible_personal`) y el contacto no está marcado: se pregunta
 * una vez, con un clic para cada respuesta; las dos quitan la etiqueta.
 */
function MaybePersonalBanner({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const { mark, pending } = useMarkRelationship();
    if (!c.contact || (c.contact.relationship ?? null) !== null || !c.labels.includes(MAYBE_PERSONAL_LABEL)) return null;
    const contactId = c.contact.id;
    const answer = (relationship: Relationship) =>
        mark(contactId, relationship, () => actions.labels.mutate({ remove: [MAYBE_PERSONAL_LABEL] }));
    return (
        <div className="igr:border-b igr:px-3 igr:py-2 igr:md:px-4">
            <Callout
                tone="info"
                icon={Heart}
                title={t('inbox.personal.maybeTitle')}
                action={
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button size="sm" variant="outline" disabled={pending} onClick={() => answer('personal')}>
                            <Heart aria-hidden />
                            {t('inbox.personal.maybeYes')}
                        </Button>
                        <Button size="sm" variant="ghost" disabled={pending} onClick={() => answer('customer')}>
                            <UserCheck aria-hidden />
                            {t('inbox.personal.maybeNo')}
                        </Button>
                    </div>
                }
            >
                {t('inbox.personal.maybeBody')}
            </Callout>
        </div>
    );
}

/** Un fragmento como frase: con la primera letra en mayúscula. */
const sentence = (text: string) => text.charAt(0).toUpperCase() + text.slice(1);

/**
 * El color de la franja va solo en su ícono (v5): el ámbar es de lo que pide a una persona y el violeta, de la IA. Con el
 * fondo pintado, cada chat atendido por la IA parecía un aviso.
 */
const BAR_TONE: Record<Exclude<AiChatState, 'agent_off' | 'closed' | 'other'>, { icon: string; Icon: typeof Bot }> = {
    handoff: { icon: 'igr:text-warning-icon', Icon: Hand },
    team: { icon: 'igr:text-muted-foreground', Icon: Pause },
    auto: { icon: 'igr:text-ai-icon', Icon: Bot },
    assist: { icon: 'igr:text-ai-icon', Icon: Sparkles },
    off: { icon: 'igr:text-muted-foreground', Icon: BotOff },
};

/** Los botones de la barra de la IA: bajos, para que la barra sea una sola línea delgada (0.25.1); con el dedo, de 40 px. */
const BAR_BUTTON = 'igr:h-7 igr:shrink-0 igr:gap-1 igr:px-2.5 igr:text-caption igr:pointer-coarse:h-10 igr:pointer-coarse:text-support igr:[&_svg]:size-3.5';

/** Cómo atiende la IA este chat y sus ajustes: en «Más» de su barra y, en el celular, en «Más» del chat (0.81.0). */
function AiModeItems({ c, autoClassName }: { c: ConversationDetail; autoClassName?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const undoable = useUndoableActions(c, useMe().data?.user.id);
    const state = aiChatState(c, true);
    return (
        <>
            {(['auto', 'assist', 'off'] as const)
                .filter((m) => m !== state)
                .map((m) => (
                    <DropdownMenuItem key={m} onSelect={() => undoable.setAiMode(m)} className={cn('igr:items-start', m === 'auto' && autoClassName)}>
                        {m === 'auto' ? <Bot className="igr:mt-0.5" aria-hidden /> : m === 'assist' ? <Sparkles className="igr:mt-0.5" aria-hidden /> : <BotOff className="igr:mt-0.5" aria-hidden />}
                        <span>
                            <span className="igr:block igr:font-medium">{m === 'auto' && (state === 'handoff' || state === 'team') ? t('inbox.aiBar.giveBack') : t(`inbox.aiBar.mode.${m}`)}</span>
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`inbox.aiBar.modeHelp.${m}`)}</span>
                        </span>
                    </DropdownMenuItem>
                ))}
            <DropdownMenuSeparator />
            <DropdownMenuItem asChild>
                <Link to={`/w/${workspace.id}/bandeja/agente`}>
                    <Settings2 aria-hidden />
                    {t('inbox.ai.configure')}
                </Link>
            </DropdownMenuItem>
        </>
    );
}

/**
 * Qué hace la IA en este chat, en una sola línea delgada (0.25.1; antes, un recuadro de dos o tres líneas que en el
 * celular le quitaba un tercio de la pantalla a los mensajes): el ícono, qué pasa en pocas palabras (en el escritorio,
 * también el porqué) y la acción que toca —«Tomar», «Devolver a la IA»— con el resto en «Más». Tocar el texto despliega
 * el detalle: por qué, hasta cuándo, qué agente atiende y el resumen que dejó la IA al pasar el chat.
 */
export function AiBar({ c, agentOn, aiAgents }: { c: ConversationDetail; agentOn: boolean; aiAgents?: InboxAiAgent[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const me = useMe().data?.user.id;
    const actions = useConversationActions(workspace.id, c.id);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    // Devolver a la IA lleva «Deshacer» (0.19.0).
    const undoable = useUndoableActions(c, me);
    const setMode = (mode: AiMode) => undoable.setAiMode(mode);
    const take = () => actions.take.mutate(undefined, { onError: fail });
    const mac = isMacPlatform();
    const keyHint = (action: 'take' | 'giveBack') => ({ title: shortcutText(shortcutOf(action), mac), 'aria-keyshortcuts': ariaShortcut(shortcutOf(action), mac) });
    const state = aiChatState(c, agentOn);
    const when = (iso: string) => chatWhen(iso, workspace.locale, workspace.timezone, new Date(), t);
    const busy = undoable.busy || actions.take.isPending;
    const [open, setOpen] = useState(false);
    // A quien solo nombraron (0.88.0) le dice qué hace la IA, sin los botones de quien lleva el chat.
    const guest = isGuest(c);

    if (state === 'closed') {
        // Un chat cerrado no lo atiende nadie (0.81.0): se dice eso y cómo se vuelve a abrir, no «La IA atiende este chat».
        return (
            <div className="igr:border-b igr:bg-muted/50">
                <div className="igr:flex igr:min-h-10 igr:items-center igr:gap-2 igr:px-3 igr:py-1 igr:text-support igr:md:px-4" role="status">
                    <CheckCircle2 className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                    <p className="igr:min-w-0 igr:flex-1">
                        <span className="igr:font-medium igr:text-foreground">{t('inbox.aiBar.closed')}</span>
                        {c.outcome ? (
                            <span className="igr:font-medium igr:whitespace-nowrap igr:text-foreground">
                                <span className="igr:font-normal igr:text-muted-foreground"> · </span>
                                <OutcomeDot color={c.outcome.color} className="igr:mr-1.5 igr:inline-block igr:align-middle" />
                                {c.outcome.name}
                            </span>
                        ) : null}
                        <span className="igr:text-muted-foreground"> · {t('inbox.aiBar.closedHelp')}</span>
                    </p>
                    {guest ? null : (
                        <Button size="sm" variant="ghost" className={BAR_BUTTON} disabled={busy} onClick={() => undoable.setStatus('open')}>
                            {t('inbox.aiBar.reopen')}
                        </Button>
                    )}
                </div>
                <ActiveInstructions c={c} />
            </div>
        );
    }
    if (state === 'agent_off') {
        if (guest) return null;
        return (
            <p className="igr:flex igr:min-h-10 igr:items-center igr:gap-2 igr:border-b igr:px-3 igr:py-1 igr:text-support igr:text-muted-foreground igr:md:px-4">
                <BotOff className="igr:size-4 igr:shrink-0" aria-hidden />
                {t('inbox.aiBar.agentOff')}
                <Link to={`/w/${workspace.id}/bandeja/agente`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                    {t('inbox.aiBar.turnOn')}
                </Link>
            </p>
        );
    }
    if (state === 'other') return null; // lo dice `OtherAssistantNotice` (0.87.0)
    const tone = BAR_TONE[state];
    const keeps = aiKeepsAfterHandoff(c);
    // La IA caída (0.77.0): ni «sigue respondiendo» ni es del cliente; vuelve sola.
    const outage = keeps && c.handoff_reason === 'ai_unavailable';
    const why = t(`inbox.handoff.reasons.${handoffReasonKey(c.handoff_reason)}`, { defaultValue: t('inbox.handoff.reasons.other') });
    // Lo que se lee en la línea: corto, para que quepa con el botón en un celular.
    const line = (() => {
        switch (state) {
            case 'handoff':
                return t(outage ? 'inbox.aiBar.line.outage' : keeps ? 'inbox.aiBar.line.handoffKeeps' : guest ? 'named.guest.handoff' : 'inbox.aiBar.handoff');
            case 'team':
                return c.ai_resume_at ? t('inbox.aiBar.line.teamBack', { when: when(c.ai_resume_at) }) : t('inbox.aiBar.line.teamBackOnClose');
            case 'auto':
                if (c.ai_status?.reply_at) return t('inbox.aiBar.line.autoWaits', { when: when(c.ai_status.reply_at) });
                return t(c.ai_status?.team_hours ? 'inbox.aiBar.line.autoTeamHours' : 'inbox.aiBar.line.auto');
            case 'assist':
                return t('inbox.aiBar.line.assist');
            default:
                return t('inbox.aiBar.off');
        }
    })();
    // El detalle: el porqué y hasta cuándo, en una frase completa.
    const detail = (() => {
        switch (state) {
            case 'handoff':
                // 0.24.1: por una falla suya, la IA sigue respondiendo mientras alguien del equipo lo toma. El motivo es un
                // fragmento («necesita a una persona»): aquí va solo, como frase.
                if (outage) return t('inbox.aiBar.outage');
                return keeps ? `${sentence(why)}. ${t('inbox.aiBar.handoffKeeps')}` : sentence(why);
            case 'team':
                return c.ai_resume_at ? t('inbox.aiBar.teamBack', { when: when(c.ai_resume_at) }) : t('inbox.aiBar.teamBackOnClose');
            case 'auto':
                if (c.ai_status?.reply_at) return t('inbox.aiBar.autoWaits', { when: when(c.ai_status.reply_at) });
                return c.ai_status?.team_hours ? t('inbox.aiBar.autoTeamHours') : t('inbox.aiBar.autoHelp');
            case 'assist':
                return t('inbox.aiBar.assistHelp');
            default:
                return c.ai_hold === 'person' ? t('inbox.aiBar.offPerson') : t('inbox.aiBar.offSettings');
        }
    })();
    const summary = state === 'handoff' ? c.handoff_summary : null;
    const detailsId = `ai-bar-${c.id}`;
    const showTake = !guest && ((state === 'handoff' && c.assignee?.id !== me) || state === 'auto');
    // En el celular, con «Tomar» a la vista, «Devolver a la IA» del traspaso pasa a «Más».
    const giveBackInMenu = state === 'handoff' && showTake;
    // La etiqueta corta cuando el chat es angosto (celular, o con la barra lateral y el perfil abiertos): depende del ancho
    // del chat, no de la pantalla (0.59.0).
    const twoLabels = (full: string, short: string) => (
        <>
            <span className="igr:@2xl:hidden">{short}</span>
            <span className="igr:@max-2xl:hidden">{full}</span>
        </>
    );
    const giveBack =
        !guest && agentOn && (state === 'handoff' || state === 'team') ? (
            <Button
                size="sm"
                variant={state === 'team' ? 'soft' : 'ghost'}
                className={cn(BAR_BUTTON, giveBackInMenu && 'igr:@max-xl:hidden')}
                disabled={busy}
                onClick={() => setMode('auto')}
                aria-label={t('inbox.aiBar.giveBack')}
                {...keyHint('giveBack')}
            >
                <Bot aria-hidden />
                {twoLabels(t('inbox.aiBar.giveBack'), t('inbox.aiBar.giveBackShort'))}
            </Button>
        ) : null;

    return (
        <div className="igr:border-b">
            <div className="igr:flex igr:min-h-10 igr:items-center igr:gap-2 igr:px-3 igr:py-1 igr:md:px-4" role="status">
                <tone.Icon className={cn('igr:size-4 igr:shrink-0', tone.icon)} aria-hidden />
                <button
                    type="button"
                    onClick={() => setOpen((v) => !v)}
                    aria-expanded={open}
                    aria-controls={detailsId}
                    className="igr:flex igr:min-w-24 igr:flex-1 igr:items-center igr:gap-1 igr:rounded-md igr:py-1 igr:text-left igr:text-support igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    <span className="igr:min-w-0 igr:truncate">
                        <span className="igr:font-medium igr:text-foreground">{line}</span>
                        <span className="igr:text-muted-foreground igr:@max-4xl:hidden"> · {state === 'handoff' && !outage ? why : detail}</span>
                    </span>
                    {summary ? <span className="igr:shrink-0 igr:font-medium igr:text-primary igr:@max-2xl:hidden">{t('inbox.aiBar.seeSummary')}</span> : null}
                    <ChevronDown className={cn('igr:size-3.5 igr:shrink-0 igr:text-muted-foreground igr:transition-transform', open && 'igr:rotate-180')} aria-hidden />
                </button>
                {showTake ? (
                    <Button size="sm" variant={state === 'handoff' ? 'default' : 'ghost'} className={BAR_BUTTON} disabled={busy} onClick={take} aria-label={t('inbox.aiBar.take')} {...keyHint('take')}>
                        <Hand aria-hidden />
                        {twoLabels(t('inbox.aiBar.take'), t('inbox.aiBar.takeShort'))}
                    </Button>
                ) : null}
                {giveBack}
                {!guest && (state === 'assist' || state === 'off') ? (
                    <Button
                        size="sm"
                        variant="soft"
                        className={BAR_BUTTON}
                        disabled={busy}
                        onClick={() => setMode('auto')}
                        aria-label={t(state === 'assist' ? 'inbox.aiBar.letItReply' : 'inbox.aiBar.turnOnHere')}
                        title={t(state === 'assist' ? 'inbox.aiBar.letItReply' : 'inbox.aiBar.turnOnHere')}
                    >
                        <Bot aria-hidden />
                        <span className="igr:@max-xl:sr-only">{t(state === 'assist' ? 'inbox.aiBar.letItReply' : 'inbox.aiBar.turnOnHere')}</span>
                    </Button>
                ) : null}
                {guest ? null : (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            {/* En el celular van en «Más» de la cabecera: un solo menú en el chat (0.81.0). */}
                            <Button size="icon" variant="ghost" className="igr:size-7 igr:shrink-0 igr:max-md:hidden" aria-label={t('inbox.aiBar.more')}>
                                <MoreHorizontal aria-hidden />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="igr:w-64">
                            <AiModeItems c={c} autoClassName={giveBackInMenu ? 'igr:@xl:hidden' : undefined} />
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
            {open ? (
                <div id={detailsId} className="igr:space-y-1.5 igr:px-3 igr:pb-2.5 igr:pl-9 igr:text-support igr:md:pr-4 igr:md:pl-10">
                    <p className="igr:text-pretty igr:text-muted-foreground">{detail}</p>
                    {c.ai_agent ? <AgentSwitch c={c} aiAgents={aiAgents} /> : null}
                    {summary ? (
                        <p className="igr:rounded-lg igr:bg-card igr:px-3 igr:py-2 igr:text-pretty igr:text-foreground">
                            <span className="igr:font-medium igr:text-muted-foreground">{t('inbox.aiBar.summary')}: </span>
                            {summary}
                        </p>
                    ) : null}
                </div>
            ) : null}
            <NoReplyNotice c={c} showTake={!showTake && !guest} />
            <ActiveInstructions c={c} />
        </div>
    );
}

/**
 * «Atiende 🧰 Soporte ▾» (0.23.0): qué agente de IA tiene el chat y «Cambiar de agente», con «Deshacer». Solo con
 * agentes además del principal (el hub manda `ai_agent` null sin ellos).
 */
export function AgentSwitch({ c, aiAgents }: { c: ConversationDetail; aiAgents?: InboxAiAgent[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const current = c.ai_agent;
    if (!current) return null;
    const options = inboxAgentOptions([current, ...(aiAgents ?? [])], t('inbox.agents.main')).filter((a) => a.key !== current.key);
    const label = inboxAgentLabel(current);
    const change = (to: InboxAiAgent) =>
        actions.changeAgent.mutate(to.key, {
            onSuccess: () =>
                toast.undo(t('inbox.agents.changed', { name: inboxAgentLabel(to) }), t('inbox.undo.action'), () =>
                    actions.changeAgent.mutate(current.key, { onError: (e) => toast.error(errorMessage(e, t)) }),
                ),
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    if (options.length === 0 || isGuest(c)) {
        return <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('inbox.agents.attends', { name: label })}</p>;
    }
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    disabled={actions.changeAgent.isPending}
                    aria-label={t('inbox.agents.attendsChange', { name: label })}
                    className="igr:mt-0.5 igr:inline-flex igr:max-w-full igr:items-center igr:gap-1 igr:rounded-md igr:text-caption igr:font-medium igr:text-foreground igr:outline-none igr:hover:text-primary igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:opacity-60"
                >
                    <span className="igr:truncate">{t('inbox.agents.attends', { name: label })}</span>
                    <ChevronDown className="igr:size-3 igr:shrink-0" aria-hidden />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-60">
                <DropdownMenuLabel>{t('inbox.agents.change')}</DropdownMenuLabel>
                {options.map((a) => (
                    <DropdownMenuItem key={a.key} onSelect={() => change(a)}>
                        <span className="igr:truncate">{inboxAgentLabel(a)}</span>
                    </DropdownMenuItem>
                ))}
                <DropdownMenuSeparator />
                <p className="igr:px-2 igr:py-1 igr:text-caption igr:text-muted-foreground">{t('inbox.agents.changeHelp')}</p>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * La ventana de 24 h en palabras: cuánto tiempo queda para responder libremente y, fuera de ella, qué se puede hacer
 * (plantilla aprobada en WhatsApp, solo una persona hasta 7 días en Messenger, esperar en Instagram).
 */
function WindowLine({ c }: { c: ConversationDetail }) {
    const expiresAt = c.window_expires_at;
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), 30_000);
        return () => window.clearInterval(timer);
    }, []);
    // En pausa o desconectado no se puede responder aunque la ventana esté abierta (0.75.0).
    const block = accountBlock(c.account);
    if (block) {
        return (
            <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-warning">
                <Clock className="igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:truncate">{t(`inbox.account.short_${block}`)}</span>
            </p>
        );
    }
    // WhatsApp no oficial (Imagina Whats, Zender): no hay ventana de 24 h; se dice por qué número se conversa (0.9.0).
    // El chat de la web tampoco tiene ventana (0.21.0), ni un correo (0.96.0): se dice por qué sitio o a qué dirección llega.
    if (c.no_window || c.channel === 'web' || c.channel === 'email') {
        const about = c.channel === 'web' || c.channel === 'email' ? `_${c.channel}` : '';
        return (
            <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                {/* De un correo, primero de qué es (0.96.0): a qué dirección llegó está en la ayuda si no cabe. */}
                {c.channel === 'email' ? (
                    <span className="igr:truncate igr:text-foreground" title={c.subject ?? undefined}>
                        {c.subject || t('inboxEmail.subject.none')}
                    </span>
                ) : null}
                <span className={cn('igr:truncate', c.channel === 'email' && 'igr:max-w-[45%] igr:shrink-0 igr:@max-2xl:sr-only')}>
                    {[c.channel === 'email' ? '' : t(`inbox.channel.${c.channel}`), c.account?.name].filter((x) => x !== undefined).join(' · ')}
                </span>
                <HelpTip content={t(`inbox.window.noWindowHelp${about}`)} label={t(`inbox.window.explainLabel${about}`)} />
            </p>
        );
    }
    const left = windowLeft(expiresAt, now);
    const help = <HelpTip content={t(`inbox.window.explain_${c.channel}`)} label={t('inbox.window.explainLabel')} />;
    if (left <= 0) {
        const mode = composerMode(c, now);
        return (
            <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-warning">
                <Clock className="igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:truncate">
                    {mode === 'human'
                        ? t('inbox.window.humanAgent', { until: c.human_agent_until ? formatDate(c.human_agent_until, workspace.locale, workspace.timezone) : '' })
                        : t(mode === 'none' ? 'inbox.window.closedSocial' : 'inbox.window.closed')}
                </span>
                {help}
            </p>
        );
    }
    const { hours, minutes } = formatLeft(left);
    return (
        <p className={cn('igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption', hours < 2 ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
            <Clock className="igr:size-3.5 igr:shrink-0" aria-hidden />
            {/* A la vista, cuánto queda en palabras cortas (v5: antes, «22 h 37 min» sin decir de qué); los minutos solo
                importan cuando ya falta poco. El lector de pantalla oye la frase completa. */}
            <span className="igr:sr-only">{hours > 0 ? t('inbox.window.openShort', { hours, minutes }) : t('inbox.window.openMinutesShort', { minutes })}</span>
            <span className="igr:truncate" aria-hidden>
                {hours >= 2 ? t('inbox.window.leftHours', { hours }) : hours > 0 ? t('inbox.window.leftShort', { hours, minutes }) : t('inbox.window.leftMinutesShort', { minutes })}
            </span>
            {help}
        </p>
    );
}
