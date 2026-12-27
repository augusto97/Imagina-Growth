import { Bot, Check, ChevronDown, CircleAlert, CircleDashed, Contact, EyeOff, FileText, Hand, Hourglass, ImageIcon, ListFilter, Loader2, MapPin, MessageSquare, Mic, Pause, Repeat2, Search, ShoppingBag, Smile, Sparkles, Trash2, UserRoundCheck, Users, Video, X } from 'lucide-react';
import { type Dispatch, memo, type RefObject, type SetStateAction, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { EmptyState } from '@/components/ui/empty-state';
import { Input, Select } from '@/components/ui/input';
import { ErrorState, StaleNotice } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useDebounced } from '@/hooks/useDebounced';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import { ScoreBadge } from '@/features/agent/ScoreBadge';
import { RelationshipBadge } from '@/features/contacts/RelationshipMenu';
import { MAYBE_PERSONAL_LABEL, hasLimits, isNonBusiness, useRelationshipTypes } from '@/features/contacts/relationship';
import { ReviewFilterChip, ReviewRowMarker } from './AiReview';
import { QuestionFilterChip, QuestionRowMark } from './TeamQuestionCard';
import { type ConversationListQuery, type ListFilters, useInboxLabels } from './api';
import { activeFilterCount, chosen, filterChoices, INTENT_OPTIONS, type KeptRow, keepOpened, narrowed, narrowedBesidesSearch, offeredViews, showChannelFilter, withKept, withSearch } from './calm';
import { BulkBar } from './bulk/BulkBar';
import { BulkSends } from './bulk/BulkSends';
import { SnoozedMark } from './bulk/Snoozed';
import { usePicks } from './bulk/usePicks';
import { ChannelBadge } from './ChannelIcon';
import { type RowExtras, RowViewers, SwipeRow } from './ListRowExtras';
import { inboxAgentLabel, inboxAgentOptions } from './aiAgents';
import { heldByOther, INBOX_CHANNELS, previewAuthor, previewKind, waitingMinutes } from './lib';
import { plainMail } from './mail/mailText';
import { FindInOtherMail, OtherMailItem, OtherMailRowLink, receivesMail } from './mail/links';
import { isGuest } from './mentions/guest';
import { MentionedChip, MentionRowMark, marksMention } from './mentions/MentionedMarks';
import { IncidentHead } from './incidents/IncidentHead';
import { FigureChips } from './now/FigureChips';
import { OutcomeFilter } from './outcomes/OutcomeFilter';
import { OutcomeTag } from './outcomes/OutcomeTag';
import type { ConversationStatus, ConversationSummary, InboxChannel, InboxView } from './types';
import { useUnsent } from './unsent';

/**
 * «Necesitan a una persona» (0.8.0): los chats que la IA pasó al equipo y nadie tomó. «No son clientes» (`personal`) va
 * al final: familia, amigos, equipo, proveedores y los tipos propios que no cuentan como cliente no están en las demás
 * vistas ni en sus conteos. Las vistas se acomodan en varias líneas (0.11.0): en una fila, en el escritorio no se podían
 * alcanzar las que no cabían.
 */
const VIEWS: InboxView[] = ['all', 'needs_person', 'mine', 'mentioned', 'unassigned', 'ai', 'personal'];

/**
 * En el escritorio, las vistas van en una sola línea (0.59.0; antes se partían en dos o tres renglones): las tres que
 * más se usan a la vista y las demás en «Más», que muestra la elegida cuando es una de ellas.
 */
const MAIN_VIEWS: InboxView[] = ['all', 'needs_person', 'mine'];
const MORE_VIEWS: InboxView[] = ['mentioned', 'unassigned', 'ai', 'personal'];

/** Una vista de la lista: la elegida con el tinte de la marca (v5), las demás en gris. Lo que espera se nota por su número. */
const viewClass = (active: boolean) =>
    cn(
        'igr:flex igr:h-8 igr:pointer-coarse:h-10 igr:shrink-0 igr:items-center igr:gap-1.5 igr:rounded-md igr:px-2.5 igr:text-support igr:font-medium igr:whitespace-nowrap igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
        active ? 'igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
    );

function ViewCount({ count, urgent = false }: { count: number | undefined; urgent?: boolean }) {
    if (!count) return null;
    return <span className={cn('igr:text-caption igr:tabular-nums', urgent ? 'igr:font-semibold igr:text-warning' : 'igr:opacity-80')}>{count}</span>;
}

/** Lo que se ve al entrar: las abiertas de todo el equipo. */
export const DEFAULT_FILTERS: ListFilters = { view: 'all', status: 'open', q: '', label: '', intent: '', channel: '' };

/**
 * Lista vacía que dice qué hacer (docs/auditoria-2026-11.md U6): sin conversaciones abiertas, ver todas; sin ninguna,
 * cómo llegan los mensajes (WhatsApp con un clic y el botón en la web); con filtros, quitarlos.
 */
