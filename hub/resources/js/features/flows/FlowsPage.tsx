import {
    ArrowRight,
    ArchiveRestore,
    BellRing,
    CircleCheck,
    Copy,
    FlaskConical,
    Library,
    Mail,
    MessageCircle,
    MessageSquareReply,
    MessageSquareText,
    Pause,
    Play,
    Plus,
    Rocket,
    Search,
    SearchX,
    Sparkles,
    SquarePen,
    Workflow,
} from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { HelpTip } from '@/components/ui/help-tip';
import { IconTile } from '@/components/ui/icon-tile';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Sparkline } from '@/components/ui/stat-card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatChange, formatMoney, formatNumber } from '@/lib/format';
import { sellsByChat } from '@/lib/webs';
import { toast } from '@/stores/toast';
import { CreateWithAiButton } from '@/features/copilot/CopilotDialog';
import { useArchivedFlows, useCreateFlow, useDuplicateFlow, useFlowLibrary, useFlowOptions, useFlows, useFlowStatus, useUpdateFlow } from './api';
import { useActivateFlow } from './EntryDialog';
import { calmText, CONDITION_LOOK, HealthBadge, HealthNote, troubleOf } from './Health';
import { actsQuietly, timesText, worksInside } from './runWords';
import { PHONE_QUERY } from './builder/prefs';
import { businessKind } from './business';
import { triggerText } from './catalog';
import { LibraryCard, LibraryGallery, sortLibrary } from './LibraryGallery';
import { libraryFits } from './libraryFits';
import { LibraryPreviewSheet } from './LibraryPreviewSheet';
import { byAttention, changeVs, conditionOf, filterFlows, hasTrend, isStatusFilter, lastDays, STATUS_FILTERS, type StatusFilter, statusCounts } from './listView';
import { SuggestionBoard } from './Suggestion';
import type { FlowListMeta, FlowSummary } from './types';
import { WaitingForMetaBadge } from './WaitingForMeta';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { SectionStrategies } from '@/features/strategies/SectionStrategies';
import { repliesLine } from '@/features/campaigns/money';
import { blockedByError } from '@/lib/staleQuery';

/** El evento de la meta → la palabra de lo que se logró («compraron», «agendaron»…). */
const GOAL_WORDS = ['order_paid', 'appointment_booked', 'appointment_confirmed', 'lead_stage_changed', 'lead_won', 'points_redeemed', 'referral_shared'];

export function goalWord(event: string | null | undefined): string {
    const key = (event ?? '').replace(/\./g, '_');
    return GOAL_WORDS.includes(key) ? key : 'default';
}

/**
 * Mensajes → Automatizaciones (modulos.md M09): lo que hace cada una en una frase, su estado, lo que logró este mes (en
 * pesos en una tienda, metas en un negocio de servicios) y su grupo de control. «Nueva automatización» abre la
 * biblioteca (`?tab=biblioteca`) como galería por objetivo y tipo de negocio, con «desde cero».
 *
 * Desde la 0.34.0 (revisión de módulos M8): debajo de la lista, tres automatizaciones sugeridas con lo que está en juego
 * y «Prender» (`SectionStrategies` de la sección `automations`); en cada fila, el recorrido del mes en personas
 * («entraron → recibieron → compraron») y «Medir con grupo de control» en un clic para las que no lo tienen.
 *
 * Desde la 0.61.0: las cifras del mes se comparan con el mismo tramo del mes anterior, «Entraron» trae la minigráfica
 * de 30 días, la lista se filtra por estado y se busca, cada fila dice sus canales, sus pasos y sus últimos 30 días, y
 * se pausa o se vuelve a activar desde «Más». Sin ninguna, las tres recomendadas de la biblioteca con su miniatura.
 *
 * Desde la 0.89.0 cada una dice cómo está en palabras (`Health.tsx`): arriba cuántas hay de cada estado, que es también el
 * filtro (`?estado=`), y en la lista primero las que necesitan atención, con la causa y el botón que lleva a donde se arregla.
 */
