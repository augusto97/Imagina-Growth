import { ArrowDown, ArrowUp, ArrowRightLeft, Pause, Play, Plus, Settings2, Trash2, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { Checkbox, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Delayed, Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import {
    AGENT_LIMITS,
    type AgentLookup,
    type AgentRow,
    type AgentStats,
    agentLabel,
    type AgentsResponse,
    agentState,
    type AgentTemplate,
    type AgentTransfer,
    limitError,
    limitState,
    MAIN_AGENT,
    moveItem,
    resolvedShare,
    roleLine,
    rulesSummary,
    templateTitle,
    transferTargets,
} from './agents';
import { useAgents, useAgentStatus, useCreateAgent, useDeleteAgent, useReorderAgents, useTeamForHandoff, useUpdateAgent } from './agentsApi';
import { RoutingCard } from './Routing';
import { SectionHeader, StudioCard } from './Studio';

/*
 * «Agentes» (0.23.0, docs/diseno/varios-agentes.md §2): el principal y los agentes por función, el tope del plan, crear
 * desde una plantilla, pausar, ordenar, borrar, «Pasar a otro agente» y «A quién va cada chat». Lo que se crea o cambia
 * queda en el borrador y se publica con la barra de siempre; pausar y reanudar es al instante.
 */

const STATE_BADGE = { active: 'success', paused: 'warning', new: 'info', deleting: 'destructive' } as const;

export function AgentsSection({ lookup, onConfigure }: { lookup: AgentLookup; onConfigure: (key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useAgents(workspace.id, 'draft');
    const [creating, setCreating] = useState(false);

    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.isPending) {
        return (
            <Delayed>
                <div className="igr:space-y-3" aria-busy>
                    <Skeleton className="igr:h-24 igr:rounded-xl" />
                    <Skeleton className="igr:h-36 igr:rounded-xl" />
                </div>
            </Delayed>
        );
    }
    const data = query.data;
    const limit = limitState(data.limits, data.agents);
    const newButton = (
        <Button type="button" onClick={() => setCreating(true)} disabled={limit.max === 0}>
            <Plus aria-hidden />
            {t('agent.agents.new')}
        </Button>
    );

    return (
        <div className="igr:space-y-5">
            <StaleLine query={query} />
            <SectionHeader section="agentes">{data.agents.length > 0 ? newButton : null}</SectionHeader>
            {data.agents.length === 0 ? (
                limit.max === 0 ? (
                    <EmptyState
                        illustration="plan"
                        title={t('agent.agents.empty.planTitle')}
                        description={t('agent.agents.empty.planBody')}
                        action={
                            <Button asChild variant="brand">
                                <Link to={`/w/${workspace.id}/facturacion`}>{data.limits.upgrade_plan ? t('agent.agents.limit.upgradeTo', { plan: data.limits.upgrade_plan }) : t('agent.agents.limit.seePlans')}</Link>
                            </Button>
                        }
                        steps={[t('agent.agents.empty.step1'), t('agent.agents.empty.step2'), t('agent.agents.empty.step3')]}
                    />
                ) : (
                    <EmptyState
                        illustration="conversations"
                        title={t('agent.agents.empty.title')}
                        description={t('agent.agents.empty.body')}
                        action={newButton}
                        secondary={<p className="igr:text-caption igr:text-muted-foreground">{t('agent.agents.empty.noChange')}</p>}
                        steps={[t('agent.agents.empty.step1'), t('agent.agents.empty.step2'), t('agent.agents.empty.step3')]}
                    />
                )
            ) : (
                <AgentsList data={data} lookup={lookup} onConfigure={onConfigure} />
            )}
            {data.agents.length > 0 ? <RoutingCard data={data} lookup={lookup} /> : null}
            <TemplatesDialog open={creating} onOpenChange={setCreating} data={data} onCreated={(key) => onConfigure(key)} />
        </div>
    );
}

function AgentsList({ data, lookup, onConfigure }: { data: AgentsResponse; lookup: AgentLookup; onConfigure: (key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const limit = limitState(data.limits, data.agents);
    const status = useAgentStatus(workspace.id);
    const reorder = useReorderAgents(workspace.id);
    const remove = useDeleteAgent(workspace.id);
    const [transfer, setTransfer] = useState<AgentRow | null>(null);
    const [deleting, setDeleting] = useState<AgentRow | null>(null);

    const setStatus = (a: AgentRow, action: 'pause' | 'resume') =>
        status.mutate(
            { key: a.key, action },
            {
                onSuccess: () => {
                    const name = agentLabel(a);
                    const undo = () => status.mutate({ key: a.key, action: action === 'pause' ? 'resume' : 'pause' }, { onError: (e) => toast.error(errorMessage(e, t)) });
                    toast.undo(t(action === 'pause' ? 'agent.agents.paused' : 'agent.agents.resumed', { name }), t('agent.agents.undo'), undo);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const move = (i: number, delta: -1 | 1) => reorder.mutate(moveItem(data.agents, i, delta).map((a) => a.key), { onError: (e) => toast.error(errorMessage(e, t)) });

    return (
        <>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-support igr:text-muted-foreground igr:tabular-nums">{t('agent.agents.limit.count', { used: limit.used, max: limit.max })}</p>
                {limit.full ? (
                    <Link to={`/w/${workspace.id}/facturacion`} className="igr:text-support igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                        {data.limits.upgrade_plan ? t('agent.agents.limit.upgradeTo', { plan: data.limits.upgrade_plan }) : t('agent.agents.limit.seePlans')}
                    </Link>
                ) : null}
            </div>
            <ul className="igr:grid igr:gap-3 igr:xl:grid-cols-2" aria-label={t('agent.agents.listLabel')}>
                <li>
                    <article className="igr:flex igr:h-full igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs">
                        <div className="igr:flex igr:items-start igr:gap-3">
                            <AgentAvatar avatar={lookup.main.avatar} />
                            <div className="igr:min-w-0 igr:flex-1">
                                <h3 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                                    {t('agent.agents.main')}
                                    <Badge variant="secondary">{t('agent.agents.mainBadge')}</Badge>
                                </h3>
                                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('agent.agents.mainHelp')}</p>
                            </div>
                        </div>
                        {data.main_stats ? <Stats stats={data.main_stats} /> : null}
                        <div className="igr:mt-auto igr:flex igr:flex-wrap igr:gap-2">
                            <Button type="button" size="sm" variant="outline" onClick={() => onConfigure(MAIN_AGENT)}>
                                <Settings2 aria-hidden />
                                {t('agent.agents.configure')}
                            </Button>
                        </div>
                    </article>
                </li>
                {data.agents.map((a, i) => {
                    const state = agentState(a);
                    const summary = rulesSummary(t, a.key, data.routing, lookup);
                    const busy = (status.isPending && status.variables.key === a.key) || reorder.isPending;
                    return (
                        <li key={a.key}>
                            <article className={cn('igr:flex igr:h-full igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs', state === 'deleting' && 'igr:opacity-60')} aria-label={agentLabel(a)}>
                                <div className="igr:flex igr:items-start igr:gap-3">
                                    <AgentAvatar avatar={a.avatar} />
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <h3 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                                            <span className="igr:min-w-0 igr:break-words">{a.name}</span>
                                            <Badge variant={STATE_BADGE[state]}>{t(`agent.agents.state.${state}`)}</Badge>
                                        </h3>
                                        {/* La función, solo si el nombre no la dice ya («Ventas» · Ventas sobra). */}
                                        {roleLine(t, a) ? <p className="igr:text-caption igr:text-muted-foreground">{roleLine(t, a)}</p> : null}
                                        {a.description ? <p className="igr:mt-1 igr:line-clamp-2 igr:text-support igr:text-muted-foreground">{a.description}</p> : null}
                                    </div>
                                    <div className="igr:flex igr:shrink-0">
                                        <Button type="button" size="icon" variant="ghost" aria-label={t('agent.agents.moveUp', { name: a.name })} disabled={i === 0 || busy} onClick={() => move(i, -1)}>
                                            <ArrowUp aria-hidden />
                                        </Button>
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="ghost"
                                            aria-label={t('agent.agents.moveDown', { name: a.name })}
                                            disabled={i === data.agents.length - 1 || busy}
                                            onClick={() => move(i, 1)}
                                        >
                                            <ArrowDown aria-hidden />
                                        </Button>
                                    </div>
                                </div>
                                <p className="igr:text-support">
                                    <span className="igr:font-medium">{t('agent.agents.attends')}</span>{' '}
                                    {summary.length > 0 ? summary.join(' · ') : <span className="igr:text-muted-foreground">{t('agent.agents.noRules')}</span>}
                                </p>
                                <Stats stats={a.stats_30d} />
                                <div className="igr:mt-auto igr:flex igr:flex-wrap igr:gap-2">
                                    <Button type="button" size="sm" variant="outline" onClick={() => onConfigure(a.key)} disabled={state === 'deleting'}>
                                        <Settings2 aria-hidden />
                                        {t('agent.agents.configure')}
                                    </Button>
                                    <Button type="button" size="sm" variant="ghost" onClick={() => setTransfer(a)} disabled={state === 'deleting'}>
                                        <ArrowRightLeft aria-hidden />
                                        {t('agent.agents.transfer.open')}
                                    </Button>
                                    {state === 'active' || state === 'paused' ? (
                                        <Button type="button" size="sm" variant="ghost" loading={busy && status.isPending} onClick={() => setStatus(a, a.status === 'paused' ? 'resume' : 'pause')}>
                                            {a.status === 'paused' ? <Play aria-hidden /> : <Pause aria-hidden />}
                                            {t(a.status === 'paused' ? 'agent.agents.resume' : 'agent.agents.pause')}
                                        </Button>
                                    ) : null}
                                    {state !== 'deleting' ? (
                                        <Button type="button" size="sm" variant="ghost" className="igr:text-destructive" onClick={() => setDeleting(a)}>
                                            <Trash2 aria-hidden />
                                            {t('agent.agents.delete')}
                                        </Button>
                                    ) : null}
                                </div>
                            </article>
                        </li>
                    );
                })}
            </ul>
            {transfer ? <TransferSheet key={transfer.key} agent={transfer} data={data} lookup={lookup} onClose={() => setTransfer(null)} /> : null}
            {deleting ? (
                <ConfirmDialog
                    open
                    onOpenChange={(o) => (!o ? setDeleting(null) : undefined)}
                    tone="danger"
                    title={t('agent.agents.deleteTitle', { name: agentLabel(deleting) })}
                    description={t(deleting.is_new ? 'agent.agents.deleteNew' : 'agent.agents.deletePublished')}
                    confirmLabel={t('agent.agents.delete')}
                    loading={remove.isPending}
                    onConfirm={() =>
                        remove.mutate(deleting.key, {
                            onSuccess: () => {
                                toast.success(t(deleting.is_new ? 'agent.agents.deletedNew' : 'agent.agents.deleted', { name: agentLabel(deleting) }));
                                setDeleting(null);
                            },
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                />
            ) : null}
        </>
    );
}

function AgentAvatar({ avatar }: { avatar: string | null }) {
    return (
        <span className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-xl igr:bg-brand-soft igr:text-xl" aria-hidden>
            {avatar?.trim() || '🤖'}
        </span>
    );
}

/** Las cifras de 30 días de un agente (el principal incluido): chats, resueltos sin tu equipo y ventas. */
function Stats({ stats }: { stats: AgentStats }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const share = resolvedShare(stats);
    return (
        <dl className="igr:grid igr:grid-cols-3 igr:gap-2 igr:rounded-lg igr:bg-muted/40 igr:p-2.5 igr:text-center" aria-label={t('agent.agents.statsLabel')}>
            <Stat label={t('agent.agents.stats.chats')} value={formatNumber(stats.chats, workspace.locale)} />
            <Stat label={t('agent.agents.stats.resolved')} value={share === null ? '—' : formatPercent(share, workspace.locale)} />
            <Stat label={t('agent.agents.stats.sales')} value={formatMoney(stats.revenue, workspace.currency, workspace.locale)} />
        </dl>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <div className="igr:min-w-0">
            <dt className="igr:truncate igr:text-caption igr:text-muted-foreground">{label}</dt>
            <dd className="igr:truncate igr:text-support igr:font-semibold igr:tabular-nums">{value}</dd>
        </div>
    );
}

/** «Nuevo agente»: desde una plantilla; con el tope lleno, el plan que da más. */
function TemplatesDialog({ open, onOpenChange, data, onCreated }: { open: boolean; onOpenChange: (o: boolean) => void; data: AgentsResponse; onCreated: (key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateAgent(workspace.id);
    const [limitHit, setLimitHit] = useState<{ plan: string | null; message: string | null } | null>(null);
    const limit = limitState(data.limits, data.agents);
    const full = limit.full || limitHit !== null;
    const plan = limitHit?.plan ?? data.limits.upgrade_plan;
    const pick = (tpl: AgentTemplate) =>
        create.mutate(
            { template: tpl.role },
            {
                onSuccess: (res) => {
                    onOpenChange(false);
                    const name = res?.agent?.name ?? tpl.name;
                    toast.success(t('agent.agents.created', { name: `${tpl.avatar ?? '🤖'} ${name}` }), t('agent.agents.createdHelp'));
                    if (res?.agent?.key) onCreated(res.agent.key);
                },
                onError: (e) => {
                    const hit = limitError(e);
                    if (hit) setLimitHit({ plan: hit.upgrade_plan, message: hit.message });
                    toast.error(hit?.message ?? errorMessage(e, t));
                },
            },
        );
    return (
        <Dialog
            open={open}
            onOpenChange={(o) => {
                if (!o) setLimitHit(null);
                onOpenChange(o);
            }}
        >
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('agent.agents.templates.title')}</DialogTitle>
                    <DialogDescription>{t('agent.agents.templates.help')}</DialogDescription>
                </DialogHeader>
                {full ? (
                    <Callout
                        tone="warning"
                        icon={TriangleAlert}
                        title={t('agent.agents.limit.full', { max: limit.max })}
                        action={
                            <Button asChild size="sm" variant="brand">
                                <Link to={`/w/${workspace.id}/facturacion`}>{plan ? t('agent.agents.limit.upgradeTo', { plan }) : t('agent.agents.limit.seePlans')}</Link>
                            </Button>
                        }
                    >
                        {limitHit?.message ?? t('agent.agents.limit.fullHelp')}
                    </Callout>
                ) : null}
                <ul className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                    {data.templates.map((tpl) => (
                        <li key={tpl.role}>
                            <button
                                type="button"
                                disabled={!tpl.available || full || create.isPending}
                                onClick={() => pick(tpl)}
                                className="igr:flex igr:h-full igr:w-full igr:items-start igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:text-left igr:outline-none igr:transition-colors igr:hover:bg-accent/50 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:cursor-not-allowed igr:disabled:opacity-60 igr:disabled:hover:bg-card"
                            >
                                <span className="igr:text-2xl" aria-hidden>
                                    {tpl.avatar ?? '🤖'}
                                </span>
                                <span className="igr:min-w-0">
                                    <span className="igr:block igr:text-support igr:font-semibold">{templateTitle(t, tpl)}</span>
                                    {tpl.description ? <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{tpl.description}</span> : null}
                                    {!tpl.available && tpl.reason ? <span className="igr:mt-1 igr:block igr:text-caption igr:font-medium igr:text-warning">{tpl.reason}</span> : null}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
                {data.templates.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('agent.agents.templates.none')}</p> : null}
                <p className="igr:pt-1 igr:text-caption igr:text-muted-foreground">{t('agent.agents.templates.draft')}</p>
            </DialogContent>
        </Dialog>
    );
}

/** «Pasar a otro agente» y a quién del equipo asigna cuando pasa el chat a una persona. */
function TransferSheet({ agent, data, lookup, onClose }: { agent: AgentRow; data: AgentsResponse; lookup: AgentLookup; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateAgent(workspace.id);
    const team = useTeamForHandoff(workspace.id);
    const [transfer, setTransfer] = useState<AgentTransfer>(agent.transfer);
    const [assignees, setAssignees] = useState<string[]>(agent.handoff_assignees);
    const targets = transferTargets(agent.key, data.agents);
    const name = (key: string) => (key === MAIN_AGENT ? agentLabel(lookup.main) : agentLabel(data.agents.find((a) => a.key === key) ?? { name: key, avatar: null }));
    const people = team.data?.data ?? [];
    const tooLong = (transfer.when ?? '').length > AGENT_LIMITS.transferWhen;
    const save = () =>
        update.mutate(
            { key: agent.key, input: { transfer: { enabled: transfer.enabled, to: transfer.to, when: transfer.when?.trim() || null }, handoff_assignees: assignees } },
            {
                onSuccess: () => {
                    toast.success(t('agent.agents.saved', { name: agentLabel(agent) }));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <Sheet open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-lg">
                <SheetHeader>
                    <SheetTitle>{t('agent.agents.transfer.title', { name: agentLabel(agent) })}</SheetTitle>
                    <SheetDescription>{t('agent.agents.transfer.help')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-5">
                    <StudioCard>
                        <Switch checked={transfer.enabled} onCheckedChange={(enabled) => setTransfer((x) => ({ ...x, enabled }))} label={t('agent.agents.transfer.enabled')} description={t('agent.agents.transfer.enabledHelp')} />
                        <fieldset disabled={!transfer.enabled} className="igr:space-y-4 igr:disabled:opacity-60">
                            <div>
                                <p className="igr:text-support igr:font-medium">{t('agent.agents.transfer.to')}</p>
                                <label className="igr:mt-2 igr:flex igr:items-center igr:gap-2 igr:text-support">
                                    <input type="radio" name="transfer-to" className="igr:accent-primary" checked={transfer.to === null} onChange={() => setTransfer((x) => ({ ...x, to: null }))} />
                                    {t('agent.agents.transfer.toAll')}
                                </label>
                                <label className="igr:mt-1.5 igr:flex igr:items-center igr:gap-2 igr:text-support">
                                    <input type="radio" name="transfer-to" className="igr:accent-primary" checked={transfer.to !== null} onChange={() => setTransfer((x) => ({ ...x, to: x.to ?? [...targets] }))} />
                                    {t('agent.agents.transfer.toSome')}
                                </label>
                                {transfer.to !== null ? (
                                    <div className="igr:mt-2 igr:space-y-1.5 igr:pl-6">
                                        {targets.map((key) => (
                                            <label key={key} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                                <Checkbox
                                                    checked={(transfer.to ?? []).includes(key)}
                                                    onChange={(e) => setTransfer((x) => ({ ...x, to: e.target.checked ? [...(x.to ?? []), key] : (x.to ?? []).filter((k) => k !== key) }))}
                                                />
                                                {name(key)}
                                            </label>
                                        ))}
                                    </div>
                                ) : null}
                            </div>
                            <div>
                                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                    <Label htmlFor="transfer-when">{t('agent.agents.transfer.when')}</Label>
                                    <span className={cn('igr:text-caption igr:tabular-nums', tooLong ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                                        {t('agent.procedures.count', { count: (transfer.when ?? '').length, max: AGENT_LIMITS.transferWhen })}
                                    </span>
                                </div>
                                <Textarea
                                    id="transfer-when"
                                    className="igr:mt-1.5"
                                    rows={3}
                                    value={transfer.when ?? ''}
                                    placeholder={t('agent.agents.transfer.whenPlaceholder')}
                                    onChange={(e) => setTransfer((x) => ({ ...x, when: e.target.value }))}
                                />
                                <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('agent.agents.transfer.whenHelp')}</p>
                            </div>
                        </fieldset>
                    </StudioCard>
                    <StudioCard title={t('agent.agents.transfer.teamTitle')} description={t('agent.agents.transfer.teamHelp')}>
                        {team.isPending ? <Skeleton className="igr:h-16" /> : null}
                        {people.length === 0 && !team.isPending ? <p className="igr:text-support igr:text-muted-foreground">{t('agent.agents.transfer.noTeam')}</p> : null}
                        <div className="igr:space-y-1.5">
                            {people.map((p) => {
                                const on = assignees.includes(p.id);
                                return (
                                    <label key={p.id} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                        <Checkbox
                                            checked={on}
                                            disabled={!on && assignees.length >= AGENT_LIMITS.assignees}
                                            onChange={(e) => setAssignees((list) => (e.target.checked ? [...list, p.id] : list.filter((x) => x !== p.id)))}
                                        />
                                        {p.name}
                                    </label>
                                );
                            })}
                        </div>
                        <p className="igr:text-caption igr:text-muted-foreground">{assignees.length === 0 ? t('agent.agents.transfer.teamAll') : t('agent.agents.transfer.teamSome', { count: assignees.length })}</p>
                    </StudioCard>
                </SheetBody>
                <SheetFooter className="igr:flex-wrap igr:gap-2">
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('agent.agents.cancel')}
                    </Button>
                    <Button type="button" onClick={save} loading={update.isPending} disabled={tooLong || (transfer.enabled && transfer.to !== null && transfer.to.length === 0)}>
                        {t('agent.agents.save')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
