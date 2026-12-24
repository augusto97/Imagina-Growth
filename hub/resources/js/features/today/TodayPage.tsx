import { AlarmClock, CalendarCheck, CalendarClock, CalendarX, Check, ChevronDown, ChevronLeft, ChevronRight, ExternalLink, Flame, ListTodo, MessageCircle, MessageCircleReply, MoreHorizontal, Phone, Plug, Send, Snail, Sparkles } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useSearchParams } from 'react-router';
import { NoAccess } from '@/app/NoAccess';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { Select, Textarea } from '@/components/ui/input';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useFollowFocus } from '@/hooks/useFollowFocus';
import { useMedia, XL_QUERY } from '@/hooks/useMedia';
import { useNow } from '@/hooks/useNow';
import { isTypingTarget, overlayOpen } from '@/hooks/useShortcuts';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatNumber, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useTeam } from '@/features/leads/api';
import { TemperatureTag } from '@/features/leads/TemperatureTag';
import { askHowItWent } from '@/features/outcome/store';
import { blockedByError } from '@/lib/staleQuery';
import { websCan } from '@/lib/webs';
import { LastMessage } from './LastMessage';
import { PaceCard } from './PaceCard';
import { useDoneToday, useSendToday, useSnoozeToday, useSuggestion, useToday, useTodayKinds } from './api';
import {
    AUTO_SUGGEST,
    GROUP_PAGE,
    MOST,
    PLAN_PAGE,
    canSend,
    chatLink,
    groupByKind,
    isToday,
    kindLabelKey,
    missingKinds,
    neighbors,
    nextKey,
    pickKey,
    placeOf,
    telLink,
    timeOf,
    totalItems,
    whenShort,
    type TodayGroup,
} from './logic';
import { TODAY_KINDS, type TodayItem, type TodayKind } from './types';

const KIND: Record<TodayKind, { icon: typeof Flame; tone: IconTone }> = {
    reply: { icon: MessageCircleReply, tone: 'emerald' },
    first_contact: { icon: Flame, tone: 'rose' },
    task: { icon: ListTodo, tone: 'sky' },
    next_step: { icon: CalendarClock, tone: 'violet' },
    stale: { icon: Snail, tone: 'amber' },
    confirm_booking: { icon: CalendarCheck, tone: 'sky' },
    no_show: { icon: CalendarX, tone: 'amber' },
};

/**
 * «Hoy», el asistente del vendedor (M18): a quién escribirle hoy y qué decirle, en orden de urgencia. Cada ítem trae el
 * mensaje que sugiere la IA (con los datos del lead) y se envía con un clic por el despachador (ventana de 24 h,
 * plantillas, consentimiento y horario legal); también se marca hecho o se pospone. Los chips filtran por motivo y cada
 * grupo muestra los primeros (el resto con «Ver más»), así la lista se recorre rápido en el celular. Desde la 0.27.0 (K3)
 * cada ítem dice lo último que escribió el cliente y lleva «Abrir chat» y «Llamar»; la agenda suma las citas de hoy sin
 * confirmar y quien no asistió ayer. Una fila dice solo lo que cambia (0.84.0): el motivo ya lo dice su grupo.
 *
 * En una tienda, `/hoy` lleva a «Hoy en tu tienda» (0.81.0); la lista de su embudo sigue en `?ver=embudo`, a donde
 * apuntan el embudo, el Inicio y el aviso de la mañana. Quien no ve toda la base se queda aquí: esa página no le sirve.
 */
export function TodayPage() {
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const storeToday = workspace.abilities.includes('viewAllContacts') && workspace.abilities.includes('useInbox');
    // Donde los pedidos no llegan (0.95.0) esa página saldría vacía: su día es el de sus conversaciones.
    if (workspace.business_type === 'store' && websCan(workspace, 'orders') && storeToday && params.get('ver') !== 'embudo') {
        return <Navigate to={`/w/${workspace.id}/hoy/tienda`} replace />;
    }
    return <FunnelToday />;
}

