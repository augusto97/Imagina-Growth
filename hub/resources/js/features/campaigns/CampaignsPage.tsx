import { Archive, ArchiveRestore, ArrowRight, CalendarHeart, Copy, ExternalLink, LayoutTemplate, Mail, MessageCircle, MoreHorizontal, Pencil, Plus, Search, Send, Smartphone, Trash2, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { ApprovalMenuItems } from '@/features/approvals/ApprovalMenuItems';
import { ApprovalTag } from '@/features/approvals/ApprovalTag';
import { AskManyDialog } from '@/features/approvals/AskManyDialog';
import { useCommercialCalendar } from '@/features/calendar/api';
import { MomentTile } from '@/features/calendar/MomentTile';
import { errorMessage } from '@/features/contacts/errors';
import { CreateWithAiButton } from '@/features/copilot/CopilotDialog';
import { businessKind } from '@/features/flows/business';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatChange, formatDateTime, formatMoney, formatNumber, formatPercent, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type CampaignFilters, useCampaignActions, useCampaigns } from './api';
import { StatusBadge } from './labels';
import { audienceParts, deliveryRates, relativeChange, relevantDate, STATUS_GROUPS, statusGroup, type StatusGroup } from './list';
import { ListPager } from './ListPager';
import { MessageThumb, useExamples } from './MessageThumb';
import { hasMoney, repliesLine } from './money';
import type { CampaignChannel, CampaignList, CampaignListRow, CampaignSummary, MonthMeta } from './types';

/** El canal con el que empieza una campaña nueva: el primero conectado (WhatsApp, correo, SMS) o el correo. */
export function defaultChannel(active: readonly CampaignChannel[] | undefined): CampaignChannel {
    return (['whatsapp', 'email', 'sms'] as const).find((c) => active?.includes(c)) ?? 'email';
}

const CHANNEL_ICONS = { whatsapp: MessageCircle, email: Mail, sms: Smartphone } as const;

/**
 * Campañas (modulos.md M10, rediseño de la 0.61.0): arriba el mes con su comparación (lo vendido, lo enviado y quién
 * respondió frente al mismo tramo del mes anterior), las próximas fechas para vender con la campaña lista en un clic y
 * la lista con la miniatura del mensaje, a quién va, el estado, las tasas y lo que logró. «Nueva campaña» abre
 * `campanas/nueva`. `?vista=calendario` (de antes) lleva al calendario comercial.
 */
export function CampaignsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const [search] = useSearchParams();
    const [askMany, setAskMany] = useState(false);

    if (search.get('vista') === 'calendario') {
        return <Navigate to={`/w/${workspace.id}/campanas/calendario`} replace />;
    }

    return (
        <>
            <PageHeader
                title={t('campaigns.title')}
                description={t('campaigns.description')}
                actions={
                    <>
                        {canManage ? <CreateWithAiButton kind="campaign" /> : null}
                        {canManage ? (
                            <Button asChild>
                                <Link to={`/w/${workspace.id}/campanas/nueva`}>
                                    <Plus />
                                    {t('campaigns.new')}
                                </Link>
                            </Button>
                        ) : null}
                        <MoreMenu label={t('campaigns.more')}>
                            <DropdownMenuItem asChild>
                                <Link to={`/w/${workspace.id}/campanas/calendario`}>
                                    <CalendarHeart className="igr:size-4" />
                                    {t('campaigns.moments.short')}
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem asChild>
                                <Link to={`/w/${workspace.id}/plantillas`}>
                                    <LayoutTemplate className="igr:size-4" />
                                    {t('campaigns.listV2.templates')}
                                </Link>
                            </DropdownMenuItem>
                            {canManage ? <ApprovalMenuItems onMany={() => setAskMany(true)} /> : null}
                        </MoreMenu>
                    </>
                }
            />
            {askMany ? <AskManyDialog onClose={() => setAskMany(false)} /> : null}
            <CampaignOverview canManage={canManage} />
        </>
    );
}