export function FlowsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    // «Ver la automatización» de un informe o de un aviso abre esa de la biblioteca (`?biblioteca=CLAVE`, 0.84.0).
    const preview = params.get('biblioteca');
    const tab = params.get('tab') === 'biblioteca' || preview !== null ? 'library' : 'mine';
    const canManage = useCan('manageMarketing');
    const [creating, setCreating] = useState(false);
    // Los pasos se arman en una computadora: en el celular no se ofrece empezar en blanco (0.84.0, revisión M18).
    const phone = useMedia(PHONE_QUERY);
    const kind = businessKind(workspace);
    const openLibrary = () => setParams({ tab: 'biblioteca' }, { replace: true });

    return (
        <div>
            <PageHeader
                title={t('flows.title')}
                description={t('flows.description', { context: sellsByChat(workspace) ? 'byChat' : kind === 'services' ? 'services' : undefined })}
                actions={
                    canManage ? (
                        <>
                            <CreateWithAiButton kind="flow" />
                            <Button onClick={openLibrary}>
                                <Plus />
                                {t('flows.new')}
                            </Button>
                        </>
                    ) : null
                }
            />
            <StrategyPendingSteps screen="flows" />
            <Tabs value={tab} onValueChange={(v) => setParams(v === 'library' ? { tab: 'biblioteca' } : {}, { replace: true })}>
                <TabsList>
                    <TabsTrigger value="mine" className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <Workflow className="igr:size-3.5" aria-hidden />
                        {t('flows.tabs.mine')}
                    </TabsTrigger>
                    <TabsTrigger value="library" className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <Library className="igr:size-3.5" aria-hidden />
                        {t('flows.tabs.library')}
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="mine">
                    <MyFlows onLibrary={openLibrary} />
                </TabsContent>
                <TabsContent value="library">
                    <LibraryGallery
                        preview={preview}
                        onPreview={(key) => setParams(key === null ? { tab: 'biblioteca' } : { tab: 'biblioteca', biblioteca: key }, { replace: true })}
                        onFromScratch={canManage && !phone ? () => setCreating(true) : undefined}
                    />
                </TabsContent>
            </Tabs>
            <NewFlowDialog open={creating} onOpenChange={setCreating} />
        </div>
    );
}

