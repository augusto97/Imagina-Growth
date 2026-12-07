import { ArrowDownRight, ArrowUpRight, Bot, FlaskConical, GitMerge, GraduationCap, ListChecks, MessageSquareWarning, Minus, PartyPopper, ShoppingBag, Sparkles, Star, ThumbsDown, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatGrid } from '@/components/ui/stat-card';
import { Switch } from '@/components/ui/switch';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { CategoryBars, LineTrend } from '@/features/analytics/components/charts';
import { useChartTheme } from '@/features/analytics/theme';
import { errorMessage } from '@/features/contacts/errors';
import { useCreateLesson } from './api';
import { type AgentPerformanceRow, agentLabel, byAgentRows, MAIN_AGENT, resolvedShare } from './agents';
import { useAgents } from './agentsApi';
import { LESSON_MAX_CHARS } from './Learning';
import { type StudioSection } from './logic';
import { useProcedureFromChat } from './proceduresApi';
import { type ChatScore, type QualityTopic, type TestCaseInput, distributionRows, emptyCase, formatScore, inboxFilterUrl, scoreDelta, topicTrend } from './quality';
import { useDraftTestFromChat, useExperience, useMergeTopic, useQuality, useQualitySettings, useQualityTrends, useResolveExperience } from './qualityApi';
import { ApprovalFigures } from './Reviewer';
import { ScoreBadge } from './ScoreBadge';
import { SectionHeader, StudioCard } from './Studio';
import { TestCaseDialog } from './TestCases';

/*
 * «Desempeño» (0.18.0, #37, inteligencia.md §6.15): la nota de 1 a 5 de cada chat terminado, quién lo resolvió, cómo
 * quedó el cliente y de qué se habló. Cada cifra lleva a sus chats en la bandeja; «Experiencia» (en «Por revisar») junta
 * los que salieron mal para enseñar una regla, hacer un procedimiento o guardar un caso de prueba.
 */