/** Los filtros de la dirección (`?estado=`, `?canal=`, `?pagina=`) y la búsqueda; cambiar uno vuelve a la primera página. */
function useListFilters() {
    const [params, setParams] = useSearchParams();
    const [q, setQ] = useState('');
    const search = useDebounced(q);
    const status = params.get('estado') ?? '';
    const canal = params.get('canal');
    const set = (patch: Record<string, string | null>) =>
        setParams(
            (p) => {
                const next = new URLSearchParams(p);
                next.delete('pagina');
                for (const [key, value] of Object.entries(patch)) {
                    if (value === null || value === 'all' || value === '1') next.delete(key);
                    else next.set(key, value);
                }
                return next;
            },
            { replace: true },
        );
    const filters: CampaignFilters = {
        group: (STATUS_GROUPS as readonly string[]).includes(status) ? (status as StatusGroup) : 'all',
        channel: canal === 'whatsapp' || canal === 'email' || canal === 'sms' ? canal : 'all',
        q: search,
        page: Math.max(1, Math.trunc(Number(params.get('pagina'))) || 1),
    };
    return {
        filters,
        q,
        set,
        search: (value: string) => {
            setQ(value);
            set({});
        },
        clear: () => {
            setQ('');
            setParams({}, { replace: true });
        },
    };
}

function CampaignOverview({ canManage }: { canManage: boolean }) {
    const { workspace } = useWorkspace();
    const list = useListFilters();
    const campaigns = useCampaigns(workspace.id, list.filters);
    // Sin tienda no se habla de ventas ni pedidos (hub/CLAUDE.md §14): solo de respuestas.
    const store = businessKind(workspace) !== 'services';

    if (blockedByError(campaigns)) {
        return <ErrorState error={campaigns.error} onRetry={() => void campaigns.refetch()} />;
    }
    if (campaigns.isPending) {
        return (
            <div className="igr:space-y-6" aria-busy>
                <Skeleton className="igr:h-24 igr:rounded-lg" />
                <div className="igr:grid igr:gap-3 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                    {Array.from({ length: 3 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-[74px] igr:rounded-xl" />
                    ))}
                </div>
                <Card className="igr:space-y-3 igr:p-4">
                    <Skeleton className="igr:h-8 igr:w-80" />
                    {Array.from({ length: 4 }, (_, i) => (
                        <div key={i} className="igr:flex igr:items-center igr:gap-3">
                            <Skeleton className="igr:h-16 igr:w-[92px] igr:rounded-lg" />
                            <div className="igr:flex-1 igr:space-y-2">
                                <Skeleton className="igr:h-4 igr:w-56" />
                                <Skeleton className="igr:h-3 igr:w-80" />
                            </div>
                            <Skeleton className="igr:hidden igr:h-4 igr:w-40 igr:md:block" />
                        </div>
                    ))}
                </Card>
            </div>
        );
    }
    const { data, meta } = campaigns.data;
    // Ningún canal: no hay ni una campaña (con filtros, la lista puede venir vacía).
    if (meta.channels.length === 0) {
        return <StartHere canManage={canManage} store={store} />;
    }
    return (
        <div className="igr:space-y-6">
            <StaleLine query={campaigns} />
            <MonthSummary meta={meta} store={store} />
            <UpcomingMoments />
            <CampaignTable rows={data} meta={meta} store={store} list={list} />
        </div>
    );
}

/** «+12 % vs. el mismo tramo del mes anterior», o null si no hay con qué comparar (sin dato anterior no se compara con nada). */
function changeLine(current: number, previous: number | null | undefined, locale: string, compare: string): string | null {
    const change = relativeChange(current, previous);
    return change === null || !previous ? null : `${formatChange(change, locale)} ${compare}`;
}