function MyFlows({ onLibrary }: { onLibrary: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const flows = useFlows(workspace.id);
    const kind = businessKind(workspace);
    const store = kind !== 'services';
    // El filtro va en la dirección (0.89.0): un aviso abre las que no están enviando, y al volver de una sigue puesto.
    const [params, setParams] = useSearchParams();
    const asked = params.get('estado');
    const status: StatusFilter = isStatusFilter(asked) ? asked : 'all';
    const setStatus = (next: StatusFilter) => setParams(next === 'all' ? {} : { estado: next }, { replace: true });
    const [query, setQuery] = useState('');

    if (blockedByError(flows)) {
        return <ErrorState error={flows.error} onRetry={() => void flows.refetch()} />;
    }
    if (flows.isPending) {
        return (
            <div className="igr:space-y-5" aria-busy="true">
                <Skeleton className="igr:h-24 igr:rounded-lg" />
                <Skeleton className="igr:h-64 igr:rounded-xl" />
            </div>
        );
    }
    const list = flows.data.data;
    if (list.length === 0) {
        return (
            <div className="igr:space-y-4">
                <EmptyFlows onLibrary={onLibrary} services={kind === 'services'} />
                <ArchivedFlows count={flows.data.archived_count} />
            </div>
        );
    }
    const meta = flows.data.meta;
    const locale = workspace.locale;
    const sum = (pick: (f: FlowSummary) => number) => list.reduce((acc, f) => acc + pick(f), 0);
    // El total del mes es el del módulo de MoneyGenerated (el de Resultados, también con las archivadas, M6).
    const totals = meta?.totals;
    const previous = totals?.previous;
    const revenue = totals ? Number(totals.revenue) : sum((f) => Number(f.month?.revenue ?? 0));
    const orders = totals ? totals.orders : sum((f) => f.month?.orders ?? 0);
    const conversions = totals?.conversions ?? sum((f) => f.month?.conversions ?? 0);
    const entered = totals?.entered ?? sum((f) => f.month?.entered ?? 0);
    const messages = totals?.messages ?? sum((f) => f.month?.messages ?? 0);
    const replies = totals ? repliesLine(t, 'flows.money', store ? totals : { ...totals, chat_sales: { revenue: '0', orders: 0 } }, locale) : null;
    const counts = statusCounts(list);
    const visible = byAttention(filterFlows(list, status, query));
    const activeCount = counts.stopped + counts.review + counts.working + counts.waiting;
    const nothingLeft = query === '' && (status === 'stopped' || status === 'review');
    // «+12 % vs. mes pasado», frente al mismo tramo; sin dato de entonces no hay con qué comparar.
    const compare = (current: number, before: number | string | undefined): string | null => {
        const change = changeVs(current, before === undefined ? null : Number(before));
        return change === null ? null : `${formatChange(change, locale)} ${t('flows.list.summary.vsPrevious')}`;
    };
    const quiet = revenue === 0 && conversions === 0 && entered === 0 && messages === 0;

    return (
        <div className="igr:space-y-6">
            <StaleLine query={flows} />
            <SuggestionBoard />
            {quiet ? (
                // Con todo en cero no van cifras (0.84.0): qué falta para que empiece. Si una dejó de enviar, lo dice su fila (0.89.0).
                counts.stopped > 0 ? null : (
                    <p className="igr:text-support igr:text-muted-foreground" data-testid="flows-quiet">
                        {t(activeCount === 0 ? 'flows.list.quiet.noneActive' : 'flows.list.quiet.active')}
                    </p>
                )
            ) : (
                <FigureStrip label={t('flows.list.columns.month')}>
                    {store ? (
                        <FigureItem
                            size="lg"
                            label={t('flows.list.summary.revenue')}
                            value={formatMoney(revenue, meta?.currency ?? workspace.currency, locale)}
                            help={t('flows.list.summary.revenueHelp')}
                            hint={compare(revenue, previous?.revenue) ?? t('flows.list.summary.revenueHint', { count: orders })}
                        />
                    ) : null}
                    <FigureItem
                        size="lg"
                        label={t('flows.list.summary.conversions')}
                        value={formatNumber(conversions, locale)}
                        help={t('flows.list.summary.conversionsHelp', { days: meta?.window_days ?? 5 })}
                        hint={compare(conversions, previous?.conversions) ?? t('flows.list.summary.thisMonth')}
                    />
                    <FigureItem size="lg" label={t('flows.list.summary.entered')} value={formatNumber(entered, locale)} help={t('flows.list.summary.enteredHelp')} hint={compare(entered, previous?.entered) ?? t('flows.list.summary.thisMonth')} />
                    <FigureItem
                        size="lg"
                        label={t('flows.list.summary.messages')}
                        value={formatNumber(messages, locale)}
                        help={`${t('flows.list.summary.messagesHelp')} ${t('flows.money.repliedHelp', { days: meta?.window_days ?? 5 })}`}
                        hint={replies ?? t('flows.list.summary.thisMonth')}
                    />
                </FigureStrip>
            )}
            <section aria-label={t('flows.tabs.mine')} className="igr:space-y-3">
                {list.length > 1 || status !== 'all' ? (
                    <div className="igr:flex igr:flex-col igr:gap-3 igr:md:flex-row igr:md:flex-wrap igr:md:items-center igr:md:justify-between">
                        <ChipGroup label={t('flows.list.filters.label')} scroll>
                            {STATUS_FILTERS.filter((s) => s === 'all' || s === status || counts[s] > 0).map((s) => (
                                <Chip
                                    key={s}
                                    pressed={status === s}
                                    count={formatNumber(counts[s], locale)}
                                    icon={s === 'all' ? undefined : CONDITION_LOOK[s].icon}
                                    className={s === 'all' ? undefined : CHIP_ICON[s]}
                                    onClick={() => setStatus(s)}
                                >
                                    {s === 'all' || s === 'paused' || s === 'draft' ? t(`flows.list.filters.${s}`) : t(`flowsHealth.chip.${s}`, { count: counts[s] })}
                                </Chip>
                            ))}
                        </ChipGroup>
                        {list.length > 4 ? (
                            <div className="igr:relative igr:w-full igr:md:max-w-xs">
                                <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                                <Input
                                    type="search"
                                    className="igr:pl-9"
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder={t('flows.list.search')}
                                    aria-label={t('flows.list.search')}
                                />
                            </div>
                        ) : null}
                    </div>
                ) : null}
                <Card className="igr:overflow-hidden">
                    <div className="igr:hidden igr:grid-cols-[minmax(0,1fr)_128px_240px_200px_32px] igr:gap-4 igr:border-b igr:bg-muted/40 igr:px-4 igr:py-2 igr:text-caption igr:font-medium igr:text-muted-foreground igr:lg:grid">
                        <span>{t('flows.list.columns.automation')}</span>
                        <span className="igr:inline-flex igr:items-center igr:gap-1">
                            {t('flows.list.columns.trend')}
                            <HelpTip content={t('flows.list.trendHelp')} label={t('flows.list.columns.trend')} />
                        </span>
                        <span>{t('flows.list.columns.month')}</span>
                        <span className="igr:inline-flex igr:items-center igr:gap-1">
                            {t('flows.list.columns.control')}
                            <HelpTip content={t('flows.list.control.help', { days: meta?.control_days ?? 90 })} label={t('flows.list.columns.control')} />
                        </span>
                        <span />
                    </div>
                    {visible.length > 0 ? (
                        <ul className="igr:divide-y">
                            {visible.map((f) => (
                                <FlowRow key={f.id} flow={f} meta={meta} store={store} />
                            ))}
                        </ul>
                    ) : (
                        <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:px-4 igr:py-10 igr:text-center">
                            {nothingLeft ? <CircleCheck className="igr:size-6 igr:text-success-icon" aria-hidden /> : <SearchX className="igr:size-6 igr:text-muted-foreground" aria-hidden />}
                            <p className="igr:font-medium">{nothingLeft ? t(`flowsHealth.none.${status}`) : t('flows.list.noMatch')}</p>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    setStatus('all');
                                    setQuery('');
                                }}
                            >
                                {nothingLeft ? t('flowsHealth.none.seeAll') : t('flows.list.clearFilters')}
                            </Button>
                        </div>
                    )}
                    <ArchivedFlows count={flows.data.archived_count} className="igr:border-t igr:px-4 igr:py-2" />
                </Card>
            </section>
            <SectionStrategies section="automations" sectionName={t('flows.title')} nextTo={null} max={3} title={t('flows.suggested.title')} className="igr:mt-8" />
        </div>
    );
}