function ListEmpty({
    filtered,
    search,
    mail,
    status,
    onlyUnread,
    onShowAll,
    onClear,
    onClearSearch,
    onShowRead,
}: {
    filtered: boolean;
    /** Lo que se busca si es lo único que recorta la lista (0.78.0). */
    search: string | null;
    /** El negocio recibe correos: lo que se busca puede ser uno que no abrió un chat (0.96.0). */
    mail: boolean;
    status: ConversationStatus | 'all';
    /** Con «No leídos» puesto (0.59.1): todo lo de esta lista está leído. */
    onlyUnread: boolean;
    onShowAll: () => void;
    onClear: () => void;
    onClearSearch: () => void;
    onShowRead: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const base = `/w/${workspace.id}`;
    if (onlyUnread) {
        return (
            <div className="igr:space-y-3 igr:p-6 igr:text-center">
                <p className="igr:text-support igr:font-medium igr:text-foreground">{t('inbox.list.allDoneTitle')}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t('inbox.list.unreadEmpty')}</p>
                <Button size="sm" variant="outline" onClick={onShowRead}>
                    {t('inbox.list.unreadOff')}
                </Button>
            </div>
        );
    }
    if (search !== null) {
        return (
            <div className="igr:space-y-3 igr:p-6 igr:text-center">
                <p className="igr:text-support igr:font-medium igr:break-words igr:text-foreground">{t('inbox.list.searchEmpty', { q: search })}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t('inbox.list.searchTip')}</p>
                <Button size="sm" variant="outline" onClick={onClearSearch}>
                    {t('inbox.list.clearSearch')}
                </Button>
                {mail ? <FindInOtherMail q={search} /> : null}
            </div>
        );
    }
    if (filtered) {
        return (
            <div className="igr:space-y-3 igr:p-6 igr:text-center">
                <p className="igr:text-support igr:text-muted-foreground">{t('inbox.list.empty')}</p>
                <Button size="sm" variant="outline" onClick={onClear}>
                    {t('inbox.list.clearFilters')}
                </Button>
            </div>
        );
    }
    if (status !== 'all') {
        return (
            <div className="igr:space-y-3 igr:p-6 igr:text-center">
                <p className="igr:text-support igr:font-medium igr:text-foreground">{t('inbox.list.allDoneTitle')}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t('inbox.list.emptyStatus', { status: t(`inbox.status.${status}`).toLowerCase() })}</p>
                <Button size="sm" variant="outline" onClick={onShowAll}>
                    {t('inbox.list.showAll')}
                </Button>
            </div>
        );
    }
    return (
        <EmptyState
            size="compact"
            bordered={false}
            illustration="conversations"
            title={t('inbox.list.firstTitle')}
            description={t('inbox.list.firstDescription')}
            action={
                workspace.abilities.includes('manageWorkspace') ? (
                    <Button asChild size="sm">
                        <Link to={`${base}/conexiones?tarjeta=whatsapp`}>{t('inbox.list.connectWhatsapp')}</Link>
                    </Button>
                ) : undefined
            }
            secondary={
                workspace.abilities.includes('manageMarketing') ? (
                    <Button asChild size="sm" variant="ghost">
                        <Link to={`${base}/en-el-sitio`}>{t('inbox.list.addWidget')}</Link>
                    </Button>
                ) : undefined
            }
        />
    );
}

/**
 * Lista de conversaciones: búsqueda, vistas (todas, mías, sin asignar, con IA) y, plegados, los filtros de estado,
 * intención y canal. La consulta la hace la página (`list`); aquí solo se cambian los filtros.
 */