/**
 * El total del mes arriba de la lista (M6): lo que vendieron las campañas (el mismo número de Resultados), los mensajes enviados y
 * quiénes respondieron en su chat, con lo que se vendió después ahí, cada cifra frente al mismo tramo del mes anterior. Con todo en
 * cero no sale (0.84.0, guía v5: lo que no dice nada no aparece); lo que está en curso y los borradores ya los cuentan los filtros.
 */
export function MonthSummary({ meta, store }: { meta: MonthMeta; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const m = meta.month;
    const prev = meta.previous;
    const compare = t('campaigns.listV2.vsLastMonth');
    const inChat = store && m.chat_sales.orders > 0;
    if (Number(m.revenue) === 0 && m.orders === 0 && m.replied === 0 && (meta.sent?.month ?? 0) === 0) {
        return null;
    }
    return (
        <FigureStrip label={t('campaigns.listV2.month')}>
            {store ? (
                <FigureItem
                    size="lg"
                    label={t('campaigns.money.sold')}
                    value={formatMoney(m.revenue, meta.currency, locale)}
                    help={t('campaigns.money.soldHelp')}
                    hint={[t('campaigns.money.soldHint', { count: m.orders, n: formatNumber(m.orders, locale) }), changeLine(Number(m.revenue), Number(prev?.revenue ?? 0), locale, compare)].filter(Boolean).join(' · ')}
                />
            ) : null}
            {meta.sent ? (
                <FigureItem size="lg" label={t('campaigns.listV2.sentMonth')} value={formatNumber(meta.sent.month, locale)} help={t('campaigns.listV2.sentMonthHelp')} hint={prev === null ? null : changeLine(meta.sent.month, meta.sent.previous, locale, compare)} />
            ) : null}
            <FigureItem
                size="lg"
                label={t('campaigns.money.repliedTitle')}
                value={formatNumber(m.replied, locale)}
                help={t('campaigns.money.repliedHelp', { days: meta.window_days })}
                hint={
                    inChat
                        ? `${t('campaigns.money.chatSales', { count: m.chat_sales.orders, n: formatNumber(m.chat_sales.orders, locale) })}: ${formatMoney(m.chat_sales.revenue, meta.currency, locale)}`
                        : changeLine(m.replied, prev?.replied, locale, compare)
                }
            />
        </FigureStrip>
    );
}

/** Las próximas fechas del calendario comercial, cada una con la campaña lista para crear en un clic. */
function UpcomingMoments() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const calendar = useCommercialCalendar(workspace.id, 120);
    if (blockedByError(calendar) || (calendar.data && calendar.data.data.length === 0)) {
        return null;
    }
    return (
        <section aria-labelledby="upcoming-moments" className="igr:space-y-2.5">
            <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-2">
                <h2 id="upcoming-moments" className="igr:text-support igr:font-semibold igr:text-foreground">
                    {t('campaigns.moments.upcoming')}
                    <span className="igr:ml-2 igr:font-normal igr:text-muted-foreground">{t('campaigns.listV2.upcomingHelp')}</span>
                </h2>
                <Link to={`/w/${workspace.id}/campanas/calendario`} className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-sm igr:text-support igr:font-medium igr:text-primary igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
                    {t('campaigns.moments.seeAll')}
                    <ArrowRight className="igr:size-3.5" aria-hidden />
                </Link>
            </div>
            {/* En el celular, solo la próxima: las demás están en el calendario y dejaban la lista de campañas dos pantallas abajo. */}
            <div className="igr:grid igr:gap-3 igr:max-md:[&>:nth-child(n+2)]:hidden igr:md:grid-cols-2 igr:xl:grid-cols-3">
                {calendar.isPending
                    ? Array.from({ length: 3 }, (_, i) => <Skeleton key={i} className="igr:h-[74px] igr:rounded-xl" />)
                    : calendar.data.data.slice(0, 3).map((m) => <MomentTile key={`${m.key}-${m.year}`} moment={m} />)}
            </div>
        </section>
    );
}