function FunnelToday() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seeAll = useCan('viewAllContacts');
    const canUse = useCan('useLeads');
    const [owner, setOwner] = useState(seeAll ? 'all' : 'me');
    const [chosen, setChosen] = useState<TodayKind | 'all'>('all');
    const [shown, setShown] = useState<Partial<Record<TodayKind, number>>>({});
    const today = useToday(workspace.id, canUse ? owner : '');
    const team = useTeam(workspace.id);
    const counts = useMemo(() => today.data?.counts ?? {}, [today.data?.counts]);
    const items = useMemo(() => today.data?.items ?? [], [today.data?.items]);
    const total = totalItems(counts);
    const wide = useMedia(XL_QUERY);
    // Un motivo que ya se terminó no deja la pantalla en blanco: vuelve a verse todo.
    const kind = chosen !== 'all' && (counts[chosen] ?? 0) > 0 ? chosen : 'all';
    const [first, step] = wide ? [PLAN_PAGE, PLAN_PAGE * 2] : [GROUP_PAGE, GROUP_PAGE * 2];
    const limits = useMemo(
        () => Object.fromEntries(TODAY_KINDS.map((k) => [k, kind === 'all' || k === kind ? (shown[k] ?? (k === kind ? first + step : first)) : 0])) as Record<TodayKind, number>,
        [kind, shown, first, step],
    );
    const more = useTodayKinds(workspace.id, owner, missingKinds(items, counts, limits));
    const groups = groupByKind(items, more, counts, limits).filter((g) => kind === 'all' || g.kind === kind);
    const open = (group: TodayGroup) => setShown({ ...shown, [group.kind]: group.limit + step });
    const follow = useFollowFocus(items);
    const rows = groups.flatMap((g) => g.rows);

    const autoKeys = new Set(items.slice(0, AUTO_SUGGEST).map((i) => i.key));

    if (!canUse) return <NoAccess />;

    return (
        <>
            <PageHeader
                title={t('today.title')}
                description={t('today.description')}
                actions={
                    seeAll ? (
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <span className="igr:text-muted-foreground">{t('today.owner')}</span>
                            <Select className="igr:w-48" value={owner} onChange={(e) => setOwner(e.target.value)}>
                                <option value="all">{t('today.owners.all')}</option>
                                <option value="me">{t('today.owners.me')}</option>
                                <option value="none">{t('today.owners.none')}</option>
                                {(team.data?.data ?? []).map((m) => (
                                    <option key={m.id} value={m.id}>
                                        {m.name}
                                    </option>
                                ))}
                            </Select>
                        </label>
                    ) : null
                }
            />
            {owner === 'me' || owner.startsWith('usr_') ? <PaceCard user={owner} name={team.data?.data.find((m) => m.id === owner)?.name} /> : null}
            <StaleLine query={today} />
            {blockedByError(today) ? (
                <ErrorState error={today.error} onRetry={() => void today.refetch()} />
            ) : today.isPending ? (
                <div className="igr:space-y-3" aria-busy>
                    <Skeleton className="igr:h-8 igr:w-96 igr:max-w-full" />
                    {[0, 1, 2].map((i) => (
                        <Skeleton key={i} className="igr:h-44 igr:rounded-xl" />
                    ))}
                </div>
            ) : total === 0 ? (
                <EmptyState
                    illustration="celebration"
                    title={t(workspace.business_type === 'store' ? 'today.emptyTitleStore' : 'today.emptyTitle')}
                    description={t('today.emptyHelp', { days: today.data.stale_days })}
                    action={
                        <Button variant="outline" asChild>
                            <Link to={`/w/${workspace.id}/leads`}>{t('today.seeLeads')}</Link>
                        </Button>
                    }
                />
            ) : (
                <div className="igr:space-y-5">
                    <ChipGroup label={t('today.filter')} scroll>
                        <Chip pressed={kind === 'all'} onClick={() => setChosen('all')} count={formatNumber(total, workspace.locale)}>
                            {t('today.all')}
                        </Chip>
                        {TODAY_KINDS.filter((k) => (today.data.counts[k] ?? 0) > 0).map((k) => (
                            <Chip key={k} pressed={kind === k} icon={KIND[k].icon} onClick={() => setChosen(k)} count={formatNumber(today.data.counts[k] ?? 0, workspace.locale)}>
                                {t(kindLabelKey(k))}
                            </Chip>
                        ))}
                    </ChipGroup>
                    {wide ? (
                        <Plan groups={groups} staleDays={today.data.stale_days} showOwner={owner !== 'me'} step={step} onMore={open} />
                    ) : (
                        groups.map((group) => (
                            <section key={group.kind} aria-labelledby={`today-${group.kind}`} className="igr:space-y-3">
                                <h2 id={`today-${group.kind}`} className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2 igr:text-section igr:font-semibold igr:tracking-tight">
                                    {t(kindLabelKey(group.kind))}
                                    <span className="igr:text-support igr:font-normal igr:tracking-normal igr:text-muted-foreground igr:tabular-nums">{formatNumber(group.total, workspace.locale)}</span>
                                    {group.kind === 'stale' && group.total > 1 ? <span className="igr:text-caption igr:font-normal igr:tracking-normal igr:text-muted-foreground">{t('today.staleFirst')}</span> : null}
                                </h2>
                                {group.rows.map((item) => (
                                    <ItemCard key={item.key} item={item} autoSuggest={autoKeys.has(item.key)} staleDays={today.data.stale_days} showOwner={owner !== 'me'} onHandled={() => follow(() => firstOf(nextKey(rows, item.key)))} />
                                ))}
                                <MoreRows group={group} step={step} onMore={() => open(group)} />
                            </section>
                        ))
                    )}
                </div>
            )}
        </>
    );
}