export function ConversationListPane({
    selected,
    onSelect,
    list,
    filters,
    onFiltersChange,
    extras = NO_EXTRAS,
}: {
    selected: string | undefined;
    onSelect: (id: string) => void;
    list: ConversationListQuery;
    filters: ListFilters;
    onFiltersChange: Dispatch<SetStateAction<ListFilters>>;
    /** 0.19.0: deslizar con el dedo y precargar al pasar el puntero. */
    extras?: RowExtras;
}) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(filters.q);
    const [showFilters, setShowFilters] = useState(false);
    // Celular: las vistas y los filtros van en una hoja inferior.
    const phone = useMedia(PHONE_QUERY);
    const [sheet, setSheet] = useState(false);
    const q = useDebounced(search, 300);
    const set = (patch: Partial<ListFilters>) => onFiltersChange((prev) => chosen(prev, patch));
    // La búsqueda llega a los filtros (y a la API) 300 ms después de dejar de escribir.
    useEffect(() => {
        onFiltersChange((prev) => withSearch(prev, q));
    }, [q, onFiltersChange]);
    const counts = list.data?.counts;
    const extra = activeFilterCount(filters);
    // «No leídos» (0.59.1): el chat abierto desde esa lista se queda en su lugar mientras esté abierto (`keepOpened`).
    const [kept, setKept] = useState<KeptRow | null>(null);
    const nextKept = keepOpened(kept, list.data?.data, selected, filters.unread);
    if (nextKept !== kept) setKept(nextKept);
    const rows = list.data ? withKept(list.data.data, nextKept) : [];
    // Varios chats a la vez (0.88.0, `bulk/`): elegir en la lista y la barra con lo que se les hace.
    const listRef = useRef<HTMLDivElement>(null);
    const picks = usePicks({ rows, list, view: JSON.stringify(filters), selected, onSelect, extras, listRef, hidden: phone && selected !== undefined });
    const mail = receivesMail(list.data?.accounts);
    const unreadOn = filters.unread === true;
    const unreadCount = counts?.unread_view ?? 0;
    // Varios agentes (0.23.0): el filtro «Agente» solo aparece si hay agentes además del principal.
    const agentOptions = inboxAgentOptions(list.data?.ai_agents, t('inbox.agents.main'));
    // Equipos (0.39.0): el filtro solo aparece si el espacio de trabajo tiene equipos.
    const teams = list.data?.teams ?? [];
    // Solo lo que existe en el negocio (0.59.2): canales conectados, intenciones que ya tiene algún chat, la nota si hay
    // chats calificados y las vistas «Con IA» y «No son clientes» si traen algo. Lo elegido siempre queda a la vista.
    const available = list.data?.available;
    const channelChoices = filterChoices(INBOX_CHANNELS, available?.channels, filters.channel);
    const intentChoices = filterChoices(INTENT_OPTIONS, available?.intents, filters.intent);
    const showQuality = available === undefined || available.quality || filters.quality === 'low';
    const views = offeredViews(VIEWS, available, filters.view);
    const moreViews = offeredViews(MORE_VIEWS, available, filters.view);
    // Al volver del chat (celular), el foco regresa a la conversación que se abrió.
    const previous = useRef(selected);
    useEffect(() => {
        const left = previous.current;
        previous.current = selected;
        if (left !== undefined && selected === undefined) {
            listRef.current?.querySelector<HTMLElement>(`[data-conversation="${CSS.escape(left)}"]`)?.focus({ preventScroll: true });
        }
    }, [selected]);

    const someoneWaiting = (counts?.needs_person ?? 0) > 0 && filters.view !== 'needs_person';
    // «Te nombraron» (0.88.0): los chats donde lo nombraron en una nota y no ha abierto.
    const mentioned = counts?.mentioned ?? 0;
    const namedWaiting = mentioned > 0 && filters.view !== 'mentioned';
    const viewLabel = (v: InboxView) => t(v === 'mentioned' ? 'named.view' : `inbox.list.view.${v}`);
    // Lo escrito en el buscador no es un filtro: «Quitar filtros» lo deja (0.78.0).
    const clearFilters = () => onFiltersChange((prev) => ({ ...DEFAULT_FILTERS, status: 'all', q: prev.q }));
    const clearSearch = () => {
        setSearch('');
        onFiltersChange((prev) => withSearch(prev, ''));
    };
    const searching = filters.q.trim() !== '';
    const searchField = (
        <div className="igr:relative igr:min-w-0 igr:flex-1">
            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
            {/* En el escritorio, junto a «No leídos» y «Filtros» (0.59.1), el texto corto; lo que se puede buscar va en el título. */}
            <Input
                className="igr:pl-8 igr:md:h-8 igr:pointer-coarse:h-10"
                placeholder={t(phone ? 'inbox.list.searchPhone' : 'inbox.list.searchShort')}
                title={phone ? undefined : t('inbox.list.search')}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                aria-label={t('inbox.list.search')}
            />
        </div>
    );
    // «No leídos» (0.59.1): se suma a la vista y a los filtros; el número es el de lo que se ve sin él (`unread_view`).
    const unreadToggle = (
        <Button
            type="button"
            size="sm"
            variant={unreadOn ? 'soft' : 'outline'}
            aria-pressed={unreadOn}
            onClick={() => set({ unread: unreadOn ? undefined : true })}
            title={t('inbox.list.unreadFilterHelp')}
            aria-label={unreadCount > 0 ? t('inbox.list.unreadFilterCount', { count: unreadCount }) : t('inbox.list.unreadFilter')}
            className={cn('igr:shrink-0 igr:gap-1.5 igr:px-2.5 igr:pointer-coarse:h-10', unreadOn && 'igr:ring-1 igr:ring-primary/30')}
        >
            {t('inbox.list.unreadFilter')}
            {unreadCount > 0 ? (
                <span className="igr:min-w-4.5 igr:rounded-full igr:bg-primary igr:px-1 igr:text-center igr:text-caption igr:leading-4.5 igr:font-semibold igr:text-primary-foreground igr:tabular-nums" aria-hidden>
                    {unreadCount}
                </span>
            ) : null}
        </Button>
    );
    // Las vistas rompen línea (0.11.0): todas a la vista con sus conteos, sin desplazar de lado (en el escritorio no hay dedo).
    const viewChips = (
        <div role="group" aria-label={t('inbox.list.views')} className="igr:flex igr:flex-wrap igr:gap-1">
            {views.map((v) => {
                const count =
                    v === 'mentioned' ? mentioned : v === 'mine' ? counts?.mine : v === 'unassigned' ? counts?.unassigned : v === 'personal' ? counts?.personal : v === 'needs_person' ? counts?.needs_person : undefined;
                const urgent = v === 'needs_person' && (count ?? 0) > 0;
                return (
                    <button
                        key={v}
                        type="button"
                        aria-pressed={filters.view === v}
                        onClick={() => set({ view: v })}
                        className={viewClass(filters.view === v)}
                    >
                        {v === 'needs_person' ? <Hand className={cn('igr:size-3.5', urgent && 'igr:text-warning-icon')} aria-hidden /> : null}
                        {viewLabel(v)}
                        <ViewCount count={count} urgent={urgent} />
                    </button>
                );
            })}
        </div>
    );
    const countOf = (v: InboxView) =>
        v === 'mentioned' ? mentioned : v === 'mine' ? counts?.mine : v === 'unassigned' ? counts?.unassigned : v === 'personal' ? counts?.personal : v === 'needs_person' ? counts?.needs_person : undefined;
    // «Te nombraron» puesta se ve en su ficha, debajo: «Más» no la repite.
    const moreActive = MORE_VIEWS.includes(filters.view) && filters.view !== 'mentioned';
    const moreCount = moreActive ? countOf(filters.view) : undefined;
    // Escritorio (0.59.0): una sola línea con «Todas», «Esperan», «Mías» y «Más» (Sin asignar, Con IA, No son clientes). Si no cabe, se acorta
    // el nombre de la que se puso en «Más»: antes se montaba sobre «Mías» y le tapaba el número.
    const viewBar = (
        <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-1">
            <div role="group" aria-label={t('inbox.list.views')} className="igr:flex igr:shrink-0 igr:items-center igr:gap-1">
                {MAIN_VIEWS.map((v) => {
                    const count = countOf(v);
                    const urgent = v === 'needs_person' && (count ?? 0) > 0;
                    const active = filters.view === v;
                    return (
                        <button
                            key={v}
                            type="button"
                            aria-pressed={active}
                            onClick={() => set({ view: v })}
                            title={v === 'needs_person' ? t(`inbox.list.view.${v}`) : undefined}
                            className={viewClass(active)}
                        >
                            {v === 'needs_person' ? <Hand className={cn('igr:size-3.5', urgent && 'igr:text-warning-icon')} aria-hidden /> : null}
                            {t(`inbox.list.viewShort.${v}`)}
                            <ViewCount count={count} urgent={urgent} />
                        </button>
                    );
                })}
            </div>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <button
                        type="button"
                        className={cn(viewClass(moreActive), 'igr:min-w-0 igr:shrink')}
                        title={moreActive ? t(`inbox.list.view.${filters.view}`) : undefined}
                        aria-label={moreActive ? `${t('inbox.list.moreViews')}: ${t(`inbox.list.view.${filters.view}`)}` : t('inbox.list.moreViews')}
                    >
                        <span className="igr:min-w-0 igr:truncate">{moreActive ? t(`inbox.list.view.${filters.view}`) : t('inbox.list.moreViewsShort')}</span>
                        <ViewCount count={moreCount} />
                        <ChevronDown className="igr:size-3.5 igr:shrink-0 igr:opacity-70" aria-hidden />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" className="igr:w-56">
                    {moreViews.map((v) => {
                        const count = countOf(v);
                        return (
                            <DropdownMenuItem key={v} onSelect={() => set({ view: v })}>
                                <span className="igr:flex-1">{viewLabel(v)}</span>
                                {count ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{count}</span> : null}
                                {filters.view === v ? <Check className="igr:text-primary" aria-hidden /> : null}
                            </DropdownMenuItem>
                        );
                    })}
                    {mail ? <OtherMailItem /> : null}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
    const personalNote = filters.view === 'personal' ? <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.list.personalView')}</p> : null;
    const filterFields = (
        <div className={cn('igr:grid igr:gap-2', phone ? 'igr:grid-cols-1' : 'igr:grid-cols-2')}>
            <Select value={filters.status} onChange={(e) => set({ status: e.target.value as ConversationStatus | 'all', widened: undefined })} aria-label={t('inbox.list.status')} className="igr:h-8 igr:pointer-coarse:h-10">
                {(['open', 'pending', 'closed', 'all'] as const).map((s) => (
                    <option key={s} value={s}>
                        {t(`inbox.status.${s}`)}
                    </option>
                ))}
            </Select>
            {intentChoices.length > 0 ? (
                <Select value={filters.intent} onChange={(e) => set({ intent: e.target.value })} aria-label={t('inbox.list.intent')} className="igr:h-8 igr:pointer-coarse:h-10">
                    <option value="">{t('inbox.list.anyIntent')}</option>
                    {intentChoices.map((i) => (
                        <option key={i} value={i}>
                            {t(`inbox.intent.${i}`)}
                        </option>
                    ))}
                </Select>
            ) : null}
            {showChannelFilter(channelChoices, filters.channel) ? (
                <Select
                    value={filters.channel}
                    onChange={(e) => set({ channel: e.target.value as InboxChannel | '' })}
                    aria-label={t('inbox.list.channel')}
                    className="igr:h-8 igr:pointer-coarse:h-10"
                >
                    <option value="">{t('inbox.list.anyChannel')}</option>
                    {channelChoices.map((ch) => (
                        <option key={ch} value={ch}>
                            {t(`inbox.channel.${ch}`)}
                        </option>
                    ))}
                </Select>
            ) : null}
            {showQuality ? (
                <Select value={filters.quality ?? ''} onChange={(e) => set({ quality: e.target.value === 'low' ? 'low' : '' })} aria-label={t('inbox.list.quality')} className="igr:h-8 igr:pointer-coarse:h-10">
                    <option value="">{t('inbox.list.anyQuality')}</option>
                    <option value="low">{t('inbox.list.lowQuality')}</option>
                </Select>
            ) : null}
            <LabelFilter value={filters.label} onChange={(label) => set({ label })} enabled={showFilters || sheet || filters.label !== ''} />
            <OutcomeFilter value={filters.outcome} available={available?.outcomes} onChange={(outcome) => set({ outcome })} />
            <Select
                value={filters.sort ?? ''}
                onChange={(e) => set({ sort: e.target.value === 'waiting' ? 'waiting' : undefined })}
                aria-label={t('inbox.calm.sort')}
                className="igr:h-8 igr:pointer-coarse:h-10"
            >
                <option value="">{t('inbox.calm.sortRecent')}</option>
                <option value="waiting">{t('inbox.calm.sortWaiting')}</option>
            </Select>
            {teams.length > 0 || filters.team ? (
                <Select value={filters.team ?? ''} onChange={(e) => set({ team: e.target.value || undefined })} aria-label={t('inbox.teams.filter')} className="igr:h-8 igr:pointer-coarse:h-10">
                    <option value="">{t('inbox.teams.anyTeam')}</option>
                    {teams.map((tm) => (
                        <option key={tm.id} value={tm.id}>
                            {tm.mine ? t('inbox.teams.mineOption', { name: tm.name }) : tm.name}
                        </option>
                    ))}
                </Select>
            ) : null}
            {agentOptions.length > 1 || filters.ai_agent ? (
                <Select value={filters.ai_agent ?? ''} onChange={(e) => set({ ai_agent: e.target.value || undefined })} aria-label={t('inbox.agents.filter')} className="igr:h-8 igr:pointer-coarse:h-10">
                    <option value="">{t('inbox.agents.anyAgent')}</option>
                    {agentOptions.map((a) => (
                        <option key={a.key} value={a.key}>
                            {inboxAgentLabel(a)}
                        </option>
                    ))}
                </Select>
            ) : null}
        </div>
    );
    const filterTail = (
        <>
            {filters.topic ? (
                <p className="igr:flex igr:items-center igr:gap-1.5">
                    <Badge variant="brand" className="igr:max-w-full igr:gap-1">
                        <span className="igr:truncate">{filters.topicName ? t('inbox.list.topicNamed', { name: filters.topicName }) : t('inbox.list.topicFilter')}</span>
                        <button type="button" className="igr:relative igr:-mr-1 igr:rounded-sm igr:p-0.5 igr:outline-none igr:after:absolute igr:after:-inset-2 igr:hover:bg-primary/15 igr:focus-visible:ring-2 igr:focus-visible:ring-ring" onClick={() => set({ topic: undefined, topicName: undefined })} aria-label={t('inbox.list.clearTopic')}>
                            <X className="igr:size-3" aria-hidden />
                        </button>
                    </Badge>
                </p>
            ) : null}
            {/* Lo que te espera a ti: donde te nombraron (0.88.0; en el celular, entre las vistas) y lo que la IA te pregunta (0.87.0). Sin nada, no ocupa espacio. */}
            <div className="igr:flex igr:flex-wrap igr:gap-1.5 igr:empty:hidden">
                {phone ? null : <MentionedChip active={filters.view === 'mentioned'} count={mentioned} onChange={(on) => set({ view: on ? 'mentioned' : 'all' })} />}
                <QuestionFilterChip active={filters.ai_question === true} count={counts?.ai_question ?? 0} onChange={(on) => set({ ai_question: on || undefined })} />
                <ReviewFilterChip
                    active={filters.ai_review === true}
                    count={counts?.ai_review ?? list.data?.data.filter((x) => x.ai_review).length ?? 0}
                    onChange={(on) => set({ ai_review: on || undefined })}
                />
            </div>
        </>
    );

    return (
        <div className="igr:flex igr:h-full igr:flex-col">
            {/* Flex con gap y no space-y: los filtros plegados (display: none) no dejan un hueco. */}
            {phone ? (
                // Celular (0.27.0, C8): la búsqueda y un botón con la vista; las vistas y los filtros van en una hoja.
                <div className="igr:flex igr:gap-2 igr:border-b igr:px-3 igr:py-2">
                    {searchField}
                    <Button
                        variant={extra > 0 || filters.view !== 'all' || unreadOn ? 'secondary' : 'outline'}
                        className="igr:relative igr:h-9 igr:max-w-[45%] igr:shrink-0 igr:gap-1.5 igr:px-2.5 igr:pointer-coarse:h-10"
                        onClick={() => setSheet(true)}
                        aria-haspopup="dialog"
                        aria-label={[
                            t('inbox.calm.filtersButton', { view: viewLabel(filters.view) }),
                            unreadOn ? t('inbox.list.unreadFilter') : null,
                            extra > 0 ? t('inbox.list.filtersActive', { count: extra }) : null,
                            someoneWaiting ? t('inbox.calm.someoneWaiting') : null,
                            namedWaiting ? t('named.pending', { count: mentioned }) : null,
                        ]
                            .filter(Boolean)
                            .join('. ')}
                    >
                        <ListFilter aria-hidden />
                        <span className="igr:truncate">
                            {unreadOn ? t('inbox.list.viewUnread', { view: viewLabel(filters.view) }) : viewLabel(filters.view)}
                        </span>
                        {extra > 0 ? <span className="igr:rounded-full igr:bg-primary igr:px-1.5 igr:text-caption igr:font-semibold igr:text-primary-foreground igr:tabular-nums">{extra}</span> : null}
                        {someoneWaiting || namedWaiting ? (
                            <span className={cn('igr:absolute igr:-top-0.5 igr:-right-0.5 igr:size-2.5 igr:rounded-full igr:ring-2 igr:ring-card', someoneWaiting ? 'igr:bg-warning-icon' : 'igr:bg-primary')} aria-hidden />
                        ) : null}
                    </Button>
                    <Sheet open={sheet} onOpenChange={setSheet}>
                        <SheetContent side="bottom" aria-describedby={undefined}>
                            <SheetHeader>
                                <SheetTitle>{t('inbox.calm.sheetTitle')}</SheetTitle>
                            </SheetHeader>
                            <SheetBody className="igr:flex igr:flex-col igr:gap-3">
                                {viewChips}
                                <div>{unreadToggle}</div>
                                {personalNote}
                                {filterFields}
                                {filterTail}
                                {mail ? <OtherMailRowLink /> : null}
                            </SheetBody>
                            <SheetFooter>
                                {extra > 0 ? (
                                    <Button variant="ghost" onClick={clearFilters}>
                                        {t('inbox.list.clearFilters')}
                                    </Button>
                                ) : null}
                                <Button onClick={() => setSheet(false)}>{t('inbox.calm.showResults')}</Button>
                            </SheetFooter>
                        </SheetContent>
                    </Sheet>
                </div>
            ) : (
                <div className="igr:flex igr:flex-col igr:gap-2 igr:border-b igr:px-3 igr:pt-3 igr:pb-2">
                    <div className="igr:flex igr:gap-2">
                        {searchField}
                        {unreadToggle}
                        <Button
                            variant={showFilters || extra > 0 ? 'secondary' : 'outline'}
                            size="icon"
                            className="igr:relative igr:size-8 igr:shrink-0 igr:pointer-coarse:size-10"
                            onClick={() => setShowFilters((v) => !v)}
                            aria-expanded={showFilters}
                            aria-controls="inbox-filters"
                            aria-label={extra > 0 ? t('inbox.list.filtersActive', { count: extra }) : t('inbox.list.filters')}
                        >
                            <ListFilter aria-hidden />
                            {extra > 0 ? (
                                <span className="igr:absolute igr:-top-1.5 igr:-right-1.5 igr:min-w-4.5 igr:rounded-full igr:bg-primary igr:px-1 igr:text-center igr:text-caption igr:leading-4.5 igr:font-semibold igr:text-primary-foreground igr:tabular-nums">
                                    {extra}
                                </span>
                            ) : null}
                        </Button>
                    </div>
                    {viewBar}
                    {personalNote}
                    <div id="inbox-filters" className={cn(!showFilters && 'igr:hidden')}>
                        {filterFields}
                    </div>
                    {filterTail}
                </div>
            )}
            {/* De una cifra de «Ahora» (0.88.0): a la vista también en el celular, donde los demás filtros van en la hoja. */}
            <FigureChips filters={filters} onChange={set} />
            {filters.incident ? <IncidentHead id={filters.incident} onClose={() => set({ incident: undefined })} /> : null}
            <div ref={listRef} className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto">
                {showingStale(list) ? <StaleNotice className="igr:sticky igr:top-0 igr:z-10 igr:bg-card" /> : null}
                {blockedByError(list) ? (
                    <div className="igr:p-3">
                        <ErrorState error={list.error} onRetry={() => void list.refetch()} />
                    </div>
                ) : !list.data ? (
                    <div className="igr:space-y-0.5 igr:p-2">
                        {Array.from({ length: 7 }, (_, i) => (
                            <div key={i} className="igr:flex igr:gap-3 igr:px-2.5 igr:py-3">
                                <Skeleton className="igr:size-10 igr:rounded-full" />
                                <div className="igr:flex-1 igr:space-y-2 igr:pt-1">
                                    <Skeleton className="igr:h-3.5 igr:w-2/3" />
                                    <Skeleton className="igr:h-3 igr:w-full" />
                                </div>
                            </div>
                        ))}
                    </div>
                ) : rows.length === 0 ? (
                    <ListEmpty
                        filtered={narrowed(filters)}
                        search={searching && !narrowedBesidesSearch(filters) ? filters.q.trim() : null}
                        mail={mail}
                        status={filters.status}
                        onlyUnread={unreadOn}
                        onShowAll={() => set({ status: 'all' })}
                        onClear={clearFilters}
                        onClearSearch={clearSearch}
                        onShowRead={() => set({ unread: undefined })}
                    />
                ) : (
                    <ul aria-label={t('inbox.list.title')} className="igr:space-y-0.5 igr:p-2" {...picks.area}>
                        {rows.map((c) => (
                            <ListItem
                                key={c.id}
                                c={c}
                                selected={selected === c.id}
                                onSelect={picks.tap}
                                onPick={picks.pick}
                                extras={picks.rowExtras}
                                picking={picks.picking}
                                checked={picks.picks.chats.has(c.id)}
                                touch={picks.touch}
                                showStatus={filters.status === 'all'}
                                named={marksMention(c, filters.view === 'mentioned')}
                            />
                        ))}
                    </ul>
                )}
                {list.data && list.data.data.length > 0 && list.hasNextPage && list.fetchNextPage ? (
                    <LoadMore root={listRef} loading={list.isFetchingNextPage === true} onLoad={list.fetchNextPage} />
                ) : null}
                {/* 0.81.0: «Todas» son las vistas, no los estados: se dice que las cerradas no están y cómo verlas. Desde la v5 va
                    al final, donde se pregunta quien no encontró el chat, y no encima de todos los chats. */}
                {rows.length > 0 && !searching && !unreadOn && (filters.status === 'open' || filters.status === 'all') ? (
                    <p className="igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-x-1.5 igr:px-4 igr:pt-2 igr:pb-5 igr:text-center igr:text-caption igr:text-muted-foreground">
                        {t(filters.status === 'open' ? 'inbox.list.onlyOpen' : 'inbox.list.withClosed')}
                        <button
                            type="button"
                            onClick={() => set({ status: filters.status === 'open' ? 'all' : 'open', widened: undefined })}
                            className="igr:rounded-sm igr:py-1 igr:font-medium igr:text-primary igr:pointer-coarse:py-3 igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                        >
                            {t(filters.status === 'open' ? 'inbox.list.seeClosed' : 'inbox.list.seeOpen')}
                        </button>
                        {/* En el computador la casilla sale al pasar por el chat; con el dedo no hay cómo saberlo. */}
                        {picks.touch && !picks.picking && rows.length > 1 ? <span className="igr:basis-full">{t('inboxBulk.bar.hold')}</span> : null}
                    </p>
                ) : null}
            </div>
            {list.data ? <BulkSends onOpenChat={onSelect} /> : null}
            {picks.picking ? <BulkBar bulk={picks} /> : null}
        </div>
    );
}