/**
 * Sin automatizaciones (0.61.0): qué gana con la primera, los tres pasos y, debajo, las tres recomendadas de la
 * biblioteca para su negocio, con su recorrido en miniatura, para activarlas desde aquí.
 */
function EmptyFlows({ onLibrary, services }: { onLibrary: () => void; services: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const library = useFlowLibrary(workspace.id);
    const kind = businessKind(workspace);
    const starters = library.data ? sortLibrary(library.data.flows.filter((f) => libraryFits(workspace, f) && !f.module), kind).slice(0, 3) : [];
    const [preview, setPreview] = useState<string | null>(null);
    const selected = library.data?.flows.find((f) => f.key === preview) ?? null;

    return (
        <div className="igr:space-y-8">
            <EmptyState
                illustration="messages"
                title={t('flows.empty.title', { context: services ? 'services' : undefined })}
                description={t('flows.empty.description', { context: services ? 'services' : undefined })}
                action={
                    <Button onClick={onLibrary}>
                        <Library />
                        {t('flows.empty.action')}
                    </Button>
                }
                steps={[t('flows.empty.step1'), t('flows.empty.step2'), t('flows.empty.step3')]}
            />
            {library.isPending ? (
                <div className="igr:grid igr:gap-3 igr:md:grid-cols-2 igr:xl:grid-cols-3" aria-busy="true">
                    {Array.from({ length: 3 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-72 igr:rounded-xl" />
                    ))}
                </div>
            ) : starters.length > 0 ? (
                <section aria-labelledby="flows-starters" className="igr:space-y-3">
                    <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-2">
                        <h2 id="flows-starters" className="igr:flex igr:items-center igr:gap-1.5 igr:text-section igr:font-semibold">
                            <Sparkles className="igr:size-4 igr:text-primary" aria-hidden />
                            {t('flows.empty.starters')}
                        </h2>
                        <Button variant="ghost" size="sm" onClick={onLibrary}>
                            {t('flows.empty.allLibrary', { count: library.data?.flows.length ?? 0 })}
                            <ArrowRight />
                        </Button>
                    </div>
                    <div className="igr:grid igr:gap-3 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                        {starters.map((f) => (
                            <LibraryCard key={f.key} flow={f} highlight onPreview={() => setPreview(f.key)} />
                        ))}
                    </div>
                    <LibraryPreviewSheet flow={selected} onClose={() => setPreview(null)} />
                </section>
            ) : null}
        </div>
    );
}