/**
 * El plan del día en el escritorio ancho (0.61.0): a la izquierda la lista compacta en orden de urgencia y a la derecha
 * el ítem elegido con su mensaje y sus acciones. Al enviar, marcar hecho o posponer, el panel pasa solo al siguiente;
 * con «↑» y «↓» (o los botones) se recorre la lista sin el mouse.
 */
function Plan({ groups, staleDays, showOwner, step, onMore }: { groups: TodayGroup[]; staleDays: number; showOwner: boolean; step: number; onMore: (group: TodayGroup) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [selected, setSelected] = useState<string | null>(null);
    const flat = groups.flatMap((g) => g.rows);
    const total = groups.reduce((sum, g) => sum + g.total, 0);
    const current = pickKey(flat, selected);
    const item = flat.find((i) => i.key === current) ?? null;
    const around = neighbors(flat, current);
    const follow = useFollowFocus(current);

    // ↑ y ↓ recorren la lista (fuera de los campos de texto y sin un menú o un diálogo abierto, 0.84.0).
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.altKey || e.metaKey || e.ctrlKey || isTypingTarget(e.target) || overlayOpen()) return;
            const to = e.key === 'ArrowDown' || e.key === 'j' ? around.next : e.key === 'ArrowUp' || e.key === 'k' ? around.prev : null;
            if (to !== null) {
                e.preventDefault();
                setSelected(to);
                document.getElementById(`today-row-${to}`)?.scrollIntoView({ block: 'nearest' });
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [around.next, around.prev]);

    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(340px,420px)_minmax(0,1fr)]">
            <Card className="igr:overflow-hidden">
                <ul aria-label={t('today.planList')}>
                    {groups.map((group) => (
                        <li key={group.kind}>
                            <p className="igr:flex igr:items-center igr:gap-2 igr:border-b igr:bg-muted/40 igr:px-3.5 igr:py-2 igr:text-caption igr:font-semibold igr:text-muted-foreground">
                                {t(kindLabelKey(group.kind))}
                                <span className="igr:font-normal igr:tabular-nums">{formatNumber(group.total, workspace.locale)}</span>
                                {group.kind === 'stale' && group.total > 1 ? <span className="igr:ml-auto igr:font-normal">{t('today.staleFirst')}</span> : null}
                            </p>
                            <ul className="igr:divide-y">
                                {group.rows.map((row) => (
                                    <PlanRow key={row.key} item={row} active={row.key === current} onSelect={() => setSelected(row.key)} staleDays={staleDays} />
                                ))}
                            </ul>
                            <MoreRows group={group} step={step} onMore={() => onMore(group)} compact />
                        </li>
                    ))}
                </ul>
            </Card>
            <div className="igr:sticky igr:top-4 igr:min-w-0 igr:space-y-2">
                {item ? (
                    <>
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            <span className="igr:tabular-nums">{t('today.position', { position: formatNumber(placeOf(groups, current), workspace.locale), total: formatNumber(total, workspace.locale) })}</span>
                            <span className="igr:flex igr:items-center igr:gap-1">
                                <Button size="icon" variant="ghost" className="igr:size-8" disabled={around.prev === null} onClick={() => setSelected(around.prev)} aria-label={t('today.previous')} title={t('today.previous')}>
                                    <ChevronLeft />
                                </Button>
                                <Button size="icon" variant="ghost" className="igr:size-8" disabled={around.next === null} onClick={() => setSelected(around.next)} aria-label={t('today.next')} title={t('today.next')}>
                                    <ChevronRight />
                                </Button>
                            </span>
                        </div>
                        <ItemCard
                            key={item.key}
                            item={item}
                            autoSuggest
                            staleDays={staleDays}
                            showOwner={showOwner}
                            panel
                            onHandled={() => {
                                const next = nextKey(flat, item.key);
                                setSelected(next);
                                follow(() => firstOf(next));
                            }}
                        />
                    </>
                ) : null}
            </div>
        </div>
    );
}