/** Filtrar por una etiqueta (C8, 0.27.0): las de los chats que la persona ve, pedidas al abrir los filtros. */
function LabelFilter({ value, onChange, enabled }: { value: string; onChange: (label: string) => void; enabled: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const labels = useInboxLabels(workspace.id, enabled).data ?? [];
    const options = value !== '' && !labels.includes(value) ? [value, ...labels] : labels;
    if (options.length === 0) return null;
    return (
        <Select value={value} onChange={(e) => onChange(e.target.value)} aria-label={t('inbox.calm.label')} className="igr:h-8 igr:pointer-coarse:h-10">
            <option value="">{t('inbox.calm.anyLabel')}</option>
            {options.map((l) => (
                <option key={l} value={l}>
                    {l === MAYBE_PERSONAL_LABEL ? t('inbox.personal.maybeBadge') : l}
                </option>
            ))}
        </Select>
    );
}

/**
 * La página siguiente de la lista (E1, 0.26.1): se pide sola al acercarse al final (un observador sobre la lista) y con
 * el botón, que también sirve con el teclado y el lector de pantalla.
 */
function LoadMore({ root, loading, onLoad }: { root: RefObject<HTMLDivElement | null>; loading: boolean; onLoad: () => unknown }) {
    const { t } = useTranslation();
    const sentinel = useRef<HTMLDivElement>(null);
    const load = useRef(onLoad);
    useEffect(() => {
        load.current = onLoad;
    }, [onLoad]);
    useEffect(() => {
        const el = sentinel.current;
        if (!el || loading || typeof IntersectionObserver === 'undefined') return undefined;
        // Se vuelve a observar al terminar cada carga: si el final sigue a la vista (lista corta), pide la siguiente.
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((e) => e.isIntersecting)) void load.current();
        }, { root: root.current, rootMargin: '0px 0px 240px 0px' });
        observer.observe(el);
        return () => observer.disconnect();
    }, [loading, root]);
    return (
        <div ref={sentinel} className="igr:flex igr:justify-center igr:p-3">
            <Button variant="ghost" size="sm" onClick={() => void onLoad()} disabled={loading} aria-busy={loading}>
                {loading ? <Loader2 className="igr:size-3.5 igr:animate-spin" aria-hidden /> : null}
                {loading ? t('inbox.list.loadingMore') : t('inbox.list.loadMore')}
            </Button>
        </div>
    );
}

