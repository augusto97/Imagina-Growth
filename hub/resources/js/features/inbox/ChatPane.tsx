import { useQueryClient } from '@tanstack/react-query';
import {
    ArrowLeft,
    Bot,
    BotOff,
    Check,
    CheckCheck,
    CheckCircle2,
    ChevronDown,
    Circle,
    Clock,
    Hand,
    Heart,
    MoreHorizontal,
    PanelRight,
    Pause,
    Settings2,
    SlidersHorizontal,
    Smartphone,
    Sparkles,
    StickyNote,
    Tag,
    UserCheck,
    UserRound,
    UserRoundCheck,
    UserX,
} from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useMe } from '@/api/queries';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { HelpTip } from '@/components/ui/help-tip';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAgentSettings } from '@/features/agent/api';
import { errorMessage } from '@/features/contacts/errors';
import { RELATIONSHIP_ICON, RelationshipMenu, useMarkRelationship } from '@/features/contacts/RelationshipMenu';
import { MAYBE_PERSONAL_LABEL, type Relationship, isNonBusiness } from '@/features/contacts/relationship';
import { inboxKeys, useConversation, useConversationActions, useInboxAgents } from './api';
import { Composer } from './Composer';
import { ChannelIcon } from './ChannelIcon';
import { type AiChatState, aiChatState, composerMode, dayKey, eventLine, formatLeft, handoffReasonKey, parseLabels, timeline, windowLeft } from './lib';
import type { AiMode, ChatEvent, ChatMessage, ContactPanelData, ConversationDetail, ConversationStatus } from './types';

/** El chat de una conversación: cabecera con la ventana en palabras, asignación, IA y etiquetas; mensajes; notas internas; y el editor. */
export function ChatPane({ id, onBack, onTogglePanel }: { id: string; onBack: () => void; onTogglePanel: () => void }) {
    const { workspace } = useWorkspace();
    const query = useConversation(workspace.id, id);
    const actions = useConversationActions(workspace.id, id);
    const agent = useAgentSettings(workspace.id).data?.settings;
    const agentOn = Boolean(agent?.enabled && agent.default_mode !== 'off');
    const [showNotes, setShowNotes] = useState(false);
    const { mutate: markRead } = actions.read;
    const unread = query.data?.unread_count ?? 0;

    useEffect(() => {
        if (unread > 0) markRead();
    }, [unread, markRead]);

    if (query.isError) {
        return (
            <div className="igr:p-4">
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            </div>
        );
    }
    if (query.isPending) {
        return (
            <div className="igr:flex igr:h-full igr:flex-col">
                <div className="igr:flex igr:items-center igr:gap-3 igr:border-b igr:px-4 igr:py-3">
                    <Skeleton className="igr:size-9 igr:rounded-full" />
                    <div className="igr:flex-1 igr:space-y-2">
                        <Skeleton className="igr:h-3.5 igr:w-40" />
                        <Skeleton className="igr:h-3 igr:w-56" />
                    </div>
                </div>
                <div className="igr:flex-1 igr:space-y-3 igr:p-4">
                    <Skeleton className="igr:h-14 igr:w-2/3" />
                    <Skeleton className="igr:ml-auto igr:h-14 igr:w-1/2" />
                </div>
            </div>
        );
    }
    const c = query.data;

    return (
        <div className="igr:flex igr:h-full igr:min-h-0 igr:flex-col">
            <ChatHeader c={c} onBack={onBack} onTogglePanel={onTogglePanel} showNotes={showNotes} onToggleNotes={() => setShowNotes((v) => !v)} />
            {isNonBusiness(c.contact?.relationship) ? (
                <PersonalBanner c={c} />
            ) : (
                <>
                    <MaybePersonalBanner c={c} />
                    <AiBar c={c} agentOn={agentOn} />
                </>
            )}
            <div className="igr:relative igr:flex igr:min-h-0 igr:flex-1">
                <Messages c={c} />
                {showNotes ? <NotesPane c={c} /> : null}
            </div>
            <Composer c={c} />
        </div>
    );
}