/** «Por agente» (0.23.0): chats atendidos, resueltos sin persona, pasados al equipo o a otro agente, nota y ventas. */
function ByAgentTable({ rows, onPick }: { rows: AgentPerformanceRow[]; onPick: (key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <StudioCard title={t('agent.agents.quality.byAgent')} description={t('agent.agents.quality.byAgentHelp')}>
            <Table>
                <THead>
                    <TR>
                        <TH>{t('agent.agents.quality.cols.agent')}</TH>
                        <TH className="igr:text-right">{t('agent.agents.quality.cols.chats')}</TH>
                        <TH className="igr:text-right">{t('agent.agents.quality.cols.resolved')}</TH>
                        <TH className="igr:text-right">{t('agent.agents.quality.cols.handoffs')}</TH>
                        <TH className="igr:text-right">{t('agent.agents.quality.cols.transfers')}</TH>
                        <TH className="igr:text-right">{t('agent.agents.quality.cols.score')}</TH>
                        <TH className="igr:text-right">{t('agent.agents.quality.cols.sales')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {rows.map((r) => {
                        const share = resolvedShare(r);
                        return (
                            <TR key={r.key}>
                                <TD>
                                    <button type="button" className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline" onClick={() => onPick(r.key)}>
                                        {r.key === MAIN_AGENT ? agentLabel({ name: t('agent.agents.main'), avatar: r.avatar }) : agentLabel(r)}
                                    </button>
                                </TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(r.chats, workspace.locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{share === null ? '—' : formatPercent(share, workspace.locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatNumber(r.handoffs, workspace.locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{t('agent.agents.quality.transfersValue', { out: formatNumber(r.transfers_out, workspace.locale), in: formatNumber(r.transfers_in, workspace.locale) })}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatScore(r.avg_score, workspace.locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{formatMoney(r.revenue, workspace.currency, workspace.locale)}</TD>
                            </TR>
                        );
                    })}
                </TBody>
            </Table>
        </StudioCard>
    );
}

/** La sección «Desempeño» del estudio. */
export function QualitySection({ onGo }: { onGo: (section: StudioSection, part?: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [days, setDays] = useState<7 | 30 | 90>(30);
    // Varios agentes (0.23.0): «Todos / Principal / …» filtra todo; sin agentes no se ve.
    const agentsList = useAgents(workspace.id, 'published');
    const agentOptions = (agentsList.data?.agents ?? []).filter((a) => !a.is_new);
    const [agent, setAgent] = useState<string>('all');
    const quality = useQuality(workspace.id, days, agent === 'all' ? null : agent);
    const byAgent = byAgentRows(quality.data?.by_agent);
    const scored = quality.data?.overview.scored ?? 0;
    const trends = useQualityTrends(workspace.id, scored > 0);
    const settings = useQualitySettings(workspace.id);
    const periods = ([7, 30, 90] as const).map((d) => ({ value: String(d) as '7' | '30' | '90', label: t('agent.quality.days', { count: d }) }));

    return (
        <>
            <SectionHeader section="calidad">
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    {agentOptions.length > 0 ? (
                        <Select aria-label={t('agent.agents.quality.filter')} className="igr:h-8 igr:w-auto igr:min-w-40" value={agent} onChange={(e) => setAgent(e.target.value)}>
                            <option value="all">{t('agent.agents.quality.all')}</option>
                            <option value={MAIN_AGENT}>{t('agent.agents.main')}</option>
                            {agentOptions.map((a) => (
                                <option key={a.key} value={a.key}>
                                    {agentLabel(a)}
                                </option>
                            ))}
                        </Select>
                    ) : null}
                    <SegmentedControl label={t('agent.quality.period')} value={String(days) as '7' | '30' | '90'} options={periods} onChange={(v) => setDays(Number(v) as 7 | 30 | 90)} size="sm" />
                </div>
            </SectionHeader>
            {quality.isError ? <ErrorState error={quality.error} onRetry={() => void quality.refetch()} /> : null}
            {quality.isPending ? (
                <div className="igr:space-y-4">
                    <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:lg:grid-cols-4">
                        {[0, 1, 2, 3].map((i) => (
                            <Skeleton key={i} className="igr:h-28 igr:rounded-xl" />
                        ))}
                    </div>
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                </div>
            ) : null}
            {quality.data ? (
                <div className="igr:space-y-5">
                    {!quality.data.ai_available ? <Callout tone="warning">{t('agent.quality.aiOff')}</Callout> : null}
                    {scored === 0 ? (
                        <EmptyState
                            illustration="results"
                            title={quality.data.settings.score_chats ? t('agent.quality.emptyTitle') : t('agent.quality.offTitle')}
                            description={quality.data.settings.score_chats ? t('agent.quality.emptyBody') : t('agent.quality.offBody')}
                            steps={[t('agent.quality.step1'), t('agent.quality.step2'), t('agent.quality.step3')]}
                            action={
                                quality.data.can_manage && !quality.data.settings.score_chats ? (
                                    <Button type="button" onClick={() => settings.mutate({ score_chats: true }, { onError: (e) => toast.error(errorMessage(e, t)) })} loading={settings.isPending}>
                                        <Star aria-hidden />
                                        {t('agent.quality.turnOn')}
                                    </Button>
                                ) : undefined
                            }
                            secondary={
                                quality.data.can_manage ? (
                                    <Button type="button" variant="outline" onClick={() => onGo('probar', 'casos')}>
                                        <FlaskConical aria-hidden />
                                        {t('agent.quality.goTests')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <>
                            <Figures q={quality.data} />
                            <TrendsCard text={trends.data?.text} source={trends.data?.source} loading={trends.isPending} />
                            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                                <Distribution distribution={quality.data.overview.distribution} />
                                <Daily daily={quality.data.overview.daily} />
                            </div>
                            <Worst rows={quality.data.overview.worst} onGo={onGo} canManage={quality.data.can_manage} />
                            <Topics topics={quality.data.topics} canManage={quality.data.can_manage} />
                        </>
                    )}
                    {byAgent.length > 1 || (agentOptions.length > 0 && byAgent.length > 0) ? <ByAgentTable rows={byAgent} onPick={(key) => setAgent(key)} /> : null}
                    {/* Las respuestas que esperaron la aprobación de una persona (0.22.0); sin datos, no se ve. */}
                    <ApprovalFigures days={days} />
                    {quality.data.can_manage ? (
                        <StudioCard title={t('agent.quality.settingsTitle')}>
                            <Switch
                                checked={quality.data.settings.score_chats}
                                onCheckedChange={(v) => settings.mutate({ score_chats: v }, { onError: (e) => toast.error(errorMessage(e, t)) })}
                                label={t('agent.quality.scoreChats')}
                                description={t('agent.quality.scoreChatsHelp', { used: formatNumber(quality.data.usage.month, workspace.locale), cap: formatNumber(quality.data.usage.cap, workspace.locale) })}
                            />
                        </StudioCard>
                    ) : null}
                </div>
            ) : null}
        </>
    );
}

function Figures({ q }: { q: NonNullable<ReturnType<typeof useQuality>['data']> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const o = q.overview;
    const delta = scoreDelta(o.average, o.previous_average);
    const low = `/w/${workspace.id}/${inboxFilterUrl({ quality: 'low' })}`;
    return (
        <StatGrid className="igr:lg:grid-cols-2 igr:2xl:grid-cols-4">
            <StatCard
                icon={Star}
                tone="amber"
                label={t('agent.quality.average')}
                value={`${formatScore(o.average, workspace.locale)} / 5`}
                change={delta}
                flat={0.05}
                changeLabel={delta !== null ? `${delta > 0 ? '+' : ''}${formatScore(delta, workspace.locale)}` : undefined}
                compareLabel={delta !== null ? t('agent.quality.vsPrevious') : undefined}
                hint={delta === null ? t('agent.quality.scoredHint', { count: o.scored, n: formatNumber(o.scored, workspace.locale) }) : undefined}
                help={t('agent.quality.averageHelp')}
            />
            <StatCard
                icon={Bot}
                tone="brand"
                label={t('agent.quality.aiRate')}
                value={formatPercent(o.ai_rate, workspace.locale)}
                hint={t('agent.quality.teamRate', { rate: formatPercent(o.team_rate, workspace.locale) })}
                help={t('agent.quality.aiRateHelp')}
            />
            <StatCard
                icon={ThumbsDown}
                tone="rose"
                label={t('agent.quality.low')}
                value={formatNumber(o.low, workspace.locale)}
                hint={
                    o.low > 0 ? (
                        <Link to={low} className="igr:font-medium igr:text-primary igr:hover:underline">
                            {t('agent.quality.seeLow')}
                        </Link>
                    ) : (
                        t('agent.quality.noLow')
                    )
                }
                help={t('agent.quality.lowHelp')}
            />
            <StatCard
                icon={ShoppingBag}
                tone="emerald"
                label={t('agent.quality.sales')}
                value={formatMoney(o.revenue, workspace.currency, workspace.locale)}
                hint={t('agent.quality.salesHint', { count: o.sales, n: formatNumber(o.sales, workspace.locale) })}
                help={t('agent.quality.salesHelp')}
            />
        </StatGrid>
    );
}

/** «Qué cambió esta semana»: lo escribe la IA con las cifras ya calculadas (o la plantilla sin IA). */
function TrendsCard({ text, source, loading }: { text?: string; source?: 'ai' | 'fallback' | 'empty'; loading: boolean }) {
    const { t } = useTranslation();
    if (!loading && (!text || source === 'empty')) return null;
    return (
        <section className="igr:hero-surface igr:rounded-xl igr:border igr:border-primary/15 igr:p-4 igr:sm:p-5" aria-label={t('agent.quality.trendsTitle')}>
            <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-semibold">
                <Sparkles className="igr:size-4 igr:text-primary" aria-hidden />
                {t('agent.quality.trendsTitle')}
                {source === 'ai' ? <Badge variant="brand">{t('agent.quality.byAi')}</Badge> : null}
            </p>
            {loading ? (
                <Skeleton className="igr:mt-3 igr:h-12" />
            ) : (
                <div className="igr:mt-2 igr:space-y-1.5 igr:text-body igr:whitespace-pre-line">{text}</div>
            )}
        </section>
    );
}

function Distribution({ distribution }: { distribution: Record<string, number> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const theme = useChartTheme();
    const rows = distributionRows(distribution).map((r) => ({ ...r, label: t('agent.quality.stars', { count: Number(r.score) }) }));
    const color = theme.series[0] ?? '#4f46e5';
    return (
        <StudioCard title={t('agent.quality.distributionTitle')} description={t('agent.quality.distributionHelp')}>
            <CategoryBars
                data={rows}
                x="label"
                series={[{ key: 'chats', label: t('agent.quality.chats'), color }]}
                height={200}
                legend={false}
                ariaLabel={t('agent.quality.distributionTitle')}
                yTick={(v) => formatNumber(v, workspace.locale)}
                tooltip={(row) => ({
                    title: row.label,
                    rows: [
                        { label: t('agent.quality.chats'), value: formatNumber(row.chats, workspace.locale), color },
                        { label: t('agent.quality.share'), value: formatPercent(row.share, workspace.locale) },
                    ],
                })}
            />
        </StudioCard>
    );
}

function Daily({ daily }: { daily: { date: string; average: number; chats: number }[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const theme = useChartTheme();
    const color = theme.series[0] ?? '#4f46e5';
    const day = (iso: string) => new Intl.DateTimeFormat(workspace.locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`));
    return (
        <StudioCard title={t('agent.quality.dailyTitle')} description={t('agent.quality.dailyHelp')}>
            {daily.length < 2 ? (
                <p className="igr:py-10 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.quality.dailyFew')}</p>
            ) : (
                <LineTrend
                    data={daily}
                    x="date"
                    y="average"
                    color={color}
                    height={200}
                    domain={[1, 5]}
                    xTick={day}
                    yTick={(v) => formatScore(v, workspace.locale)}
                    ariaLabel={t('agent.quality.dailyTitle')}
                    tooltip={(row) => ({
                        title: day(row.date),
                        rows: [
                            { label: t('agent.quality.average'), value: formatScore(row.average, workspace.locale), color },
                            { label: t('agent.quality.chats'), value: formatNumber(row.chats, workspace.locale) },
                        ],
                    })}
                />
            )}
        </StudioCard>
    );
}

/** Los chats con peor nota del periodo, cada uno con su motivo y el enlace al chat. */
function Worst({ rows, onGo, canManage }: { rows: ChatScore[]; onGo: (section: StudioSection, part?: string) => void; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (rows.length === 0) return null;
    return (
        <StudioCard title={t('agent.quality.worstTitle')} description={t('agent.quality.worstHelp')}>
            <ul className="igr:-mx-1 igr:divide-y">
                {rows.map((r) => (
                    <li key={r.id} className="igr:flex igr:items-start igr:gap-3 igr:px-1 igr:py-2.5">
                        <ScoreBadge score={r.score} />
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-support">
                                {r.conversation ? (
                                    <Link to={`/w/${workspace.id}/bandeja/${r.conversation.id}`} className="igr:truncate igr:font-medium igr:hover:underline">
                                        {r.conversation.contact ?? t('agent.quality.someone')}
                                    </Link>
                                ) : null}
                                {r.topic ? <Badge variant="outline">{r.topic.name}</Badge> : null}
                                <Badge variant={r.resolution === 'unresolved' ? 'warning' : 'secondary'}>{t(`agent.quality.resolution.${r.resolution}`)}</Badge>
                            </p>
                            {r.reason ? <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{r.reason}</p> : null}
                        </div>
                        <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:max-sm:hidden">{formatDateTime(r.scored_at, workspace.locale)}</span>
                    </li>
                ))}
            </ul>
            {canManage ? (
                <Button type="button" size="sm" variant="outline" onClick={() => onGo('revisar', 'experiencia')}>
                    <MessageSquareWarning aria-hidden />
                    {t('agent.quality.goExperience')}
                </Button>
            ) : null}
        </StudioCard>
    );
}

const TREND_ICON = { new: Sparkles, up: ArrowUpRight, down: ArrowDownRight, same: Minus } as const;

/** De qué hablan tus clientes: cada tema con cuántos chats, si subió, su nota y lo que se vendió; lleva a sus chats. */
function Topics({ topics, canManage }: { topics: QualityTopic[]; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [merging, setMerging] = useState<QualityTopic | null>(null);
    if (topics.length === 0) return null;
    return (
        <StudioCard title={t('agent.quality.topicsTitle')} description={t('agent.quality.topicsHelp')}>
            <Table>
                <THead>
                    <TR>
                        <TH>{t('agent.quality.topic')}</TH>
                        <TH className="igr:text-right">{t('agent.quality.chats')}</TH>
                        <TH className="igr:text-right">{t('agent.quality.average')}</TH>
                        <TH className="igr:text-right igr:max-sm:hidden">{t('agent.quality.aiRate')}</TH>
                        <TH className="igr:text-right igr:max-md:hidden">{t('agent.quality.sales')}</TH>
                        {canManage ? <TH className="igr:w-10" /> : null}
                    </TR>
                </THead>
                <TBody>
                    {topics.map((topic) => {
                        const trend = topicTrend(topic);
                        const Icon = TREND_ICON[trend];
                        return (
                            <TR key={topic.id}>
                                <TD>
                                    <Link to={`/w/${workspace.id}/${inboxFilterUrl({ topic: topic.id, topicName: topic.name })}`} className="igr:font-medium igr:hover:underline">
                                        {topic.name}
                                    </Link>
                                </TD>
                                <TD className="igr:text-right igr:tabular-nums">
                                    <span className="igr:inline-flex igr:items-center igr:gap-1">
                                        {formatNumber(topic.chats, workspace.locale)}
                                        <Icon
                                            className={cn('igr:size-3.5', trend === 'up' && 'igr:text-warning', trend === 'down' && 'igr:text-muted-foreground', trend === 'new' && 'igr:text-primary', trend === 'same' && 'igr:text-muted-foreground')}
                                            aria-label={t(`agent.quality.trend.${trend}`, { count: topic.previous })}
                                        />
                                    </span>
                                </TD>
                                <TD className="igr:text-right">{topic.average !== null ? <ScoreBadge score={Math.round(topic.average)} label={formatScore(topic.average, workspace.locale)} /> : '—'}</TD>
                                <TD className="igr:text-right igr:tabular-nums igr:max-sm:hidden">{formatPercent(topic.ai_rate, workspace.locale)}</TD>
                                <TD className="igr:text-right igr:tabular-nums igr:max-md:hidden">{topic.sales > 0 ? formatMoney(topic.revenue, workspace.currency, workspace.locale) : '—'}</TD>
                                {canManage ? (
                                    <TD>
                                        <Button type="button" size="icon" variant="ghost" onClick={() => setMerging(topic)} aria-label={t('agent.quality.mergeLabel', { name: topic.name })} disabled={topics.length < 2}>
                                            <GitMerge aria-hidden />
                                        </Button>
                                    </TD>
                                ) : null}
                            </TR>
                        );
                    })}
                </TBody>
            </Table>
            {merging ? <MergeDialog from={merging} topics={topics} onClose={() => setMerging(null)} /> : null}
        </StudioCard>
    );
}

function MergeDialog({ from, topics, onClose }: { from: QualityTopic; topics: QualityTopic[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const merge = useMergeTopic(workspace.id);
    const others = topics.filter((x) => x.id !== from.id);
    const [into, setInto] = useState(others[0]?.id ?? '');
    return (
        <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('agent.quality.mergeTitle', { name: from.name })}</DialogTitle>
                    <DialogDescription>{t('agent.quality.mergeHelp')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-1.5">
                    <Label htmlFor="merge-into">{t('agent.quality.mergeInto')}</Label>
                    <Select id="merge-into" value={into} onChange={(e) => setInto(e.target.value)}>
                        {others.map((o) => (
                            <option key={o.id} value={o.id}>
                                {o.name}
                            </option>
                        ))}
                    </Select>
                </div>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('agent.tests.cancel')}
                    </Button>
                    <Button
                        type="button"
                        loading={merge.isPending}
                        disabled={into === ''}
                        onClick={() =>
                            merge.mutate(
                                { from: from.id, into },
                                {
                                    onSuccess: (r) => {
                                        toast.success(t('agent.quality.merged', { name: r.topic.name }));
                                        onClose();
                                    },
                                    onError: (e) => toast.error(errorMessage(e, t)),
                                },
                            )
                        }
                    >
                        {t('agent.quality.mergeConfirm')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/* ---- «Por revisar» → «Experiencia» ---- */

/** Los chats con nota baja que nadie revisó: enseñar una regla, hacer un procedimiento, guardar un caso o descartar. */
export function ExperiencePart({ onGo }: { onGo?: (section: StudioSection, part?: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const experience = useExperience(workspace.id);
    if (experience.isError) return <ErrorState error={experience.error} onRetry={() => void experience.refetch()} />;
    if (experience.isPending) return <Skeleton className="igr:h-40 igr:rounded-xl" />;
    if (experience.data.items.length === 0) {
        return (
            <EmptyState
                icon={PartyPopper}
                size="compact"
                title={t('agent.experience.emptyTitle')}
                description={t('agent.experience.emptyBody')}
                secondary={
                    onGo ? (
                        <Button type="button" variant="outline" onClick={() => onGo('calidad')}>
                            {t('agent.experience.goQuality')}
                        </Button>
                    ) : undefined
                }
            />
        );
    }
    return (
        <ul className="igr:space-y-3" aria-label={t('agent.experience.listLabel')}>
            {experience.data.items.map((item) => (
                <ExperienceCard key={item.id} item={item} />
            ))}
        </ul>
    );
}

export function ExperienceCard({ item }: { item: ChatScore }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const resolve = useResolveExperience(workspace.id);
    const lesson = useCreateLesson(workspace.id);
    const toProcedure = useProcedureFromChat(workspace.id);
    const draft = useDraftTestFromChat(workspace.id);
    const [teaching, setTeaching] = useState(false);
    const [rule, setRule] = useState('');
    const [testCase, setTestCase] = useState<TestCaseInput | null>(null);
    const conv = item.conversation?.id ?? null;
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const done = (action: 'taught' | 'procedure' | 'test_case' | 'dismissed', message?: string) =>
        resolve.mutate({ id: item.id, action }, { onSuccess: () => (message ? toast.success(message) : undefined), onError: fail });

    return (
        <li className="igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <ScoreBadge score={item.score} />
                {item.conversation ? (
                    <Link to={`/w/${workspace.id}/bandeja/${item.conversation.id}`} className="igr:text-support igr:font-medium igr:hover:underline">
                        {item.conversation.contact ?? t('agent.quality.someone')}
                    </Link>
                ) : null}
                {item.topic ? <Badge variant="outline">{item.topic.name}</Badge> : null}
                <Badge variant={item.sentiment === 'negative' ? 'destructive' : 'secondary'}>{t(`agent.quality.sentiment.${item.sentiment}`)}</Badge>
                <span className="igr:ml-auto igr:text-caption igr:text-muted-foreground">{formatDateTime(item.scored_at, workspace.locale)}</span>
            </div>
            {item.reason ? <p className="igr:mt-2 igr:text-support">{item.reason}</p> : null}
            {item.flagged ? (
                <figure className="igr:mt-3 igr:rounded-lg igr:border-l-2 igr:border-destructive/60 igr:bg-muted/60 igr:px-3 igr:py-2">
                    <figcaption className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t(item.flagged.direction === 'in' ? 'agent.experience.flaggedIn' : 'agent.experience.flaggedOut')}</figcaption>
                    <blockquote className="igr:mt-0.5 igr:text-support igr:whitespace-pre-line">{item.flagged.text}</blockquote>
                </figure>
            ) : null}
            {teaching ? (
                <form
                    className="igr:mt-3 igr:space-y-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (rule.trim() === '') return;
                        lesson.mutate(
                            { lesson: rule.trim() },
                            {
                                onSuccess: () => {
                                    setTeaching(false);
                                    done('taught', t('agent.experience.taught'));
                                },
                                onError: fail,
                            },
                        );
                    }}
                >
                    <Label htmlFor={`rule-${item.id}`}>{t('agent.experience.ruleLabel')}</Label>
                    <Textarea id={`rule-${item.id}`} rows={2} maxLength={LESSON_MAX_CHARS} value={rule} onChange={(e) => setRule(e.target.value)} placeholder={t('agent.experience.rulePlaceholder')} autoFocus />
                    <div className="igr:flex igr:gap-2">
                        <Button type="submit" size="sm" loading={lesson.isPending} disabled={rule.trim() === ''}>
                            {t('agent.experience.saveRule')}
                        </Button>
                        <Button type="button" size="sm" variant="ghost" onClick={() => setTeaching(false)}>
                            {t('agent.tests.cancel')}
                        </Button>
                    </div>
                </form>
            ) : (
                <div className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-2">
                    <Button type="button" size="sm" variant="outline" onClick={() => setTeaching(true)}>
                        <GraduationCap aria-hidden />
                        {t('agent.experience.teach')}
                    </Button>
                    {conv ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            loading={toProcedure.isPending}
                            onClick={() => toProcedure.mutate(conv, { onSuccess: () => done('procedure', t('agent.experience.procedureDrafted')), onError: fail })}
                        >
                            <ListChecks aria-hidden />
                            {t('agent.experience.toProcedure')}
                        </Button>
                    ) : null}
                    {conv ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            loading={draft.isPending}
                            onClick={() =>
                                draft.mutate(
                                    { conversation: conv },
                                    {
                                        onSuccess: (r) => setTestCase({ ...emptyCase(), ...r.draft, expect: emptyCase().expect, origin: 'chat', conversation: r.draft.conversation }),
                                        onError: fail,
                                    },
                                )
                            }
                        >
                            <FlaskConical aria-hidden />
                            {t('agent.experience.toTest')}
                        </Button>
                    ) : null}
                    <Button type="button" size="sm" variant="ghost" onClick={() => done('dismissed')} disabled={resolve.isPending}>
                        <X aria-hidden />
                        {t('agent.experience.dismiss')}
                    </Button>
                </div>
            )}
            {testCase ? <TestCaseDialog open onOpenChange={(o) => (o ? null : setTestCase(null))} initial={testCase} onSaved={() => done('test_case', t('agent.experience.testSaved'))} /> : null}
        </li>
    );
}