/** «Ver más» de un motivo: dice cuántos quedan de verdad y los trae en su sitio. */
function MoreRows({ group, step, onMore, compact = false }: { group: TodayGroup; step: number; onMore: () => void; compact?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rest = group.total - group.rows.length;
    if (rest <= 0) return null;
    if (group.limit >= MOST && !group.loading) {
        return <p className="igr:px-3 igr:py-2 igr:text-center igr:text-caption igr:text-muted-foreground">{t('today.capped', { count: rest, formatted: formatNumber(rest, workspace.locale) })}</p>;
    }
    const count = Math.min(rest, step);
    const label = group.loading ? t('common.loading') : t(rest > step ? 'today.showMore' : 'today.showLast', { count, rest: formatNumber(rest, workspace.locale) });
    return compact ? (
        <button
            type="button"
            disabled={group.loading}
            className="igr:flex igr:w-full igr:items-center igr:justify-center igr:gap-1.5 igr:border-t igr:px-3 igr:py-2 igr:text-caption igr:font-medium igr:text-primary igr:outline-none igr:hover:bg-accent/60 igr:focus-visible:bg-accent/60"
            onClick={onMore}
        >
            <ChevronDown className="igr:size-3.5" aria-hidden />
            {label}
        </button>
    ) : (
        <Button variant="outline" className="igr:w-full" disabled={group.loading} onClick={onMore}>
            <ChevronDown />
            {label}
        </Button>
    );
}

function PlanRow({ item, active, onSelect, staleDays }: { item: TodayItem; active: boolean; onSelect: () => void; staleDays: number }) {
    const { t } = useTranslation();
    const name = item.contact?.name ?? item.lead?.name ?? t('today.noName');
    // En «Calientes sin contactar» todos lo son: el interés se dice solo en los otros motivos.
    const hot = item.kind !== 'first_contact' && (item.lead?.brief_temperature === 'hot' || item.lead?.temperature === 'hot');
    return (
        <li>
            <button
                id={`today-row-${item.key}`}
                type="button"
                onClick={onSelect}
                aria-current={active || undefined}
                className={cn(
                    'igr:flex igr:w-full igr:items-start igr:gap-3 igr:px-3.5 igr:py-2.5 igr:text-left igr:outline-none igr:transition-colors igr:hover:bg-accent/50 igr:focus-visible:bg-accent/60',
                    active && 'igr:bg-brand-soft/70 igr:shadow-[inset_3px_0_0_var(--primary)] igr:hover:bg-brand-soft/80',
                )}
            >
                <Avatar name={name} seed={item.contact?.id ?? item.key} size="sm" className="igr:mt-0.5" />
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:flex igr:items-center igr:gap-2">
                        <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{name}</span>
                        {hot ? <TemperatureTag value="hot">{t('leads.temperature.hot')}</TemperatureTag> : null}
                        {item.overdue ? (
                            <Badge variant="destructive" className="igr:shrink-0">
                                {t('today.overdue')}
                            </Badge>
                        ) : null}
                    </span>
                    <span className="igr:mt-0.5 igr:block igr:truncate igr:text-caption igr:text-muted-foreground igr:first-letter:uppercase">
                        <RowLine item={item} staleDays={staleDays} />
                    </span>
                </span>
            </button>
        </li>
    );
}

/** Lo que cambia de una fila a otra: desde cuándo, qué tarea y qué servicio. La frase completa va en su tarjeta (`Reason`). */
function RowLine({ item, staleDays }: { item: TodayItem; staleDays: number }): ReactNode {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    const service = item.lead?.service ?? null;
    const short = (iso: string | null) => (iso !== null && isToday(iso, workspace.timezone, now) ? timeOf(iso, workspace.locale, workspace.timezone) : whenShort(iso, workspace.locale, workspace.timezone, now));
    const parts: (string | null | undefined)[] = [];
    switch (item.kind) {
        case 'reply':
            parts.push(formatRelative(item.since, workspace.locale, now), service);
            break;
        case 'first_contact':
            if (item.since !== null) {
                parts.push(isToday(item.since, workspace.timezone, now) ? t('today.row.arrivedToday', { time: short(item.since) }) : t('today.row.arrived', { date: short(item.since) }));
            }
            parts.push(service);
            break;
        case 'task':
            parts.push(item.task?.title, short(item.due_at));
            break;
        case 'next_step':
            parts.push(item.lead?.next_step ?? t('today.reasons.noStep'), short(item.due_at));
            break;
        case 'stale':
            parts.push(t('today.row.stale', { count: item.days ?? staleDays, stage: item.lead?.stage_label ?? '' }), service);
            break;
        case 'confirm_booking':
        case 'no_show':
            if (item.appointment) parts.push(timeOf(item.appointment.starts_at, workspace.locale, workspace.timezone), item.appointment.service, item.appointment.staff);
            break;
    }
    return parts.filter(Boolean).join(' · ');
}

/** Lo primero que se puede tocar en la tarjeta de un pendiente: el nombre de la persona. */
const firstOf = (key: string | null): HTMLElement | null => (key === null ? null : document.querySelector<HTMLElement>(`[data-today="${key}"] :is(a, button)`));

function ItemCard({
    item,
    autoSuggest,
    staleDays,
    showOwner,
    panel = false,
    onHandled,
}: {
    item: TodayItem;
    autoSuggest: boolean;
    staleDays: number;
    showOwner: boolean;
    /** En el panel del plan del día: más aire y el nombre más grande. */
    panel?: boolean;
    /** Tras enviar, marcar hecho o posponer (el plan pasa al siguiente y, con el teclado, el foco también). */
    onHandled?: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [wanted, setWanted] = useState(autoSuggest);
    const suggestion = useSuggestion(workspace.id, item.key, wanted && item.lead !== null);
    const [draft, setDraft] = useState<string | null>(null);
    const [clientId] = useState(() => crypto.randomUUID());
    const send = useSendToday(workspace.id);
    const done = useDoneToday(workspace.id);
    const snooze = useSnoozeToday(workspace.id);
    const look = KIND[item.kind];
    const text = draft ?? suggestion.data?.text ?? '';
    const mode = suggestion.data?.reach.mode;
    const channel = suggestion.data?.reach.channel ?? null;
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const temperature = item.lead ? (item.lead.brief_temperature === 'hot' ? 'hot' : item.lead.temperature) : null;
    const messageId = `today-msg-${item.key}`;
    const name = item.contact?.name ?? item.lead?.name ?? null;
    const shownName = name ?? t('today.noName');
    const about = [item.lead?.service, item.lead?.city, showOwner ? (item.owner ? t('today.inCharge', { name: item.owner.name }) : t('today.unassigned')) : null].filter(Boolean).join(' · ');
    const tel = telLink(item.contact?.phone);
    // En el celular las tres van en una fila, sin ícono, al lado de «Más».
    const beside = 'igr:max-sm:flex-1 igr:max-sm:[&_svg]:hidden';

    return (
        <Card data-today={item.key} className={panel ? 'igr:p-5' : 'igr:p-3.5'}>
            <div className="igr:flex igr:items-start igr:gap-3">
                <IconTile icon={item.task?.kind === 'call' ? Phone : look.icon} tone={look.tone} className="igr:max-sm:hidden" />
                <div className={cn('igr:min-w-0 igr:flex-1', panel ? 'igr:space-y-4' : 'igr:space-y-2.5')}>
                    <div>
                        {panel ? <p className="igr:mb-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t(kindLabelKey(item.kind))}</p> : null}
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                            {item.lead ? (
                                <Link
                                    to={`/w/${workspace.id}/leads?lead=${item.lead.id}`}
                                    className={cn('igr:rounded-sm igr:font-semibold igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring/50', panel && 'igr:text-section igr:tracking-tight', TOUCH_LINE)}
                                >
                                    {shownName}
                                </Link>
                            ) : (
                                <span className={cn('igr:font-semibold', panel && 'igr:text-section igr:tracking-tight')}>{shownName}</span>
                            )}
                            {item.lead ? <Badge variant="outline">{item.lead.stage_label}</Badge> : null}
                            {temperature ? <TemperatureTag value={temperature}>{t(`leads.temperature.${temperature}`)}</TemperatureTag> : null}
                        </div>
                        {about !== '' ? <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{about}</p> : null}
                        <p className="igr:mt-1 igr:text-body">
                            <Reason item={item} staleDays={staleDays} />
                        </p>
                        <LastMessage message={item.last_message} />
                    </div>

                    {item.lead ? (
                        !wanted ? (
                            <Button size="sm" variant="outline" onClick={() => setWanted(true)}>
                                <Sparkles aria-hidden />
                                {t('today.suggest')}
                            </Button>
                        ) : suggestion.isPending ? (
                            <Skeleton className="igr:h-20 igr:rounded-lg" />
                        ) : (
                            <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/50 igr:p-2.5">
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                    <label htmlFor={messageId} className="igr:text-caption igr:font-medium igr:text-muted-foreground">
                                        {t('today.message')}
                                    </label>
                                    {draft !== null || suggestion.data?.source === 'ai' ? (
                                        <Badge variant={draft === null ? 'brand' : 'outline'}>
                                            {draft === null ? <Sparkles className="igr:size-3" aria-hidden /> : null}
                                            {t(draft !== null ? 'today.edited' : 'today.byAi')}
                                        </Badge>
                                    ) : null}
                                </div>
                                <Textarea
                                    id={messageId}
                                    rows={panel ? 4 : 2}
                                    maxLength={1000}
                                    value={text}
                                    onChange={(e) => setDraft(e.target.value)}
                                    className={cn('igr:max-h-48 igr:bg-card igr:[field-sizing:content]', panel ? 'igr:min-h-24' : 'igr:min-h-16')}
                                />
                                <p className={cn('igr:text-caption', mode === 'none' || blockedByError(suggestion) ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                                    {blockedByError(suggestion) ? errorMessage(suggestion.error, t) : t(`today.reach.${mode ?? 'none'}`, { channel: t(`today.channels.${channel ?? 'none'}`) })}
                                    {mode === 'none' && suggestion.data?.reach.reason ? ` ${t(`today.noReach.${suggestion.data.reach.reason}`, { defaultValue: '' })}` : ''}
                                </p>
                            </div>
                        )
                    ) : null}

                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        {item.lead && mode === 'none' && suggestion.data?.reach.reason === 'no_account' ? (
                            // Sin WhatsApp ni correo conectados no hay «Enviar» apagado: lleva a conectarlos.
                            <Button asChild size="sm">
                                <Link to={`/w/${workspace.id}/conexiones`}>
                                    <Plug aria-hidden />
                                    {t('today.connect')}
                                </Link>
                            </Button>
                        ) : item.lead ? (
                            <Button
                                size="sm"
                                className="igr:max-sm:w-full"
                                disabled={!canSend(text, mode) || send.isPending}
                                loading={send.isPending}
                                onClick={() =>
                                    send.mutate(
                                        { key: item.key, text, client_id: clientId },
                                        {
                                            onSuccess: (r) => {
                                                toast.success(t(r.status === 'duplicate' ? 'today.sentAlready' : 'today.sent', { channel: t(`today.channels.${r.channel ?? 'none'}`) }));
                                                onHandled?.();
                                            },
                                            onError: fail,
                                        },
                                    )
                                }
                            >
                                <Send aria-hidden />
                                {channel ? t('today.sendBy', { channel: t(`today.channels.${channel}`) }) : t('today.send')}
                            </Button>
                        ) : null}
                        {item.contact ? (
                            <Button asChild size="sm" variant={item.lead ? 'outline' : 'default'} className={beside}>
                                <Link to={chatLink(workspace.id, item.contact.id)}>
                                    <MessageCircle aria-hidden />
                                    {t('today.chat.open')}
                                </Link>
                            </Button>
                        ) : null}
                        {tel ? (
                            <Button asChild size="sm" variant="outline" className={beside}>
                                <a href={tel} aria-label={name ? t('today.chat.callTo', { name }) : undefined}>
                                    <Phone aria-hidden />
                                    {t('today.chat.call')}
                                </a>
                            </Button>
                        ) : null}
                        <Button
                            variant="outline"
                            size="sm"
                            className={beside}
                            disabled={done.isPending}
                            onClick={() =>
                                done.mutate(item.key, {
                                    onSuccess: () => {
                                        onHandled?.();
                                        const ready = () => toast.success(t('today.doneToast'));
                                        // De una tarea se pregunta cómo le fue (0.92.0); la ventana ya dice que quedó hecha.
                                        if (item.task === null) ready();
                                        else void askHowItWent(workspace.id, `task=${item.task.id}`, panel ? 'start' : 'end').then((asked) => !asked && ready());
                                    },
                                    onError: fail,
                                })
                            }
                        >
                            <Check aria-hidden />
                            {t('today.done')}
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button size="icon" variant="ghost" className="igr:size-8" aria-label={t('today.more', { name: shownName })}>
                                    <MoreHorizontal aria-hidden />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                {[1, 3, 7].map((days) => (
                                    <DropdownMenuItem
                                        key={days}
                                        onSelect={() =>
                                            snooze.mutate(
                                                { key: item.key, days },
                                                {
                                                    onSuccess: (r) => {
                                                        toast.success(t('today.snoozed', { date: formatDate(r.until, workspace.locale, workspace.timezone) }));
                                                        onHandled?.();
                                                    },
                                                    onError: fail,
                                                },
                                            )
                                        }
                                    >
                                        <AlarmClock aria-hidden />
                                        {t('today.snoozeDays', { count: days })}
                                    </DropdownMenuItem>
                                ))}
                                {item.lead ? (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem asChild>
                                            <Link to={`/w/${workspace.id}/leads?lead=${item.lead.id}`}>
                                                <ExternalLink aria-hidden />
                                                {t('today.openLead')}
                                            </Link>
                                        </DropdownMenuItem>
                                    </>
                                ) : null}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                </div>
            </div>
        </Card>
    );
}

function Reason({ item, staleDays }: { item: TodayItem; staleDays: number }): ReactNode {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    const when = (iso: string | null) => formatDateTime(iso, workspace.locale, workspace.timezone);
    switch (item.kind) {
        case 'reply':
            return t('today.reasons.reply', { when: formatRelative(item.since, workspace.locale, now) });
        case 'first_contact':
            return t('today.reasons.firstContact', { since: when(item.since) });
        case 'task':
            return (
                <>
                    <span className="igr:font-medium">{item.task?.title}</span> ·{' '}
                    {item.overdue ? <span className="igr:text-destructive">{t('today.reasons.overdue', { at: when(item.due_at) })}</span> : t('today.reasons.due', { at: when(item.due_at) })}
                    {item.task?.source === 'flow' ? <span className="igr:text-muted-foreground"> · {t('today.reasons.fromFlow')}</span> : null}
                </>
            );
        case 'next_step':
            return (
                <>
                    {t('today.reasons.nextStep', { step: item.lead?.next_step ?? t('today.reasons.noStep') })} ·{' '}
                    <span className={item.overdue ? 'igr:text-destructive' : undefined}>{when(item.due_at)}</span>
                </>
            );
        case 'stale':
            return t('today.reasons.stale', { count: item.days ?? staleDays, stage: item.lead?.stage_label ?? '' });
        case 'confirm_booking':
        case 'no_show': {
            const a = item.appointment;
            if (!a) return null;
            const time = timeOf(a.starts_at, workspace.locale, workspace.timezone);
            const key = item.kind === 'no_show' ? 'today.chat.reasons.noShow' : 'today.chat.reasons.confirmBooking';
            return (
                <>
                    {a.service ? t(key, { time, service: a.service }) : t(`${key}NoService`, { time })}
                    {a.staff ? <span className="igr:text-muted-foreground"> · {t('today.chat.reasons.with', { staff: a.staff })}</span> : null}
                </>
            );
        }
    }
}