function ChatHeader({
    c,
    onBack,
    onTogglePanel,
    showNotes,
    onToggleNotes,
}: {
    c: ConversationDetail;
    onBack: () => void;
    onTogglePanel: () => void;
    showNotes: boolean;
    onToggleNotes: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    // Si el perfil del contacto ya se cargó, se sabe si tiene un lead abierto (marcarlo como personal lo saca del embudo).
    const panel = useQueryClient().getQueryData<ContactPanelData>(inboxKeys.panel(workspace.id, c.id));
    const joined = c.labels.join(', ');
    const [labels, setLabels] = useState(joined);
    // Si las etiquetas cambian por fuera (otra persona, o «Parece una charla personal» quita `posible_personal`), el campo
    // las toma: si no, al salir del campo volvería a guardar las de antes.
    const [seen, setSeen] = useState(joined);
    if (seen !== joined) {
        setSeen(joined);
        setLabels(joined);
    }
    // Celular: la relación, las etiquetas y las notas van plegadas para dejarle la pantalla a los mensajes.
    const [tools, setTools] = useState(false);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    return (
        <div className="igr:border-b igr:bg-card">
            <div className="igr:flex igr:items-center igr:gap-2.5 igr:px-3 igr:py-2.5 igr:md:px-4">
                <Button size="icon" variant="ghost" className="igr:-ml-1 igr:md:hidden" onClick={onBack} aria-label={t('inbox.back')}>
                    <ArrowLeft aria-hidden />
                </Button>
                <Avatar name={c.contact?.name} seed={c.contact?.id} className="igr:max-lg:hidden" />
                <div className="igr:min-w-0 igr:flex-1">
                    <h2 className="igr:flex igr:items-center igr:gap-1.5 igr:truncate igr:text-[15px] igr:font-semibold igr:tracking-tight">
                        <span className="igr:truncate">{c.contact?.name ?? t('inbox.unknownContact')}</span>
                        <ChannelIcon channel={c.channel} />
                    </h2>
                    <WindowLine c={c} />
                </div>
                <AssigneeMenu c={c} />
                <StatusMenu value={c.status} onChange={(status) => actions.update.mutate({ status }, { onError: fail })} />
                <Button
                    size="icon"
                    variant={tools ? 'secondary' : 'ghost'}
                    className="igr:md:hidden"
                    onClick={() => setTools((v) => !v)}
                    aria-expanded={tools}
                    aria-controls={`chat-tools-${c.id}`}
                    aria-label={t('inbox.chat.tools')}
                >
                    <SlidersHorizontal aria-hidden />
                </Button>
                <Button size="icon" variant={showNotes ? 'secondary' : 'ghost'} className="igr:relative igr:max-md:hidden" onClick={onToggleNotes} aria-pressed={showNotes} aria-label={t('inbox.notes.toggle')}>
                    <StickyNote aria-hidden />
                    {c.notes.length > 0 ? <span className="igr:absolute igr:top-1.5 igr:right-1.5 igr:size-1.5 igr:rounded-full igr:bg-warning" aria-hidden /> : null}
                </Button>
                <Button size="icon" variant="ghost" className="igr:xl:hidden" onClick={onTogglePanel} aria-label={t('inbox.panel.toggle')} aria-haspopup="dialog">
                    <PanelRight aria-hidden />
                </Button>
            </div>
            <div id={`chat-tools-${c.id}`} className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:px-3 igr:pb-2.5 igr:text-xs igr:md:px-4', !tools && 'igr:max-md:hidden')}>
                {c.contact ? <RelationshipMenu contactId={c.contact.id} value={c.contact.relationship} hasOpenLead={Boolean(panel?.lead)} align="start" className="igr:h-7 igr:text-xs" /> : null}
                <div className="igr:relative igr:max-w-64 igr:min-w-40 igr:flex-1">
                    <Tag className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2 igr:size-3.5 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input
                        aria-label={t('inbox.chat.labels')}
                        placeholder={t('inbox.chat.labelsPlaceholder')}
                        className="igr:h-7 igr:pl-7 igr:text-xs"
                        value={labels}
                        onChange={(e) => setLabels(e.target.value)}
                        onBlur={() => {
                            const next = parseLabels(labels);
                            if (next.join(',') !== c.labels.join(',')) actions.update.mutate({ labels: next }, { onError: fail });
                        }}
                    />
                </div>
                <Button size="sm" variant={showNotes ? 'secondary' : 'ghost'} className="igr:md:hidden" onClick={onToggleNotes} aria-pressed={showNotes}>
                    <StickyNote aria-hidden />
                    {t('inbox.notes.toggle')}
                </Button>
            </div>
        </div>
    );
}

/** A quién está asignado el chat: «Asignarme» primero, luego el equipo (con quién está disponible) y «Sin asignar». */
function AssigneeMenu({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seesAll = useCan('viewAllContacts');
    const me = useMe().data?.user.id;
    const agents = useInboxAgents(workspace.id);
    const actions = useConversationActions(workspace.id, c.id);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const assign = (id: string | null) => actions.assign.mutate(id, { onError: fail });
    const list = agents.data?.data ?? [];
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button size="sm" variant="outline" className="igr:h-8 igr:max-w-44 igr:gap-1.5 igr:px-2 igr:max-sm:hidden" aria-label={t('inbox.chat.assignee')}>
                    {c.assignee ? <Avatar name={c.assignee.name} seed={c.assignee.id} size="sm" className="igr:size-5 igr:text-[9px]" /> : <UserRound aria-hidden />}
                    <span className="igr:truncate">{c.assignee ? (c.assignee.id === me ? t('inbox.chat.you') : (c.assignee.name ?? t('inbox.chat.team'))) : t('inbox.chat.unassigned')}</span>
                    <ChevronDown className="igr:opacity-60" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="igr:w-56">
                <DropdownMenuLabel>{t('inbox.chat.assignee')}</DropdownMenuLabel>
                {me && c.assignee?.id !== me ? (
                    <DropdownMenuItem onSelect={() => assign(me)}>
                        <UserCheck aria-hidden />
                        {t('inbox.chat.assignMe')}
                    </DropdownMenuItem>
                ) : null}
                {seesAll
                    ? list
                          .filter((a) => a.id !== me)
                          .map((a) => (
                              <DropdownMenuItem key={a.id} onSelect={() => assign(a.id)}>
                                  <Avatar name={a.name} seed={a.id} size="sm" className="igr:size-5 igr:text-[9px]" />
                                  <span className="igr:flex-1 igr:truncate">{a.name}</span>
                                  {a.online ? <span className="igr:size-2 igr:rounded-full igr:bg-success" title={t('inbox.available')} aria-label={t('inbox.available')} /> : null}
                                  {c.assignee?.id === a.id ? <Check className="igr:text-primary" aria-hidden /> : null}
                              </DropdownMenuItem>
                          ))
                    : null}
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

const STATUS_ICON = { open: Circle, pending: Clock, closed: CheckCircle2 } as const;

/** El estado del chat: abierta, en espera o cerrada (al cerrarla se mide cuánto tardó en resolverse). */
function StatusMenu({ value, onChange }: { value: ConversationStatus; onChange: (status: ConversationStatus) => void }) {
    const { t } = useTranslation();
    const Icon = STATUS_ICON[value];
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button size="sm" variant={value === 'closed' ? 'secondary' : 'outline'} className="igr:h-8 igr:gap-1.5 igr:px-2" aria-label={t('inbox.chat.status')}>
                    <Icon className={cn(value === 'closed' && 'igr:text-success', value === 'pending' && 'igr:text-warning')} aria-hidden />
                    <span className="igr:max-sm:sr-only">{t(`inbox.chat.statusValue.${value}`)}</span>
                    <ChevronDown className="igr:opacity-60" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="igr:w-60">
                {(['open', 'pending', 'closed'] as const).map((s) => {
                    const ItemIcon = STATUS_ICON[s];
                    return (
                        <DropdownMenuItem key={s} onSelect={() => onChange(s)} className="igr:items-start">
                            <ItemIcon className="igr:mt-0.5" aria-hidden />
                            <span className="igr:flex-1">
                                <span className="igr:block igr:font-medium">{t(`inbox.chat.statusValue.${s}`)}</span>
                                <span className="igr:block igr:text-xs igr:text-muted-foreground">{t(`inbox.chat.statusHelp.${s}`)}</span>
                            </span>
                            {value === s ? <Check className="igr:mt-0.5 igr:text-primary" aria-hidden /> : null}
                        </DropdownMenuItem>
                    );
                })}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * Un chat de familia, amigos, equipo o proveedores (lote 0.4.2): qué deja de pasar (lead, IA, marketing, métricas) y
 * cómo quitar la marca.
 */
function PersonalBanner({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { mark, pending } = useMarkRelationship();
    const relationship = c.contact?.relationship;
    if (!c.contact || !isNonBusiness(relationship)) return null;
    const contactId = c.contact.id;
    return (
        <div className="igr:border-b igr:px-3 igr:py-2 igr:md:px-4">
            <Callout
                tone="neutral"
                icon={RELATIONSHIP_ICON[relationship]}
                title={t('inbox.personal.title', { relationship: t(`contacts.relationship.value.${relationship}`) })}
                action={
                    <Button size="sm" variant="outline" loading={pending} onClick={() => mark(contactId, null)}>
                        {t('contacts.relationship.clear')}
                    </Button>
                }
            >
                {t('inbox.personal.body')}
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
        mark(contactId, relationship, () => actions.update.mutate({ labels: c.labels.filter((l) => l !== MAYBE_PERSONAL_LABEL) }));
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

const BAR_TONE: Record<Exclude<AiChatState, 'agent_off'>, { box: string; icon: string; Icon: typeof Bot }> = {
    handoff: { box: 'igr:border-warning/30 igr:bg-warning/8', icon: 'igr:bg-warning/15 igr:text-warning', Icon: Hand },
    team: { box: 'igr:border-border igr:bg-muted/50', icon: 'igr:bg-muted igr:text-muted-foreground', Icon: Pause },
    auto: { box: 'igr:border-primary/20 igr:bg-brand-soft/60', icon: 'igr:bg-primary igr:text-primary-foreground', Icon: Bot },
    assist: { box: 'igr:border-primary/15 igr:bg-brand-soft/40', icon: 'igr:bg-brand-soft igr:text-primary', Icon: Sparkles },
    off: { box: 'igr:border-border igr:bg-card', icon: 'igr:bg-muted igr:text-muted-foreground', Icon: BotOff },
};

/**
 * Qué hace la IA en este chat, en palabras, con lo que se puede hacer (0.8.0): la IA lo atiende (y si espera a tu
 * equipo, hasta qué hora), te sugiere respuestas, te lo pasó (con el motivo y su resumen), está en pausa porque tu
 * equipo escribe (y cuándo vuelve) o no lo atiende. «Tomar el chat» y «Devolver a la IA» a un clic.
 */
function AiBar({ c, agentOn }: { c: ConversationDetail; agentOn: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const me = useMe().data?.user.id;
    const actions = useConversationActions(workspace.id, c.id);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const setMode = (mode: AiMode) => actions.update.mutate({ ai_mode: mode }, { onError: fail });
    const take = () => actions.take.mutate(undefined, { onError: fail });
    const state = aiChatState(c, agentOn);
    const time = (iso: string) => new Date(iso).toLocaleTimeString(workspace.locale, { hour: 'numeric', minute: '2-digit', timeZone: workspace.timezone });
    const busy = actions.update.isPending || actions.take.isPending;

    if (state === 'agent_off') {
        return (
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:border-b igr:px-3 igr:py-1.5 igr:text-xs igr:text-muted-foreground igr:md:px-4">
                <BotOff className="igr:size-3.5" aria-hidden />
                {t('inbox.aiBar.agentOff')}
                <Link to={`/w/${workspace.id}/bandeja/agente`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                    {t('inbox.aiBar.turnOn')}
                </Link>
            </p>
        );
    }
    const tone = BAR_TONE[state];
    const reason = handoffReasonKey(c.handoff_reason);
    const subtitle = (() => {
        switch (state) {
            case 'handoff':
                return t(`inbox.handoff.reasons.${reason}`, { defaultValue: t('inbox.handoff.reasons.other') });
            case 'team':
                return c.ai_resume_at ? t('inbox.aiBar.teamBack', { time: time(c.ai_resume_at) }) : t('inbox.aiBar.teamBackOnClose');
            case 'auto':
                if (c.ai_status?.reply_at) return t('inbox.aiBar.autoWaits', { time: time(c.ai_status.reply_at) });
                return c.ai_status?.team_hours ? t('inbox.aiBar.autoTeamHours') : t('inbox.aiBar.autoHelp');
            case 'assist':
                return t('inbox.aiBar.assistHelp');
            default:
                return c.ai_hold === 'person' ? t('inbox.aiBar.offPerson') : t('inbox.aiBar.offSettings');
        }
    })();
    const giveBack = agentOn ? (
        <Button size="sm" variant="outline" disabled={busy} onClick={() => setMode('auto')}>
            <Bot aria-hidden />
            {t('inbox.aiBar.giveBack')}
        </Button>
    ) : null;
    const takeButton = (
        <Button size="sm" variant={state === 'handoff' ? 'default' : 'outline'} disabled={busy} onClick={take}>
            <Hand aria-hidden />
            {t('inbox.aiBar.take')}
        </Button>
    );

    return (
        <div className="igr:border-b igr:px-3 igr:py-2 igr:md:px-4">
            <div className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:rounded-xl igr:border igr:px-3 igr:py-2', tone.box)} role="status">
                <span className={cn('igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg', tone.icon)}>
                    <tone.Icon className="igr:size-4" aria-hidden />
                </span>
                {/* En el celular el texto ocupa la línea y los botones bajan a la siguiente. */}
                <div className="igr:min-w-0 igr:flex-1 igr:max-sm:basis-[calc(100%-2.5rem)]">
                    <p className="igr:text-support igr:leading-tight igr:font-medium igr:text-foreground">{t(`inbox.aiBar.${state}`)}</p>
                    <p className="igr:text-xs igr:text-muted-foreground">{subtitle}</p>
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    {state === 'handoff' ? (
                        <>
                            {c.assignee?.id !== me ? takeButton : null}
                            {giveBack}
                        </>
                    ) : null}
                    {state === 'team' ? giveBack : null}
                    {state === 'auto' ? takeButton : null}
                    {state === 'assist' ? (
                        <Button size="sm" variant="outline" disabled={busy} onClick={() => setMode('auto')}>
                            <Bot aria-hidden />
                            {t('inbox.aiBar.letItReply')}
                        </Button>
                    ) : null}
                    {state === 'off' ? (
                        <Button size="sm" variant="outline" disabled={busy} onClick={() => setMode('auto')}>
                            <Bot aria-hidden />
                            {t('inbox.aiBar.turnOnHere')}
                        </Button>
                    ) : null}
                    {state !== 'handoff' && state !== 'team' ? (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button size="icon" variant="ghost" className="igr:size-8" aria-label={t('inbox.aiBar.more')}>
                                    <MoreHorizontal aria-hidden />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="igr:w-64">
                                {(['auto', 'assist', 'off'] as const)
                                    .filter((m) => m !== c.ai_mode)
                                    .map((m) => (
                                        <DropdownMenuItem key={m} onSelect={() => setMode(m)} className="igr:items-start">
                                            {m === 'auto' ? <Bot className="igr:mt-0.5" aria-hidden /> : m === 'assist' ? <Sparkles className="igr:mt-0.5" aria-hidden /> : <BotOff className="igr:mt-0.5" aria-hidden />}
                                            <span>
                                                <span className="igr:block igr:font-medium">{t(`inbox.aiBar.mode.${m}`)}</span>
                                                <span className="igr:block igr:text-xs igr:text-muted-foreground">{t(`inbox.aiBar.modeHelp.${m}`)}</span>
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
                            </DropdownMenuContent>
                        </DropdownMenu>
                    ) : null}
                </div>
                {state === 'handoff' && c.handoff_summary ? (
                    <p className="igr:w-full igr:rounded-lg igr:border igr:border-warning/20 igr:bg-card igr:px-3 igr:py-2 igr:text-xs igr:leading-relaxed igr:text-foreground">
                        <span className="igr:mb-0.5 igr:flex igr:items-center igr:gap-1 igr:font-medium igr:text-muted-foreground">
                            <Bot className="igr:size-3" aria-hidden />
                            {t('inbox.aiBar.summary')}
                        </span>
                        {c.handoff_summary}
                    </p>
                ) : null}
            </div>
        </div>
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
    const left = windowLeft(expiresAt, now);
    const help = <HelpTip content={t(`inbox.window.explain_${c.channel}`)} label={t('inbox.window.explainLabel')} />;
    if (left <= 0) {
        const mode = composerMode(c, now);
        return (
            <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-xs igr:text-warning">
                <Clock className="igr:size-3 igr:shrink-0" aria-hidden />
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
        <p className={cn('igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-xs', hours < 2 ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
            <Clock className="igr:size-3 igr:shrink-0" aria-hidden />
            <span className="igr:truncate">{hours > 0 ? t('inbox.window.open', { hours, minutes }) : t('inbox.window.openMinutes', { minutes })}</span>
            {help}
        </p>
    );
}

/** Quién escribió un mensaje, para no repetirlo en cada burbuja seguida del mismo autor. */
function authorKey(m: ChatMessage): string {
    if (m.direction === 'in') return 'in';
    return m.author ? `${m.author.kind}:${m.author.name}` : 'out';
}

/**
 * Los mensajes con la historia del chat entre ellos (traspasos, pausas de la IA, quién lo tomó, cierres), separados
 * por día. Lo que escribió la IA va en su propio tono, con su ícono; el autor se muestra cuando cambia.
 */
function Messages({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const bottom = useRef<HTMLDivElement>(null);
    const items = timeline(c.messages, c.events, c.has_more);
    const lastKey = items.length > 0 ? `${items.length}:${items[items.length - 1]?.at ?? ''}` : '';
    useEffect(() => {
        bottom.current?.scrollIntoView({ block: 'end' });
    }, [lastKey]);
    const time = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString(workspace.locale, { hour: 'numeric', minute: '2-digit', timeZone: workspace.timezone }) : '');

    return (
        <div
            className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:bg-muted/30 igr:px-3 igr:py-4 igr:md:px-6"
            role="log"
            aria-live="polite"
            aria-label={t('inbox.chat.messages')}
        >
            {c.messages.length === 0 ? <p className="igr:py-8 igr:text-center igr:text-xs igr:text-muted-foreground">{t('inbox.chat.noMessages')}</p> : null}
            <div className="igr:mx-auto igr:flex igr:max-w-3xl igr:flex-col igr:gap-1">
                {items.map((item, i) => {
                    const day = dayKey(item.at || null, workspace.timezone);
                    const newDay = day !== '' && day !== dayKey(items[i - 1]?.at ?? null, workspace.timezone);
                    const dayLine = newDay ? (
                        <div className="igr:flex igr:justify-center igr:py-2">
                            <span className="igr:rounded-full igr:border igr:bg-card igr:px-2.5 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-muted-foreground igr:shadow-xs">
                                {formatDate(item.at, workspace.locale, workspace.timezone)}
                            </span>
                        </div>
                    ) : null;
                    if (item.type === 'event') {
                        const line = eventLine(item.event);
                        if (!line) return null;
                        const values = { ...line.values, reason: line.values.reason ? t(`inbox.handoff.reasons.${line.values.reason}`, { defaultValue: t('inbox.handoff.reasons.other') }) : '' };
                        return (
                            <Fragment key={`e${item.event.id}`}>
                                {dayLine}
                                <div className="igr:flex igr:justify-center igr:py-1">
                                    <span
                                        className={cn(
                                            'igr:inline-flex igr:max-w-[90%] igr:items-center igr:gap-1.5 igr:rounded-2xl igr:px-2.5 igr:py-1 igr:text-center igr:text-[11px] igr:text-muted-foreground',
                                            item.event.kind === 'handoff' ? 'igr:bg-warning/10 igr:text-foreground' : 'igr:bg-card/80 igr:ring-1 igr:ring-border',
                                        )}
                                    >
                                        <EventIcon e={item.event} />
                                        <span>{t(line.key, values)}</span>
                                        <span className="igr:shrink-0 igr:tabular-nums igr:opacity-70">{time(item.at)}</span>
                                    </span>
                                </div>
                            </Fragment>
                        );
                    }
                    const m = item.message;
                    const prev = items[i - 1];
                    const showAuthor = m.direction === 'out' && m.author !== null && (newDay || prev?.type !== 'message' || authorKey(prev.message) !== authorKey(m));
                    const ai = m.author?.kind === 'ai';
                    return (
                        <Fragment key={m.id}>
                            {dayLine}
                            <div className={cn('igr:flex', m.direction === 'out' ? 'igr:justify-end' : 'igr:justify-start', showAuthor && 'igr:mt-2')}>
                                <div
                                    className={cn(
                                        'igr:max-w-[85%] igr:rounded-2xl igr:px-3.5 igr:py-2 igr:text-[13px] igr:leading-5 igr:shadow-xs igr:sm:max-w-[72%]',
                                        m.direction === 'in' && 'igr:rounded-bl-md igr:border igr:bg-card',
                                        m.direction === 'out' && !ai && 'igr:rounded-br-md igr:bg-brand-soft igr:text-foreground',
                                        ai && 'igr:rounded-br-md igr:border igr:border-violet-200 igr:bg-violet-50 igr:text-foreground igr:dark:border-violet-400/25 igr:dark:bg-violet-400/10',
                                        m.status === 'failed' && 'igr:border igr:border-destructive/40',
                                    )}
                                >
                                    {showAuthor && m.author ? (
                                        <p className={cn('igr:mb-0.5 igr:flex igr:items-center igr:gap-1 igr:text-[11px] igr:font-medium', ai ? 'igr:text-violet-700 igr:dark:text-violet-200' : 'igr:text-muted-foreground')}>
                                            {ai ? <Bot className="igr:size-3" aria-hidden /> : null}
                                            {m.author.kind === 'phone' ? <Smartphone className="igr:size-3" aria-hidden /> : null}
                                            {m.author.kind === 'phone' ? t('inbox.chat.fromPhone') : ai ? t('inbox.chat.fromAi') : m.author.name}
                                        </p>
                                    ) : null}
                                    {m.type === 'revoked' ? <p className="igr:text-[11px] igr:italic igr:text-muted-foreground">{t('inbox.chat.revoked')}</p> : null}
                                    {m.type === 'media_placeholder' ? <p className="igr:text-[11px] igr:italic igr:text-muted-foreground">{t('inbox.chat.historyMedia')}</p> : null}
                                    {m.template ? <p className="igr:text-[11px] igr:text-muted-foreground">{t('inbox.chat.template', { name: m.template })}</p> : null}
                                    {m.attachments.map((a, k) => (
                                        <p key={k} className="igr:text-[11px] igr:italic igr:text-muted-foreground">
                                            {t(`inbox.attachment.${a.kind}`, { defaultValue: a.kind })}
                                        </p>
                                    ))}
                                    {m.type === 'story_reply' || m.type === 'story_mention' || m.type === 'share' ? (
                                        <p className="igr:text-[11px] igr:italic igr:text-muted-foreground">{t(`inbox.attachment.${m.type}`)}</p>
                                    ) : null}
                                    {m.media_url ? (
                                        <a href={m.media_url} target="_blank" rel="noopener noreferrer nofollow" className="igr:text-[11px] igr:text-primary igr:underline">
                                            {t('inbox.chat.openAttachment')}
                                        </a>
                                    ) : null}
                                    {m.text ? <p className="igr:whitespace-pre-wrap igr:break-words">{m.text}</p> : null}
                                    <p className="igr:mt-0.5 igr:flex igr:items-center igr:justify-end igr:gap-1 igr:text-[10px] igr:text-muted-foreground igr:tabular-nums">
                                        {m.edited ? <span>{t('inbox.chat.edited')}</span> : null}
                                        {time(m.at)}
                                        {m.direction === 'out' ? <DeliveryIcon m={m} /> : null}
                                    </p>
                                    {m.status === 'failed' && m.failed_reason ? <p className="igr:text-[11px] igr:text-destructive">{m.failed_reason}</p> : null}
                                    {(m.degraded ?? []).map((d) => (
                                        <p key={d} className="igr:text-[11px] igr:text-muted-foreground">
                                            {t(`inbox.chat.degraded_${d}`, { defaultValue: '' })}
                                        </p>
                                    ))}
                                </div>
                            </div>
                        </Fragment>
                    );
                })}
            </div>
            <div ref={bottom} />
        </div>
    );
}

function EventIcon({ e }: { e: ChatEvent }) {
    const cls = 'igr:size-3 igr:shrink-0';
    if (e.kind === 'handoff') return <Hand className={cn(cls, 'igr:text-warning')} aria-hidden />;
    if (e.kind === 'ai_mode') return e.data.reason === 'team' ? <Pause className={cls} aria-hidden /> : <Bot className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'status') return <CheckCircle2 className={cn(cls, 'igr:text-success')} aria-hidden />;
    return <UserRoundCheck className={cls} aria-hidden />;
}

function DeliveryIcon({ m }: { m: ChatMessage }) {
    const { t } = useTranslation();
    if (m.read_at) return <CheckCheck className="igr:size-3 igr:text-primary" role="img" aria-label={t('inbox.delivery.read')} />;
    if (m.delivered_at) return <CheckCheck className="igr:size-3" role="img" aria-label={t('inbox.delivery.delivered')} />;
    if (m.status === 'sent') return <Check className="igr:size-3" role="img" aria-label={t('inbox.delivery.sent')} />;
    return <Clock className="igr:size-3" role="img" aria-label={t('inbox.delivery.queued')} />;
}

function NotesPane({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const [body, setBody] = useState('');
    return (
        <div className="igr:flex igr:w-full igr:shrink-0 igr:flex-col igr:border-l igr:bg-warning/5 igr:max-md:absolute igr:max-md:inset-x-0 igr:max-md:bottom-0 igr:max-md:z-10 igr:max-md:h-1/2 igr:max-md:border-t igr:max-md:bg-card igr:md:w-64">
            <p className="igr:border-b igr:px-3 igr:py-2 igr:text-xs igr:font-semibold">{t('inbox.notes.title')}</p>
            <div className="igr:min-h-0 igr:flex-1 igr:space-y-2 igr:overflow-y-auto igr:p-3">
                {c.notes.length === 0 ? <p className="igr:text-xs igr:text-muted-foreground">{t('inbox.notes.empty')}</p> : null}
                {c.notes.map((n) => (
                    <div key={n.id} className="igr:rounded-md igr:border igr:bg-background igr:p-2 igr:text-xs">
                        <p className="igr:whitespace-pre-wrap">{n.body}</p>
                        <p className="igr:mt-1 igr:flex igr:items-center igr:gap-1 igr:text-[10px] igr:text-muted-foreground">
                            {n.by_ai ? <Bot className="igr:size-3 igr:text-primary" aria-hidden /> : null}
                            {n.by_ai ? t('inbox.notes.byAi') : (n.author ?? '—')} · {formatDate(n.at, workspace.locale, workspace.timezone)}
                        </p>
                    </div>
                ))}
            </div>
            <form
                className="igr:space-y-1.5 igr:border-t igr:p-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (body.trim() === '') return;
                    actions.note.mutate(body, {
                        onSuccess: () => setBody(''),
                        onError: (err) => toast.error(errorMessage(err, t)),
                    });
                }}
            >
                <label className="igr:sr-only" htmlFor="inbox-note">
                    {t('inbox.notes.add')}
                </label>
                <textarea
                    id="inbox-note"
                    className="igr:h-16 igr:w-full igr:resize-none igr:rounded-md igr:border igr:border-input igr:bg-background igr:p-2 igr:text-xs"
                    placeholder={t('inbox.notes.placeholder')}
                    value={body}
                    onChange={(e) => setBody(e.target.value)}
                />
                <Button type="submit" size="sm" className="igr:w-full" loading={actions.note.isPending}>
                    {t('inbox.notes.add')}
                </Button>
            </form>
        </div>
    );
}