const NO_EXTRAS: RowExtras = {};

/**
 * Una fila de la lista (0.42.0, memorizada): la conversación conserva su identidad entre consultas («structural sharing»
 * de TanStack Query) y `onSelect` y `extras` son estables, así un evento en tiempo real vuelve a pintar solo las filas que
 * cambiaron. `content-visibility: auto` deja sin pintar las filas fuera de la vista (el tamaño de cada una se recuerda
 * con `contain-intrinsic-size: auto`), sin cambiar el foco, el lector de pantalla ni la búsqueda del navegador.
 */
const ListItem = memo(function ListItem({
    c,
    selected,
    onSelect,
    onPick,
    extras,
    picking,
    checked,
    touch,
    showStatus = false,
    named = false,
}: {
    c: ConversationSummary;
    selected: boolean;
    /** Tocar la fila: abre el chat o, con Mayús o con el dedo mientras se elige, la elige. */
    onSelect: (id: string, shift?: boolean) => void;
    onPick: (id: string, through?: boolean) => void;
    extras: RowExtras;
    /** Hay chats elegidos (0.88.0): la casilla toma el sitio de la foto. */
    picking: boolean;
    checked: boolean;
    /** Con el dedo no hay casilla aparte: mientras se elige, la fila entera lo es. */
    touch: boolean;
    /** Con todos los estados a la vista (al buscar o en «Todas»), la fila dice si el chat está cerrado o en espera (0.78.0). */
    showStatus?: boolean;
    /** La fila dice quién lo nombró en ese chat (0.88.0). */
    named?: boolean;
}) {
    const { t } = useTranslation();
    // El que lleva otra persona, donde solo la nombraron, no se elige (0.88.0): nada de la barra se le puede hacer.
    const pickable = !isGuest(c);
    return (
        <li className="igr:group/row igr:relative igr:[content-visibility:auto] igr:[contain-intrinsic-size:auto_72px]">
            <SwipeRow c={c} extras={extras}>
                <Row c={c} selected={selected} onSelect={onSelect} pickable={pickable} picking={picking && pickable} checked={checked} asBox={picking && touch && pickable} showStatus={showStatus} named={named} />
            </SwipeRow>
            {!pickable || (picking && touch) ? null : (
                // Encima de la foto y solo con el mouse: el teclado elige con X, sin sumarle una parada por fila.
                <button
                    type="button"
                    role="checkbox"
                    aria-checked={checked}
                    aria-label={t('inboxBulk.bar.pick', { name: c.contact?.name ?? t('inbox.unknownContact') })}
                    aria-keyshortcuts="X"
                    tabIndex={-1}
                    onClick={(e) => onPick(c.id, e.shiftKey)}
                    className={cn('igr:absolute igr:top-1 igr:left-1 igr:h-14 igr:w-13 igr:rounded-lg igr:outline-none', !picking && 'igr:pointer-events-none igr:group-hover/row:pointer-events-auto')}
                />
            )}
        </li>
    );
});

