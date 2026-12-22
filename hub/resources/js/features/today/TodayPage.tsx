import { AlarmClock, CalendarCheck, CalendarClock, CalendarX, Check, ChevronDown, ChevronLeft, ChevronRight, ExternalLink, Flame, ListTodo, MessageCircle, MessageCircleReply, Phone, Plug, Send, Snail, Sparkles } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useSearchParams } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { Select, Textarea } from '@/components/ui/input';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useMedia, XL_QUERY } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useTeam } from '@/features/leads/api';
import { temperatureTone } from '@/features/leads/logic';
import { LastMessage } from './LastMessage';
import { PaceCard } from './PaceCard';
import { useDoneToday, useSendToday, useSnoozeToday, useSuggestion, useToday } from './api';
import { AUTO_SUGGEST, GROUP_PAGE, PLAN_PAGE, canSend, chatLink, groupByKind, hoursSince, kindLabelKey, neighbors, nextKey, pickKey, telLink, timeOf, totalItems } from './logic';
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
 * confirmar y quien no asistió ayer.
 *
 * En una tienda, `/hoy` lleva a «Hoy en tu tienda» (0.81.0); la lista de su embudo sigue en `?ver=embudo`, a donde
 * apuntan el embudo, el Inicio y el aviso de la mañana. Quien no ve toda la base se queda aquí: esa página no le sirve.
 */