/** El dibujo de cada filtro, con el color de su estado. */
const CHIP_ICON: Record<Exclude<StatusFilter, 'all'>, string> = {
    stopped: 'igr:[&_svg]:text-destructive-icon',
    review: 'igr:[&_svg]:text-warning-icon',
    working: 'igr:[&_svg]:text-success-icon',
    waiting: 'igr:[&_svg]:text-info-icon',
    paused: '',
    draft: '',
};

const CHANNEL_ICON = { whatsapp: MessageCircle, email: Mail, sms: MessageSquareText, push: BellRing, chat: MessageSquareReply } as const;

function FlowRow({ flow: f, meta, store }: { flow: FlowSummary; meta: FlowListMeta | undefined; store: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const options = useFlowOptions(workspace.id);
    const navigate = useNavigate();
    const to = `/w/${workspace.id}/flujos/${f.id}`;
    const month = f.month ?? null;
    const sentence = f.description ?? triggerText(t, f.trigger, options.data);
    const revenue = Number(month?.revenue ?? 0);
    const word = goalWord(f.goal?.event);
    const daily = month?.daily;
    // «Cuando algo no pasa» (0.93.0): cuántas veces actuó y cuántas ya no hacía falta dice más que cuánta gente entró.
    const calm = timesText(t, f, workspace.locale) ?? calmText(f);
    const quiet = actsQuietly(f);
    const moving = quiet || (month !== null && (month.conversions > 0 || month.messages > 0));
    // «respondieron 84 → 12 ventas en el chat» este mes (M6); sin tienda, solo las respuestas.
    const replies = month
        ? repliesLine(t, 'flows.money', { replied: month.replied ?? 0, chat_sales: store ? (month.chat_sales ?? { revenue: '0', orders: 0 }) : { revenue: '0', orders: 0 } }, workspace.locale)
        : null;

    return (
        <li
            className={cn(
                'igr:relative igr:grid igr:cursor-pointer igr:gap-3 igr:px-4 igr:py-4 igr:transition-colors igr:hover:bg-accent/40 igr:lg:grid-cols-[minmax(0,1fr)_128px_240px_200px_32px] igr:lg:gap-4',
                // Con la causa y su botón la fila es alta: las cifras quedan arriba, junto al nombre.
                troubleOf(f) === null ? 'igr:lg:items-center' : 'igr:lg:items-start',
            )}
            onClick={() => void navigate(to)}
        >
            <div className="igr:flex igr:min-w-0 igr:gap-3 igr:pr-10 igr:lg:pr-0">
                <IconTile icon={Workflow} tone={CONDITION_LOOK[conditionOf(f)].tone} size="md" className="igr:mt-0.5" />
                <div className="igr:min-w-0">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                        <Link to={to} className="igr:font-medium igr:text-foreground igr:hover:underline" onClick={(e) => e.stopPropagation()}>
                            {f.name}
                        </Link>
                        <HealthBadge flow={f} />
                        <WaitingForMetaBadge waiting={f.waiting} />
                    </div>
                    <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-support igr:text-muted-foreground">{sentence}</p>
                    <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
                        {(f.channels ?? []).length > 0 ? (
                            <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                {(f.channels ?? []).map((c) => {
                                    const Icon = CHANNEL_ICON[c];
                                    return <Icon key={c} className="igr:size-3.5" aria-label={t(`flows.channels.${c}`)} role="img" />;
                                })}
                            </span>
                        ) : null}
                        {f.steps ? <span>{t('flows.list.steps', { count: f.steps })}</span> : null}
                        {/* Con todo bien, cuánta gente ha entrado o qué espera (0.89.0). */}
                        {calm !== null ? <span>{calm}</span> : null}
                    </div>
                    <HealthNote flow={f} />
                </div>
            </div>
            {f.status === 'draft' ? (
                // Un borrador solo necesita prenderse: sus cifras y su grupo de control vienen después (0.84.0).
                <div className="igr:pl-12 igr:lg:col-span-3 igr:lg:pl-0">
                    {canManage && !(f.waiting && !f.waiting.reason) ? (
                        <Button asChild size="sm" variant="soft">
                            <Link to={`${to}?activar=1`} onClick={(e) => e.stopPropagation()} aria-label={t('flows.activate.reviewOf', { name: f.name })}>
                                <Play />
                                {t('flows.activate.review')}
                            </Link>
                        </Button>
                    ) : null}
                </div>
            ) : (
                <>
                    <div className="igr:hidden igr:lg:block">
                        {hasTrend(daily) ? (
                            <>
                                <Sparkline values={daily} className="igr:h-8 igr:w-28" />
                                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                    {t('flows.list.trendCount', { count: lastDays(daily, 30), n: formatNumber(lastDays(daily, 30), workspace.locale) })}
                                </p>
                            </>
                        ) : null}
                    </div>
                    <div className="igr:pl-12 igr:lg:pl-0">
                        {store && revenue > 0 ? (
                            <p className="igr:font-semibold igr:text-foreground igr:tabular-nums">{t('flows.list.revenue', { amount: formatMoney(revenue, meta?.currency ?? workspace.currency, workspace.locale) })}</p>
                        ) : null}
                        <p className={cn('igr:text-support igr:tabular-nums', moving && !(store && revenue > 0) ? 'igr:text-foreground' : 'igr:text-muted-foreground')}>
                            {month && month.conversions > 0
                                ? t(`flows.list.goalDone.${word}`, { count: month.conversions })
                                : store && revenue > 0
                                  ? t('flows.list.summary.revenueHint', { count: month?.orders ?? 0 })
                                  : month && quiet
                                    ? t('flowsWaiting.count.people', { count: month.entered ?? 0, n: formatNumber(month.entered ?? 0, workspace.locale) })
                                    : month && month.messages > 0
                                      ? t('flows.list.sent', { count: month.messages })
                                      : f.status === 'paused'
                                        ? t('flows.list.pausedNow')
                                        : t('flows.list.nothingYet')}
                        </p>
                        {month && !quiet && (month.entered ?? 0) > 0 ? <Funnel month={month} word={word} /> : null}
                    </div>
                    <div className="igr:pl-12 igr:text-support igr:max-lg:empty:hidden igr:lg:pl-0">
                        {f.holdout_pct > 0 ? <ControlText flow={f} meta={meta} /> : null}
                        {replies !== null ? <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{replies}</p> : null}
                    </div>
                </>
            )}
            <div className="igr:absolute igr:top-3.5 igr:right-3 igr:lg:static" onClick={(e) => e.stopPropagation()}>
                <RowMenu flow={f} to={to} />
            </div>
        </li>
    );
}

/** «Duplicar» (0.81.0): crea la copia apagada y la abre para cambiarla. */
export function useDuplicate(): { run: (id: string) => void; pending: boolean } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const duplicate = useDuplicateFlow(workspace.id);
    return {
        pending: duplicate.isPending,
        run: (id) =>
            duplicate.mutate(id, {
                onSuccess: (copy) => {
                    toast.success(t('flows.duplicated'));
                    void navigate(`/w/${workspace.id}/flujos/${copy.id}`);
                },
                onError: (err) => toast.error(isApiError(err) ? err.message : t('flows.builder.saveFailed')),
            }),
    };
}