/** Una conversación: avatar con el canal, nombre, cuándo, el último mensaje y lo que pide atención. `asBox`: la fila misma es la casilla. */
function Row({ c, selected, onSelect, pickable, picking, checked, asBox, showStatus, named }: { c: ConversationSummary; selected: boolean; onSelect: (id: string, shift?: boolean) => void; pickable: boolean; picking: boolean; checked: boolean; asBox: boolean; showStatus: boolean; named: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // La fila no se vuelve a pintar si el chat no cambia: sin el reloj, «hace 7 minutos» y la espera se congelaban (0.84.0).
    const now = useNow();
    // Lo que se quedó en el navegador o lo que WhatsApp o Meta rechazaron después (`preview.undelivered`): nadie lo recibió.
    const mineFailed = useUnsent(c.id).length > 0;
    const failed = mineFailed || Boolean(c.preview?.undelivered);
    // Los de un chat que lleva otra persona, donde solo lo nombraron (0.88.0), no son suyos: tampoco van en «No leídos».
    const unread = c.unread_count > 0 && !isGuest(c);
    const types = useRelationshipTypes(workspace.id).data?.data;
    const personal = isNonBusiness(c.contact?.relationship, types);
    // Un tipo propio que cuenta como cliente pero apaga algo (la IA, el marketing) también se ve en la lista.
    const marked = personal || (c.contact?.relationship !== 'customer' && hasLimits(c.contact?.relationship, types));
    const waiting = personal ? null : waitingMinutes(c, now);
    const author = previewAuthor(c.preview);
    // Con una respuesta lista para enviar (0.87.0), eso dice qué falta: la marca del traspaso sobra.
    const handoff = c.ai_hold === 'handoff' && c.ai_question?.state !== 'ready';
    // Lo contesta otro asistente (0.87.0): tu IA no atiende, así que no sale su robot.
    const other = heldByOther(c);
    // Pospuesto (0.88.0): cuándo vuelve ya dice que está en espera.
    const snoozed = c.status === 'pending' && Boolean(c.snoozed_until);
    // Cómo terminó, si se dijo (0.88.0): eso ya dice que está cerrado, así que no va «Cerrada» al lado.
    const ended = c.status === 'closed' ? (c.outcome ?? null) : null;
    const badge = ended === null && !snoozed && showStatus && (c.status === 'closed' || c.status === 'pending') ? c.status : null;
    // La nota baja (1–2) del chat ya calificado (0.18.0).
    const lowScore = typeof c.quality_score === 'number' && c.quality_score <= 2;
    return (
        <button
            type="button"
            id={`chat-row-${c.id}`}
            data-conversation={c.id}
            onClick={(e) => onSelect(c.id, e.shiftKey)}
            role={asBox ? 'checkbox' : undefined}
            aria-checked={asBox ? checked : undefined}
            aria-current={selected ? 'true' : undefined}
            className={cn(
                'igr:flex igr:w-full igr:gap-3 igr:rounded-lg igr:px-2.5 igr:py-2.5 igr:text-left igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset',
                selected || checked ? 'igr:bg-brand-soft' : 'igr:hover:bg-accent',
            )}
        >
            <span aria-hidden className="igr:relative igr:mt-px igr:size-10 igr:shrink-0 igr:self-start">
                <span className={picking ? 'igr:opacity-0' : pickable ? 'igr:group-hover/row:opacity-0' : undefined}>
                    <Avatar name={c.contact?.name} seed={c.contact?.id ?? c.id} className="igr:size-10 igr:text-support" />
                    <ChannelBadge channel={c.channel} className={selected || checked ? 'igr:ring-brand-soft' : undefined} />
                </span>
                {/* La casilla toma el sitio de la foto: la fila no se corre ni se le quita ancho al nombre. */}
                {pickable ? (
                    <span className={cn('igr:absolute igr:inset-0 igr:flex igr:items-center igr:justify-center', picking ? null : 'igr:opacity-0 igr:group-hover/row:opacity-100')}>
                        <span className={cn('igr:flex igr:size-5 igr:items-center igr:justify-center igr:rounded-full igr:border', checked ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:border-input igr:bg-card')}>
                            {checked ? <Check className="igr:size-3.5" /> : null}
                        </span>
                    </span>
                ) : null}
            </span>
            <span className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:gap-0.5">
                <span className="igr:flex igr:items-center igr:gap-1.5">
                    <span className={cn('igr:min-w-0 igr:flex-1 igr:truncate igr:text-body igr:leading-5 igr:text-foreground', unread ? 'igr:font-semibold' : 'igr:font-medium')}>
                        {c.contact?.name ?? t('inbox.unknownContact')}
                    </span>
                    {!personal && c.ai_hold === 'team' ? <Pause className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" role="img" aria-label={t('inbox.list.aiPaused')} /> : null}
                    {/* Con varios agentes el emoji del agente ya dice que la IA atiende: sin el robot al lado. */}
                    {c.ai_mode !== 'off' && !personal && !other ? (
                        c.ai_mode === 'auto' ? (
                            c.ai_agent ? null : (
                                <Bot className="igr:size-3.5 igr:shrink-0 igr:text-ai-icon" role="img" aria-label={t('inbox.ai.autoLong')} />
                            )
                        ) : (
                            <Sparkles className="igr:size-3.5 igr:shrink-0 igr:text-ai-icon" role="img" aria-label={t('inbox.ai.assistLong')} />
                        )
                    ) : null}
                    {c.ai_agent && c.ai_mode !== 'off' && !personal && !other ? (
                        <span role="img" aria-label={t('inbox.agents.rowLabel', { name: c.ai_agent.name })} title={t('inbox.agents.rowLabel', { name: c.ai_agent.name })} className="igr:shrink-0 igr:text-caption igr:leading-none">
                            {c.ai_agent.avatar || '🤖'}
                        </span>
                    ) : null}
                    {personal ? null : <ReviewRowMarker c={c} />}
                    <RowViewers id={c.id} />
                    <span className={cn('igr:shrink-0 igr:text-caption igr:tabular-nums', unread ? 'igr:font-medium igr:text-primary' : 'igr:text-muted-foreground')}>
                        {formatRelative(c.last_message_at, workspace.locale, now)}
                    </span>
                </span>
                <span className="igr:flex igr:items-center igr:gap-1.5">
                    {failed ? (
                        // Lo que se escribió aquí y no salió (0.84.0) pesa más que el último mensaje: nadie lo recibió.
                        <span className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-1 igr:text-support igr:font-medium igr:text-destructive">
                            <CircleAlert className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            <span className="igr:truncate">{t(mineFailed || c.preview?.author?.kind === 'me' ? 'inbox.unsent.row' : 'inbox.unsent.rowOther')}</span>
                        </span>
                    ) : (
                        <span className={cn('igr:min-w-0 igr:flex-1 igr:truncate igr:text-support', unread ? 'igr:text-foreground' : 'igr:text-muted-foreground')}>
                            {/* Un correo se reconoce por su asunto (0.96.0); lo que dice, después. */}
                            {c.subject ? <span className={unread ? undefined : 'igr:text-foreground'}>{c.subject} · </span> : null}
                            {author ? `${'name' in author ? author.name : t(author.key)}: ` : ''}
                            <PreviewText preview={c.preview} mail={c.channel === 'email'} />
                        </span>
                    )}
                    {unread ? (
                        <span
                            className="igr:min-w-4.5 igr:rounded-full igr:bg-primary igr:px-1.5 igr:text-center igr:text-caption igr:leading-4.5 igr:font-semibold igr:text-primary-foreground igr:tabular-nums"
                            aria-label={t('inbox.list.unread', { count: c.unread_count })}
                        >
                            {c.unread_count}
                        </span>
                    ) : null}
                </span>
                {named || badge || ended || snoozed || other || c.task_kind || c.ai_question || c.intent || c.labels.length > 0 || handoff || c.assignee || c.team || marked || lowScore || (waiting !== null && waiting >= 1) ? (
                    // Una sola línea (0.59.0): lo que no cabe baja a una segunda línea que queda oculta (alto fijo), en el orden
                    // de importancia: la acción en curso (0.79.0), nota baja, relación, la espera, la intención, las etiquetas y
                    // a quién está asignado.
                    <span className="igr:mt-0.5 igr:flex igr:h-[22px] igr:flex-wrap igr:items-center igr:gap-1.5 igr:overflow-hidden">
                        {named ? <MentionRowMark c={c} /> : null}
                        {badge ? <Badge variant="secondary">{t(`inbox.list.rowStatus.${badge}`)}</Badge> : null}
                        {snoozed ? <SnoozedMark c={c} /> : null}
                        {ended ? <OutcomeTag outcome={ended} /> : null}
                        {other ? (
                            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-muted-foreground">
                                <Bot className="igr:size-3.5" aria-hidden />
                                {t('otherAssistant.list')}
                            </span>
                        ) : null}
                        {c.task_kind ? <Badge>{t(`chatActions.list.${c.task_kind}`)}</Badge> : null}
                        {lowScore ? <ScoreBadge score={c.quality_score ?? 0} className="igr:h-5" /> : null}
                        {marked ? <RelationshipBadge value={c.contact?.relationship} /> : null}
                        <QuestionRowMark c={c} />
                        {handoff ? (
                            // Sin recuadro (v5): con varios chats esperando, la lista se llenaba de etiquetas amarillas iguales.
                            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-warning" title={t('inbox.handoff.badge')}>
                                <Hand className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
                                {waiting !== null && waiting >= 1 ? t('inbox.list.handoffWait', { time: waitText(waiting) }) : t('inbox.handoff.badge')}
                            </span>
                        ) : null}
                        {waiting !== null && waiting >= 1 && (!handoff || c.late) ? (
                            // 0.47.0: la espera que pasó el tiempo máximo de respuesta se ve en rojo y lo dice.
                            <span
                                className={cn(
                                    'igr:inline-flex igr:items-center igr:gap-0.5 igr:text-caption igr:tabular-nums',
                                    c.late ? 'igr:font-medium igr:text-destructive' : waiting >= 15 ? 'igr:font-medium igr:text-warning' : 'igr:text-muted-foreground',
                                )}
                            >
                                <Hourglass className="igr:size-3" aria-hidden />
                                {t(c.late ? 'inbox.list.late' : 'inbox.list.waiting', { time: waitText(waiting) })}
                            </span>
                        ) : null}
                        {c.intent && c.intent !== 'other' && !(personal && c.intent === 'personal') ? (
                            <Badge variant={c.intent === 'complaint' || c.intent === 'optout' ? 'destructive' : 'secondary'}>{t(`inbox.intent.${c.intent}`)}</Badge>
                        ) : null}
                        {c.labels
                            .filter((l) => !(personal && l === MAYBE_PERSONAL_LABEL))
                            .slice(0, 2)
                            .map((l) => (
                                <Badge key={l} variant="outline">
                                    {l === MAYBE_PERSONAL_LABEL ? t('inbox.personal.maybeBadge') : l}
                                </Badge>
                            ))}
                        {c.assignee?.name ? (
                            <span className="igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                                <UserRoundCheck className="igr:size-3 igr:shrink-0" aria-hidden />
                                <span className="igr:truncate">{c.assignee.name}</span>
                            </span>
                        ) : c.team ? (
                            // Sin dueño y en un equipo: espera en la cola de ese equipo.
                            <span className="igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                                <Users className="igr:size-3 igr:shrink-0" aria-hidden />
                                <span className="igr:truncate">{t('inbox.teams.queueOf', { name: c.team.name })}</span>
                            </span>
                        ) : null}
                    </span>
                ) : null}
            </span>
        </button>
    );
}

/** Cuánto lleva esperando, corto: «45 min», «3 h», «2 d». */
const waitText = (minutes: number) => (minutes < 60 ? `${minutes} min` : minutes < 2880 ? `${Math.floor(minutes / 60)} h` : `${Math.floor(minutes / 1440)} d`);

const PREVIEW_ICON = {
    image: ImageIcon,
    sticker: Smile,
    audio: Mic,
    video: Video,
    document: FileText,
    location: MapPin,
    contacts: Contact,
    share: Repeat2,
    story_reply: CircleDashed,
    story_mention: CircleDashed,
    ephemeral: EyeOff,
    order: ShoppingBag,
    erased: Trash2,
    other: MessageSquare,
} as const;

/** El último mensaje en la lista; si es un archivo sin texto, su ícono y qué es («Foto», «Audio»…); un documento, con su nombre (0.87.0). */
function PreviewText({ preview, mail }: { preview: ConversationSummary['preview']; mail: boolean }) {
    const { t } = useTranslation();
    const kind = previewKind(preview);
    if (kind === 'text') return <>{mail && preview?.text ? plainMail(preview.text) : preview?.text}</>;
    if (kind === 'none') return <>{mail && preview ? t('inboxEmail.only.row') : '—'}</>;
    const Icon = PREVIEW_ICON[kind];
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:align-bottom">
            <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
            {kind === 'erased' ? t(`inboxFile.done.${preview?.erased ?? 'file'}`) : ((kind === 'document' ? preview?.file : null) ?? t(`inbox.attachment.${kind}`))}
        </span>
    );
}