export function TodayPage() {
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const storeToday = workspace.abilities.includes('viewAllContacts') && workspace.abilities.includes('useInbox');
    if (workspace.business_type === 'store' && storeToday && params.get('ver') !== 'embudo') {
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
    const [kind, setKind] = useState<TodayKind | 'all'>('all');
    const [shown, setShown] = useState<Partial<Record<TodayKind, number>>>({});
    const today = useToday(workspace.id, canUse ? owner : '');
    const team = useTeam(workspace.id);
    const total = totalItems(today.data?.counts);
    const wide = useMedia(XL_QUERY);
    const groups = useMemo(() => groupByKind(today.data?.items ?? []).filter((group) => kind === 'all' || group.kind === kind), [today.data?.items, kind]);

    if (!canUse) return <EmptyState icon={ListTodo} title={t('today.forbidden')} />;

    return (
        <>
            <PageHeader
                title={t('today.title')}
                description={t('today.description')}
                actions={
                    seeAll ? (
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-[13px]">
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
            {today.isError ? (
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
                    <div className="igr:space-y-2">
                        <p className="igr:text-body igr:font-medium">{t('today.summary', { count: total, formatted: formatNumber(total, workspace.locale) })}</p>
                        <ChipGroup label={t('today.filter')} scroll>
                            <Chip pressed={kind === 'all'} onClick={() => setKind('all')} count={formatNumber(total, workspace.locale)}>
                                {t('today.all')}
                            </Chip>
                            {TODAY_KINDS.filter((k) => (today.data.counts[k] ?? 0) > 0).map((k) => (
                                <Chip key={k} pressed={kind === k} icon={KIND[k].icon} onClick={() => setKind(k)} count={formatNumber(today.data.counts[k] ?? 0, workspace.locale)}>
                                    {t(kindLabelKey(k))}
                                </Chip>
                            ))}
                        </ChipGroup>
                    </div>
                    {wide ? (
                        <Plan
                            groups={groups}
                            counts={today.data.counts}
                            filtered={kind !== 'all'}
                            staleDays={today.data.stale_days}
                            showOwner={owner !== 'me'}
                        />
                    ) : (
                        groups.map((group) => {
                            const limit = shown[group.kind] ?? (kind === group.kind ? GROUP_PAGE * 2 : GROUP_PAGE);
                            const rest = group.items.length - limit;
                            return (
                                <section key={group.kind} aria-labelledby={`today-${group.kind}`} className="igr:space-y-3">
                                    <h2 id={`today-${group.kind}`} className="igr:flex igr:items-center igr:gap-2 igr:text-section igr:font-semibold igr:tracking-tight">
                                        {t(kindLabelKey(group.kind))}
                                        <span className="igr:text-support igr:font-normal igr:text-muted-foreground igr:tabular-nums">{formatNumber(today.data.counts[group.kind] ?? 0, workspace.locale)}</span>
                                    </h2>
                                    {group.items.slice(0, limit).map((item) => (
                                        <ItemCard
                                            key={item.key}
                                            item={item}
                                            autoSuggest={today.data.items.indexOf(item) < AUTO_SUGGEST}
                                            staleDays={today.data.stale_days}
                                            showOwner={owner !== 'me'}
                                        />
                                    ))}
                                    {rest > 0 ? (
                                        <Button variant="outline" className="igr:w-full" onClick={() => setShown({ ...shown, [group.kind]: limit + GROUP_PAGE * 2 })}>
                                            <ChevronDown />
                                            {t('today.showMore', { count: Math.min(rest, GROUP_PAGE * 2), rest })}
                                        </Button>
                                    ) : null}
                                </section>
                            );
                        })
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
function Plan({
    groups,
    counts,
    filtered,
    staleDays,
    showOwner,
}: {
    groups: { kind: TodayKind; items: TodayItem[] }[];
    counts: Partial<Record<TodayKind, number>>;
    filtered: boolean;
    staleDays: number;
    showOwner: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [selected, setSelected] = useState<string | null>(null);
    const [shown, setShown] = useState<Partial<Record<TodayKind, number>>>({});
    const visible = useMemo(
        () =>
            groups.map((g) => {
                const limit = shown[g.kind] ?? (filtered ? PLAN_PAGE * 3 : PLAN_PAGE);
                return { ...g, limit, rows: g.items.slice(0, limit) };
            }),
        [groups, shown, filtered],
    );
    const flat = useMemo(() => visible.flatMap((g) => g.rows), [visible]);
    const current = pickKey(flat, selected);
    const item = flat.find((i) => i.key === current) ?? null;
    const around = neighbors(flat, current);

    // ↑ y ↓ recorren la lista (fuera de los campos de texto).
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement | null;
            if (target && (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable)) return;
            if (e.altKey || e.metaKey || e.ctrlKey) return;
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
                    {visible.map((group) => (
                        <li key={group.kind}>
                            <p className="igr:flex igr:items-center igr:gap-2 igr:border-b igr:bg-muted/40 igr:px-3.5 igr:py-2 igr:text-caption igr:font-semibold igr:text-muted-foreground">
                                {t(kindLabelKey(group.kind))}
                                <span className="igr:font-normal igr:tabular-nums">{formatNumber(counts[group.kind] ?? 0, workspace.locale)}</span>
                            </p>
                            <ul className="igr:divide-y">
                                {group.rows.map((row) => (
                                    <PlanRow key={row.key} item={row} active={row.key === current} onSelect={() => setSelected(row.key)} staleDays={staleDays} />
                                ))}
                            </ul>
                            {group.items.length > group.limit ? (
                                <button
                                    type="button"
                                    className="igr:flex igr:w-full igr:items-center igr:justify-center igr:gap-1.5 igr:border-t igr:px-3 igr:py-2 igr:text-caption igr:font-medium igr:text-primary igr:outline-none igr:hover:bg-accent/60 igr:focus-visible:bg-accent/60"
                                    onClick={() => setShown({ ...shown, [group.kind]: group.limit + PLAN_PAGE * 2 })}
                                >
                                    <ChevronDown className="igr:size-3.5" aria-hidden />
                                    {t('today.showMore', { count: Math.min(group.items.length - group.limit, PLAN_PAGE * 2), rest: group.items.length - group.limit })}
                                </button>
                            ) : null}
                        </li>
                    ))}
                </ul>
            </Card>
            <div className="igr:sticky igr:top-4 igr:min-w-0 igr:space-y-2">
                {item ? (
                    <>
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            <span className="igr:tabular-nums">{t('today.position', { position: around.position, total: flat.length })}</span>
                            <span className="igr:flex igr:items-center igr:gap-1">
                                <Button size="icon" variant="ghost" className="igr:size-7" disabled={around.prev === null} onClick={() => setSelected(around.prev)} aria-label={t('today.previous')} title={t('today.previous')}>
                                    <ChevronLeft />
                                </Button>
                                <Button size="icon" variant="ghost" className="igr:size-7" disabled={around.next === null} onClick={() => setSelected(around.next)} aria-label={t('today.next')} title={t('today.next')}>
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
                            onHandled={() => setSelected(nextKey(flat, item.key))}
                        />
                    </>
                ) : null}
            </div>
        </div>
    );
}

function PlanRow({ item, active, onSelect, staleDays }: { item: TodayItem; active: boolean; onSelect: () => void; staleDays: number }) {
    const { t } = useTranslation();
    const look = KIND[item.kind];
    const name = item.contact?.name ?? item.lead?.name ?? t('today.noName');
    const temperature = item.lead ? (item.lead.brief_temperature === 'hot' ? 'hot' : item.lead.temperature) : null;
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
                    <span className="igr:flex igr:items-center igr:gap-1.5">
                        <span className="igr:truncate igr:text-support igr:font-medium">{name}</span>
                        {temperature === 'hot' ? <Flame className="igr:size-3.5 igr:shrink-0 igr:text-destructive" aria-label={t('leads.temperature.hot')} /> : null}
                        {item.overdue ? (
                            <Badge variant="destructive" className="igr:ml-auto igr:shrink-0">
                                {t('today.overdue')}
                            </Badge>
                        ) : null}
                    </span>
                    <span className="igr:mt-0.5 igr:line-clamp-1 igr:text-caption igr:text-muted-foreground">
                        <Reason item={item} staleDays={staleDays} />
                    </span>
                </span>
                <look.icon className="igr:mt-1 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            </button>
        </li>
    );
}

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
    /** Tras enviar, marcar hecho o posponer (el plan pasa al siguiente). */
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
    const tel = telLink(item.contact?.phone);

    return (
        <Card className={panel ? 'igr:p-5' : 'igr:p-3.5'}>
            <div className="igr:flex igr:items-start igr:gap-3">
                <IconTile icon={item.task?.kind === 'call' ? Phone : look.icon} tone={look.tone} className="igr:max-sm:hidden" />
                <div className={cn('igr:min-w-0 igr:flex-1', panel ? 'igr:space-y-4' : 'igr:space-y-2.5')}>
                    <div>
                        {panel ? <p className="igr:mb-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t(kindLabelKey(item.kind))}</p> : null}
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                            <span className={cn('igr:font-semibold', panel && 'igr:text-section igr:tracking-tight')}>{name ?? t('today.noName')}</span>
                            {item.lead ? <Badge variant="outline">{item.lead.stage_label}</Badge> : null}
                            {temperature ? <Badge variant={temperatureTone(temperature)}>{t(`leads.temperature.${temperature}`)}</Badge> : null}
                        </div>
                        {(item.lead && [item.lead.service, item.lead.city].some(Boolean)) || showOwner ? (
                            <p className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-support igr:text-muted-foreground">
                                {item.lead && [item.lead.service, item.lead.city].some(Boolean) ? <span>{[item.lead.service, item.lead.city].filter(Boolean).join(' · ')}</span> : null}
                                {showOwner ? (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                        {item.owner ? <Avatar name={item.owner.name} seed={item.owner.id} size="sm" className="igr:size-5 igr:text-[9px]" /> : null}
                                        {item.owner ? item.owner.name : t('today.unassigned')}
                                    </span>
                                ) : null}
                            </p>
                        ) : null}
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
                                    {suggestion.data ? (
                                        <Badge variant={suggestion.data.source === 'ai' && draft === null ? 'brand' : 'outline'}>
                                            {suggestion.data.source === 'ai' && draft === null ? <Sparkles className="igr:size-3" aria-hidden /> : null}
                                            {t(draft !== null ? 'today.edited' : suggestion.data.source === 'ai' ? 'today.byAi' : 'today.noAi')}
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
                                <p className={cn('igr:text-caption', mode === 'none' || suggestion.isError ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                                    {suggestion.isError ? errorMessage(suggestion.error, t) : t(`today.reach.${mode ?? 'none'}`, { channel: t(`today.channels.${channel ?? 'none'}`) })}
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
                            <Button asChild size="sm" variant={item.lead ? 'outline' : 'default'}>
                                <Link to={chatLink(workspace.id, item.contact.id)}>
                                    <MessageCircle aria-hidden />
                                    {t('today.chat.open')}
                                </Link>
                            </Button>
                        ) : null}
                        {tel ? (
                            <Button asChild size="sm" variant="outline">
                                <a href={tel} aria-label={name ? t('today.chat.callTo', { name }) : undefined}>
                                    <Phone aria-hidden />
                                    {t('today.chat.call')}
                                </a>
                            </Button>
                        ) : null}
                        <Button variant="outline" size="sm" disabled={done.isPending} onClick={() => done.mutate(item.key, {
                                    onSuccess: () => {
                                        toast.success(t('today.doneToast'));
                                        onHandled?.();
                                    },
                                    onError: fail,
                                })}>
                            <Check aria-hidden />
                            {t('today.done')}
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button size="sm" variant="ghost">
                                    <AlarmClock aria-hidden />
                                    {t('today.snooze')}
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start">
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
                                        {t('today.snoozeDays', { count: days })}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                        {item.lead ? (
                            <Button asChild size="sm" variant="ghost" className="igr:sm:ml-auto">
                                <Link to={`/w/${workspace.id}/leads?lead=${item.lead.id}`}>
                                    <ExternalLink aria-hidden />
                                    {t('today.openLead')}
                                </Link>
                            </Button>
                        ) : null}
                    </div>
                </div>
            </div>
        </Card>
    );
}

function Reason({ item, staleDays }: { item: TodayItem; staleDays: number }): ReactNode {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const when = (iso: string | null) => formatDateTime(iso, workspace.locale, workspace.timezone);
    switch (item.kind) {
        case 'reply': {
            const hours = hoursSince(item.since);
            return hours !== null && hours >= 1 ? t('today.reasons.replyHours', { count: hours }) : t('today.reasons.replyNow');
        }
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