/** Cuántas hay archivadas y la lista para recuperarlas o duplicarlas (0.81.0). */
function ArchivedFlows({ count, className }: { count: number; className?: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    if (count === 0) return null;
    return (
        <p className={cn('igr:text-caption igr:text-muted-foreground', className)}>
            {t('flows.list.archived', { count })}
            {' · '}
            <button type="button" className="igr:font-medium igr:text-primary igr:hover:underline" onClick={() => setOpen(true)}>
                {t('flows.archived.see')}
            </button>
            {open ? <ArchivedDialog onClose={() => setOpen(false)} /> : null}
        </p>
    );
}

function ArchivedDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const archived = useArchivedFlows(workspace.id, true);
    return (
        <Dialog open onOpenChange={(o) => (o ? undefined : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('flows.archived.title')}</DialogTitle>
                    <DialogDescription>{t('flows.archived.help')}</DialogDescription>
                </DialogHeader>
                <StaleLine query={archived} />
                {blockedByError(archived) ? <ErrorState error={archived.error} onRetry={() => void archived.refetch()} /> : null}
                {archived.isPending ? <Skeleton className="igr:h-24 igr:rounded-lg" /> : null}
                {archived.data ? (
                    archived.data.data.length === 0 ? (
                        <p className="igr:text-support igr:text-muted-foreground">{t('flows.archived.none')}</p>
                    ) : (
                        <ul className="igr:max-h-[60vh] igr:divide-y igr:overflow-y-auto">
                            {archived.data.data.map((f) => (
                                <ArchivedRow key={f.id} flow={f} canManage={canManage} />
                            ))}
                        </ul>
                    )
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

function ArchivedRow({ flow: f, canManage }: { flow: FlowSummary; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useFlowOptions(workspace.id);
    const status = useFlowStatus(workspace.id, f.id);
    const duplicate = useDuplicate();
    const restore = () =>
        status.mutate(
            { action: 'unarchive' },
            {
                onSuccess: () => toast.success(t('flows.archived.restored', { name: f.name })),
                onError: (err) => toast.error(isApiError(err) ? err.message : t('flows.builder.saveFailed')),
            },
        );
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:py-3">
            <div className="igr:min-w-0 igr:flex-1 igr:basis-48">
                <Link to={`/w/${workspace.id}/flujos/${f.id}`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                    {f.name}
                </Link>
                <p className="igr:line-clamp-2 igr:text-support igr:text-muted-foreground">{f.description ?? triggerText(t, f.trigger, options.data)}</p>
            </div>
            {canManage ? (
                <div className="igr:flex igr:gap-2">
                    <Button size="sm" variant="ghost" loading={duplicate.pending} onClick={() => duplicate.run(f.id)}>
                        <Copy />
                        {t('flows.duplicate')}
                    </Button>
                    <Button size="sm" variant="outline" loading={status.isPending} onClick={restore}>
                        <ArchiveRestore />
                        {t('flows.archived.restore')}
                    </Button>
                </div>
            ) : null}
        </li>
    );
}

/** «Más» de cada fila: abrir, duplicar, pausar o volver a activar sin entrar, y la estrategia que la usa. */
function RowMenu({ flow: f, to }: { flow: FlowSummary; to: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const status = useFlowStatus(workspace.id, f.id);
    const failed = (err: unknown) => toast.error(isApiError(err) ? err.message : t('flows.builder.saveFailed'));
    const pause = () => status.mutate({ action: 'pause' }, { onSuccess: () => toast.success(t('flows.builder.paused')), onError: failed });
    const activation = useActivateFlow(f.id, { onDone: () => toast.success(t('flows.builder.activated')), onError: failed });
    const duplicate = useDuplicate();
    const update = useUpdateFlow(workspace.id, f.id);
    const measure = () => update.mutate({ holdout_pct: QUICK_HOLDOUT_PCT }, { onSuccess: () => toast.success(t('flows.list.control.started', { pct: QUICK_HOLDOUT_PCT })), onError: failed });
    return (
        <>
            <MoreMenu label={t('flows.list.more', { name: f.name })} size="sm" className="igr:border-transparent igr:bg-transparent igr:shadow-none igr:hover:border-border">
                <DropdownMenuItem asChild>
                    <Link to={to}>
                        <SquarePen />
                        {t('flows.list.open')}
                    </Link>
                </DropdownMenuItem>
                {canManage && f.status === 'active' ? (
                    <DropdownMenuItem disabled={status.isPending} onSelect={pause}>
                        <Pause />
                        {t('flows.builder.pause')}
                    </DropdownMenuItem>
                ) : null}
                {canManage && f.status === 'paused' && f.has_published ? (
                    <DropdownMenuItem disabled={activation.pending} onSelect={activation.start}>
                        <Play />
                        {t('flows.builder.activate')}
                    </DropdownMenuItem>
                ) : null}
                {canManage && f.holdout_pct === 0 && f.has_published && f.status !== 'archived' && !worksInside(f) ? (
                    <DropdownMenuItem disabled={update.isPending} onSelect={measure}>
                        <FlaskConical />
                        {t('flows.list.control.measure')}
                    </DropdownMenuItem>
                ) : null}
                {canManage ? (
                    <DropdownMenuItem disabled={duplicate.pending} onSelect={() => duplicate.run(f.id)}>
                        <Copy />
                        {t('flows.duplicate')}
                    </DropdownMenuItem>
                ) : null}
                {f.strategy ? (
                    <DropdownMenuItem asChild>
                        <Link to={`/w/${workspace.id}/estrategias/${encodeURIComponent(f.strategy)}`}>
                            <Rocket />
                            {t('flows.list.strategy')}
                        </Link>
                    </DropdownMenuItem>
                ) : null}
            </MoreMenu>
            {activation.dialog}
        </>
    );
}

/** El recorrido del mes en personas: «12 entraron → 9 recibieron → 3 compraron» (0.34.0 M8). */
export function Funnel({ month, word }: { month: NonNullable<FlowSummary['month']>; word: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (v: number | undefined) => formatNumber(v ?? 0, workspace.locale);
    const steps = [
        t('flows.list.funnel.entered', { count: month.entered ?? 0, n: n(month.entered) }),
        t('flows.list.funnel.received', { count: month.received ?? 0, n: n(month.received) }),
        t(`flows.list.goalDone.${word}`, { count: month.converted ?? 0 }),
    ];
    return (
        <p className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1 igr:text-caption igr:text-muted-foreground igr:tabular-nums" aria-label={steps.join(', ')}>
            {steps.map((step, i) => (
                <span key={i} className="igr:inline-flex igr:items-center igr:gap-1">
                    {i > 0 ? <ArrowRight className="igr:size-3" aria-hidden /> : null}
                    {step}
                </span>
            ))}
        </p>
    );
}

/** Porcentaje del grupo de control al medir con un clic (el mismo que sugiere el constructor). */
export const QUICK_HOLDOUT_PCT = 10;

/** El grupo de control en palabras: midiendo o la diferencia frente a quienes no recibieron mensajes. */
function ControlText({ flow: f, meta }: { flow: FlowSummary; meta: FlowListMeta | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const c = f.month?.control;
    if (!c || !c.enough || c.difference === null) {
        return (
            <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                <FlaskConical className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {t('flows.list.control.measuring', { pct: f.holdout_pct, n: formatNumber(c?.holdout_n ?? 0, workspace.locale), min: meta?.min_group ?? 30 })}
            </span>
        );
    }
    const points = (c.difference * 100).toLocaleString(workspace.locale, { maximumFractionDigits: 1, signDisplay: 'always' });
    return (
        <span className={cn('igr:inline-flex igr:items-center igr:gap-1.5', c.difference > 0 ? 'igr:text-success' : 'igr:text-muted-foreground')}>
            <FlaskConical className="igr:size-3.5 igr:shrink-0" aria-hidden />
            {t('flows.list.control.result', { points, pct: f.holdout_pct })}
        </span>
    );
}

export function NewFlowDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateFlow(workspace.id);
    const navigate = useNavigate();
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [error, setError] = useState<string | undefined>();

    const submit = () => {
        setError(undefined);
        create.mutate(
            { name: name.trim(), description: description.trim() === '' ? null : description.trim() },
            {
                onSuccess: (flow) => {
                    toast.success(t('flows.created'));
                    onOpenChange(false);
                    void navigate(`/w/${workspace.id}/flujos/${flow.id}`);
                },
                onError: (e) => setError(isApiError(e, 'validation') ? (e.fieldErrors.name ?? e.message) : isApiError(e) ? e.message : t('flows.builder.saveFailed')),
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('flows.newTitle')}</DialogTitle>
                    <DialogDescription>{t('flows.newHelp')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <div className="igr:space-y-1">
                        <Label htmlFor="flow-name">{t('flows.name')}</Label>
                        <Input id="flow-name" autoFocus required maxLength={160} value={name} placeholder={t('flows.namePlaceholder')} onChange={(e) => setName(e.target.value)} />
                        <FieldError message={error} />
                    </div>
                    <div className="igr:space-y-1">
                        <Label htmlFor="flow-description">{t('flows.descriptionLabel')}</Label>
                        <Textarea id="flow-description" maxLength={500} className="igr:min-h-16" value={description} placeholder={t('flows.descriptionPlaceholder')} onChange={(e) => setDescription(e.target.value)} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={create.isPending} disabled={name.trim() === ''}>
                            {t('flows.create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