function CampaignTable({ rows, meta, store, list }: { rows: CampaignListRow[]; meta: CampaignList['meta']; store: boolean; list: ReturnType<typeof useListFilters> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { group, channel } = list.filters;
    const { counts, channels, currency } = meta;
    const examples = useExamples();

    return (
        <section aria-labelledby="campaign-list">
            <h2 id="campaign-list" className="igr:sr-only">
                {t('campaigns.list.title')}
            </h2>
            <Card className="igr:overflow-hidden">
                <div className="igr:flex igr:flex-col igr:gap-3 igr:border-b igr:p-3 igr:lg:flex-row igr:lg:items-center">
                    <ChipGroup label={t('campaigns.listV2.statusFilter')} scroll className="igr:min-w-0 igr:flex-1">
                        {STATUS_GROUPS.filter((g) => g === 'all' || counts[g] > 0 || g === group).map((g) => (
                            <Chip key={g} pressed={group === g} count={formatNumber(counts[g], workspace.locale)} onClick={() => list.set({ estado: g })}>
                                {t(`campaigns.listV2.group.${g}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:lg:flex-nowrap">
                        {channels.length > 1 ? (
                            <SegmentedControl
                                label={t('campaigns.listV2.channelFilter')}
                                size="sm"
                                value={channel}
                                onChange={(v) => list.set({ canal: v })}
                                options={[
                                    { value: 'all', label: t('campaigns.listV2.allChannels') },
                                    ...channels.map((c) => ({ value: c, label: t(`campaigns.channel.${c}`), icon: CHANNEL_ICONS[c] })),
                                ]}
                            />
                        ) : null}
                        <div className="igr:relative igr:w-full igr:lg:w-60">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input value={list.q} onChange={(e) => list.search(e.target.value)} placeholder={t('campaigns.listV2.search')} aria-label={t('campaigns.listV2.searchLabel')} title={t('campaigns.listV2.searchLabel')} className="igr:h-8 igr:pl-8" />
                        </div>
                    </div>
                </div>
                {rows.length === 0 ? (
                    <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:px-6 igr:py-12 igr:text-center">
                        <p className="igr:font-medium">{t('campaigns.listV2.noMatch')}</p>
                        <Button variant="outline" size="sm" onClick={list.clear}>
                            {t('campaigns.listV2.clearFilters')}
                        </Button>
                    </div>
                ) : (
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('campaigns.list.name')}</TH>
                                <TH className="igr:hidden igr:text-right igr:md:table-cell">{t('campaigns.listV2.sent')}</TH>
                                <TH className="igr:hidden igr:xl:table-cell">{t('campaigns.listV2.engaged')}</TH>
                                <TH className="igr:hidden igr:min-[1400px]:table-cell">{t('campaigns.listV2.clicks')}</TH>
                                <TH className="igr:hidden igr:md:table-cell">{t('campaigns.money.column')}</TH>
                                <TH className="igr:w-10">
                                    <span className="igr:sr-only">{t('campaigns.list.actions')}</span>
                                </TH>
                            </TR>
                        </THead>
                        <TBody>
                            {rows.map((c) => (
                                <CampaignRow key={c.id} campaign={c} currency={currency} store={store} examples={examples} />
                            ))}
                        </TBody>
                    </Table>
                )}
            </Card>
            {rows.length > 0 ? (
                <div className="igr:mt-3">
                    <ListPager meta={meta} onPage={(page) => list.set({ pagina: String(page) })} />
                </div>
            ) : null}
        </section>
    );
}

/** Lo que logró una campaña (M6): cuánto vendió y «respondieron 84 → 12 ventas en el chat». */
export function MoneyCell({ campaign: c, currency, store }: { campaign: CampaignSummary; currency: string; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const m = c.money;
    if (!m) {
        return <span className="igr:text-muted-foreground">—</span>;
    }
    if (!hasMoney(m)) {
        return <span className="igr:text-muted-foreground">{t('campaigns.money.nothingYet')}</span>;
    }
    const replies = repliesLine(t, 'campaigns.money', store ? m : { ...m, chat_sales: { revenue: '0', orders: 0 } }, workspace.locale);
    return (
        <div className="igr:min-w-36">
            {store && Number(m.revenue) > 0 ? (
                <p className="igr:font-medium igr:tabular-nums">{t('campaigns.money.revenue', { amount: formatMoney(m.revenue, currency, workspace.locale) })}</p>
            ) : null}
            {replies !== null ? <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{replies}</p> : null}
        </div>
    );
}

/** Una tasa con su barra fina (la cifra siempre en texto; la barra solo acompaña). */
function RateCell({ value, sub }: { value: number | null; sub?: string | null }) {
    const { workspace } = useWorkspace();
    if (value === null) return <span className="igr:text-muted-foreground">—</span>;
    return (
        <div className="igr:w-24">
            <p className="igr:text-support igr:font-medium igr:tabular-nums">{formatPercent(value, workspace.locale)}</p>
            <div className="igr:mt-1 igr:h-1 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                <div className="igr:h-full igr:rounded-full igr:bg-primary/70" style={{ width: `${String(Math.max(2, Math.round(value * 100)))}%` }} />
            </div>
            {sub ? <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{sub}</p> : null}
        </div>
    );
}

function AudienceLine({ campaign: c }: { campaign: CampaignListRow }) {
    const { t } = useTranslation();
    const parts = audienceParts(c.audience);
    const text =
        parts.kind === 'all'
            ? t('campaigns.listV2.audienceAll')
            : parts.kind === 'segments'
              ? parts.more > 0
                  ? t('campaigns.listV2.audienceMore', { names: parts.names.join(', '), count: parts.more })
                  : parts.names.join(', ')
              : t('campaigns.listV2.audienceNone');
    return (
        <span className={cn('igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1', parts.kind === 'none' && 'igr:italic')}>
            <Users className="igr:size-3 igr:shrink-0" aria-hidden />
            <span className="igr:truncate">{text}</span>
        </span>
    );
}

function WhenLine({ campaign: c }: { campaign: CampaignListRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const d = relevantDate(c);
    if (!d) return null;
    const at = d.kind === 'edited' ? formatRelative(d.at, workspace.locale) : formatDateTime(d.at, workspace.locale, workspace.timezone);
    return <span className="igr:whitespace-nowrap">{t(`campaigns.listV2.when.${d.kind}`, { at })}</span>;
}

function CampaignRow({ campaign: c, currency, store, examples }: { campaign: CampaignListRow; currency: string; store: boolean; examples: Record<string, string> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canManage = useCan('manageMarketing');
    const actions = useCampaignActions(workspace.id, c.id);
    const [deleting, setDeleting] = useState(false);
    const base = `/w/${workspace.id}/campanas`;
    const editable = c.status === 'draft' || c.status === 'awaiting_meta';
    const to = editable ? `${base}/${c.id}/editar` : `${base}/${c.id}`;
    const rates = deliveryRates(c.delivery, c.channel);
    const Icon = CHANNEL_ICONS[c.channel];
    const sent = c.delivery?.sent ?? c.sent ?? null;
    // Mientras se envía: «Van 200 de 5.000» (0.75.0).
    const progress =
        c.progress && c.progress.total > 0 ? t('campaigns.progress.short', { sent: formatNumber(c.progress.sent, workspace.locale), total: formatNumber(c.progress.total, workspace.locale) }) : null;
    const duplicate = () =>
        actions.duplicate.mutate(undefined, {
            onSuccess: (copy) => void navigate(`${base}/${copy.id}/editar`),
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    const deletable = c.can_delete ?? c.status === 'draft';
    const archive = (archived: boolean) =>
        actions.archive.mutate(archived, {
            onSuccess: () => {
                if (archived) toast.undo(t('campaigns.listV2.archivedToast', { name: c.name }), t('campaigns.listV2.undo'), () => archive(false), t('campaigns.listV2.archivedHelp'));
                else toast.success(t('campaigns.listV2.restoredToast', { name: c.name }));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });

    return (
        <TR className="igr:group igr:cursor-pointer igr:hover:bg-muted/40" onClick={() => void navigate(to)}>
            {/* La columna del nombre se queda con lo que dejan las cifras: así la tabla cabe sin deslizar desde 1280 px (0.84.0). */}
            <TD className="igr:w-full igr:max-w-0 igr:py-3">
                <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                    <MessageThumb channel={c.channel} message={c.message} examples={examples} className="igr:max-sm:hidden" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <Link to={to} className="igr:block igr:truncate igr:font-medium igr:text-foreground igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:rounded-sm" onClick={(e) => e.stopPropagation()}>
                            {c.name}
                        </Link>
                        <div className="igr:mt-0.5 igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-0.5 igr:text-caption igr:text-muted-foreground">
                            <span className="igr:inline-flex igr:items-center igr:gap-1">
                                <Icon className="igr:size-3" aria-hidden />
                                {t(`campaigns.channel.${c.channel}`)}
                            </span>
                            <AudienceLine campaign={c} />
                            {c.is_ab ? <Badge variant="outline">{c.winner_variant && (c.ab_outcome ?? 'winner') === 'winner' ? t('campaigns.list.abWinner', { variant: c.winner_variant }) : c.ab_outcome === 'tie' ? t('campaigns.list.abTie') : t('campaigns.list.ab')}</Badge> : null}
                        </div>
                        <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                            <StatusBadge status={c.status} progress={c.progress} />
                            <ApprovalTag campaign={c} />
                            <WhenLine campaign={c} />
                            {c.progress?.reason === 'chats' ? <span className="igr:text-warning">{t('campaignPace.list.chats')}</span> : null}
                            {progress ? (
                                <span className="igr:md:hidden">{progress}</span>
                            ) : sent !== null && sent > 0 ? (
                                <span className="igr:md:hidden">{t('campaigns.listV2.sentShort', { n: formatNumber(sent, workspace.locale) })}</span>
                            ) : null}
                        </div>
                    </div>
                </div>
            </TD>
            <TD className="igr:hidden igr:text-right igr:whitespace-nowrap igr:md:table-cell">
                {sent !== null && statusGroup(c.status) !== 'draft' ? (
                    <div>
                        <p className="igr:font-medium igr:tabular-nums">{progress ?? formatNumber(sent, workspace.locale)}</p>
                        {rates.delivered !== null ? <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('campaigns.listV2.delivered', { pct: formatPercent(rates.delivered, workspace.locale) })}</p> : null}
                    </div>
                ) : c.recipients_estimate !== null ? (
                    <span className="igr:text-muted-foreground igr:tabular-nums" title={t('campaigns.list.estimate')}>
                        ≈ {formatNumber(c.recipients_estimate, workspace.locale)}
                    </span>
                ) : (
                    <span className="igr:text-muted-foreground">—</span>
                )}
            </TD>
            <TD className="igr:hidden igr:xl:table-cell">
                <RateCell value={rates.engaged} sub={rates.engagedKind ? t(`campaigns.listV2.engagedKind.${rates.engagedKind}`) : null} />
            </TD>
            <TD className="igr:hidden igr:min-[1400px]:table-cell">
                <RateCell value={rates.clicked} />
            </TD>
            <TD className="igr:hidden igr:md:table-cell">
                <MoneyCell campaign={c} currency={currency} store={store} />
            </TD>
            <TD onClick={(e) => e.stopPropagation()}>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="ghost" size="icon" aria-label={t('campaigns.listV2.rowMenu', { name: c.name })} className="igr:opacity-70 igr:group-hover:opacity-100">
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem asChild>
                            <Link to={`${base}/${c.id}`}>
                                <ExternalLink className="igr:size-4" />
                                {t('campaigns.listV2.openReport')}
                            </Link>
                        </DropdownMenuItem>
                        {canManage && editable ? (
                            <DropdownMenuItem asChild>
                                <Link to={`${base}/${c.id}/editar`}>
                                    <Pencil className="igr:size-4" />
                                    {t('campaigns.listV2.edit')}
                                </Link>
                            </DropdownMenuItem>
                        ) : null}
                        {canManage ? (
                            <DropdownMenuItem onSelect={duplicate} aria-label={t('campaigns.actions.duplicateNamed', { name: c.name })}>
                                <Copy className="igr:size-4" />
                                {t('campaigns.actions.duplicate')}
                            </DropdownMenuItem>
                        ) : null}
                        {canManage && (c.archived || c.can_archive) ? (
                            <DropdownMenuItem onSelect={() => archive(!c.archived)}>
                                {c.archived ? <ArchiveRestore className="igr:size-4" /> : <Archive className="igr:size-4" />}
                                {t(c.archived ? 'campaigns.listV2.restore' : 'campaigns.listV2.archive')}
                            </DropdownMenuItem>
                        ) : null}
                        {canManage && deletable ? (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onSelect={() => setDeleting(true)} className="igr:text-destructive">
                                    <Trash2 className="igr:size-4" />
                                    {t(c.status === 'draft' ? 'campaigns.listV2.delete' : 'campaigns.listV2.deleteCampaign')}
                                </DropdownMenuItem>
                            </>
                        ) : null}
                    </DropdownMenuContent>
                </DropdownMenu>
                <ConfirmDialog
                    open={deleting}
                    onOpenChange={setDeleting}
                    title={t('campaigns.listV2.deleteTitle', { name: c.name })}
                    description={t(c.status === 'draft' ? 'campaigns.listV2.deleteHelp' : 'campaigns.listV2.deleteCancelledHelp')}
                    confirmLabel={t(c.status === 'draft' ? 'campaigns.listV2.delete' : 'campaigns.listV2.deleteCampaign')}
                    tone="danger"
                    loading={actions.remove.isPending}
                    onConfirm={() =>
                        actions.remove.mutate(undefined, {
                            onSuccess: () => {
                                toast.success(t(c.status === 'draft' ? 'campaigns.listV2.deleted' : 'campaigns.listV2.deletedCampaign'));
                                setDeleting(false);
                            },
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                />
            </TD>
        </TR>
    );
}

/**
 * Sin campañas (0.61.0): en lugar de una ilustración, por dónde empezar con cosas concretas (la próxima fecha para
 * vender con la campaña lista, una plantilla de la galería o en blanco; con la IA se crea arriba, en el encabezado) y cómo se
 * verá la lista con un ejemplo.
 */
function StartHere({ canManage, store }: { canManage: boolean; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const calendar = useCommercialCalendar(workspace.id, 120);
    const next = calendar.data?.data.slice(0, 2) ?? [];

    return (
        <div className="igr:space-y-6">
            <Card className="igr:overflow-hidden">
                <div className="igr:grid igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
                    <div className="igr:border-b igr:p-6 igr:lg:border-r igr:lg:border-b-0">
                        <IconTile icon={Send} tone="brand" size="lg" />
                        <h2 className="igr:mt-4 igr:text-section igr:font-semibold igr:tracking-tight">{t('campaigns.empty.title')}</h2>
                        <p className="igr:mt-1.5 igr:max-w-md igr:text-support igr:text-muted-foreground">{t('campaigns.empty.description')}</p>
                        <ol className="igr:mt-5 igr:space-y-2.5">
                            {(['step1', 'step2', 'step3'] as const).map((s, i) => (
                                <li key={s} className="igr:flex igr:gap-2.5 igr:text-support">
                                    <span className="igr:grid igr:size-5 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-caption igr:font-semibold igr:tabular-nums">{i + 1}</span>
                                    <span className="igr:text-muted-foreground">{t(`campaigns.empty.${s}`)}</span>
                                </li>
                            ))}
                        </ol>
                    </div>
                    <div className="igr:space-y-3 igr:bg-muted/20 igr:p-6">
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('campaigns.listV2.startFrom')}</p>
                        {calendar.isPending ? <Skeleton className="igr:h-[74px] igr:rounded-xl" /> : next.map((m) => <MomentTile key={`${m.key}-${m.year}`} moment={m} showChannel />)}
                        {canManage ? (
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                                <StartOption to={`/w/${workspace.id}/plantillas?tab=galeria`} icon={LayoutTemplate} title={t('campaigns.listV2.fromGallery')} help={t('campaigns.listV2.fromGalleryHelp')} />
                                <StartOption to={`/w/${workspace.id}/campanas/nueva`} icon={Plus} title={t('campaigns.listV2.blank')} help={t('campaigns.listV2.blankHelp')} />
                            </div>
                        ) : null}
                    </div>
                </div>
            </Card>
            <ExampleRow store={store} />
        </div>
    );
}

function StartOption({ to, icon: Icon, title, help }: { to: string; icon: typeof Plus; title: string; help: string }) {
    return (
        <Link
            to={to}
            className="igr:group igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:transition-colors igr:hover:border-primary/30 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
        >
            <IconTile icon={Icon} tone="slate" size="sm" />
            <span className="igr:min-w-0">
                <span className="igr:block igr:font-medium igr:text-foreground igr:group-hover:underline">{title}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">{help}</span>
            </span>
        </Link>
    );
}

/** Así se verá una campaña enviada en la lista (con cifras de ejemplo, marcada como «Ejemplo»). */
function ExampleRow({ store }: { store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <section aria-label={t('campaigns.listV2.exampleLabel')} className="igr:space-y-2">
            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('campaigns.listV2.exampleTitle')}</p>
            {/* Se nota que es un ejemplo por su fondo y su etiqueta, no por letras desvaídas que cuestan leer (0.84.0). */}
            <Card className="igr:pointer-events-none igr:flex igr:flex-wrap igr:items-center igr:gap-4 igr:bg-muted/60 igr:p-3 igr:shadow-none igr:select-none">
                <MessageThumb channel="whatsapp" message={{ channel: 'whatsapp', name: '', subject: null, preview: t('campaigns.listV2.exampleText') }} examples={{}} />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:flex igr:items-center igr:gap-2 igr:font-medium">
                        {t('campaigns.listV2.exampleName')}
                        <Badge variant="outline">{t('campaigns.listV2.example')}</Badge>
                    </p>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('campaigns.listV2.exampleMeta')}</p>
                </div>
                <div className="igr:flex igr:w-full igr:justify-between igr:gap-4 igr:border-t igr:pt-3 igr:text-support igr:tabular-nums igr:md:w-auto igr:md:justify-start igr:md:gap-8 igr:md:border-0 igr:md:pt-0">
                    <span>
                        <span className="igr:block igr:font-medium">{formatNumber(1240, workspace.locale)}</span>
                        <span className="igr:text-caption igr:text-muted-foreground">{t('campaigns.listV2.sent')}</span>
                    </span>
                    <span>
                        <span className="igr:block igr:font-medium">{formatPercent(0.62, workspace.locale)}</span>
                        <span className="igr:text-caption igr:text-muted-foreground">{t('campaigns.listV2.engagedKind.read')}</span>
                    </span>
                    <span>
                        <span className="igr:block igr:font-medium">{store ? formatMoney(3850000, workspace.currency, workspace.locale) : formatNumber(86, workspace.locale)}</span>
                        <span className="igr:text-caption igr:text-muted-foreground">{store ? t('campaigns.listV2.exampleSold') : t('campaigns.listV2.exampleReplied')}</span>
                    </span>
                </div>
            </Card>
        </section>
    );
}
