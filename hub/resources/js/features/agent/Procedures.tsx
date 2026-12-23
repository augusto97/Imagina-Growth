import { Check, CircleDot, FlaskConical, Hand, LayoutTemplate, ListChecks, Plus, Search, ShoppingCart, Sparkles, Trash2, Undo2, Wand2, X } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { FieldGroup } from '@/components/ui/field-group';
import { BoxFold } from '@/components/ui/fold';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import {
    ALWAYS,
    type AgentConditions,
    type AgentProcedure,
    CHANNELS,
    conditionText,
    CUSTOMERS,
    filterProcedures,
    HOURS,
    placeholdersIn,
    PROCEDURE_LIMITS,
    type ProcedureFilter,
    type ProcedureInput,
    procedurePayload,
    procedureProblem,
    SOURCES,
} from './procedures';
import {
    useAcceptProcedure,
    useDeleteProcedure,
    useDismissProcedure,
    useProcedureFromTemplate,
    useProcedures,
    useProcedureStatus,
    useProcedureSuggestions,
    useProcedureTemplates,
    useRestoreProcedure,
    useSaveProcedure,
    useSuggestProcedures,
} from './proceduresApi';
import { useActionTools } from './Actions';
import { agentKeys } from './api';
import { ConflictDialog } from './ConflictDialog';
import { agentBadge, agentLabel, type AgentLookup, MAIN_AGENT, procedureAgentsText, procedureForAgent } from './agents';
import { StudioCard } from './Studio';

/*
 * Procedimientos del agente (0.17.0, inteligencia.md §6.14, modulos.md M11): lo que hace en una situación concreta,
 * escrito como «Cuando… / Haz… / Cuidado con… / Pásalo a una persona si…». El agente ve el nombre y el «cuando» de cada
 * uno y abre los pasos solo si hacen falta (open_procedure). Todo se edita en el borrador y llega a los chats al publicar.
 */

const FILTERS: readonly ProcedureFilter[] = ['all', 'active', 'off', 'pending'];

/** «Lo que sabe» → «Procedimientos»: la lista con búsqueda y estado, las plantillas, «Sugerir con IA» y el editor lateral. */
export function ProceduresPart({
    onTest,
    agent,
    lookup,
}: {
    onTest: (id: string) => void;
    /** Con varios agentes (0.23.0): los procedimientos que usa este agente (los de todos también) y a quién se le asigna uno nuevo. */
    agent?: string;
    lookup?: AgentLookup;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useProcedures(workspace.id);
    const status = useProcedureStatus(workspace.id);
    const suggest = useSuggestProcedures(workspace.id);
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<ProcedureFilter>('all');
    const [editing, setEditing] = useState<AgentProcedure | 'new' | null>(null);
    const [templates, setTemplates] = useState(false);

    if (blockedByError(list)) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (list.isPending) {
        return (
            <div className="igr:space-y-3">
                <Skeleton className="igr:h-24 igr:rounded-xl" />
                <Skeleton className="igr:h-20 igr:rounded-xl" />
                <Skeleton className="igr:h-20 igr:rounded-xl" />
            </div>
        );
    }
    const data = list.data;
    const mine = agent !== undefined ? data.procedures.filter((p) => procedureForAgent(p.agents, agent)) : data.procedures;
    const rows = filterProcedures(mine, query, filter);
    const counts: Record<ProcedureFilter, number> = {
        all: mine.length,
        active: mine.filter((p) => p.status === 'active').length,
        off: mine.filter((p) => p.status === 'off').length,
        pending: mine.filter((p) => p.pending !== null).length,
    };
    const agentName = agent !== undefined && lookup ? agentLabel(agentBadge(agent, lookup)) : null;
    const none = mine.length === 0;
    // La última vez que se pidió, la IA no encontró nada que proponer (o falló).
    const suggested = data.suggest_result !== null && !data.suggesting && data.suggestions === 0;
    const askAi = () =>
        suggest.mutate(undefined, {
            onSuccess: () => toast.success(t('agent.procedures.suggestQueued')),
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    const create = (variant: 'default' | 'outline') => (
        <Button type="button" variant={variant} onClick={() => setEditing('new')}>
            <Plus aria-hidden />
            {t('agent.procedures.new')}
        </Button>
    );
    const fromTemplate = (variant: 'default' | 'outline') => (
        <Button type="button" variant={variant} onClick={() => setTemplates(true)}>
            <LayoutTemplate aria-hidden />
            {t('agent.procedures.fromTemplate')}
        </Button>
    );
    // Sin IA no hay quien los proponga: no se ofrece apagado.
    const propose = data.ai_available ? (
        <Button type="button" variant="outline" onClick={askAi} loading={suggest.isPending || data.suggesting}>
            <Sparkles aria-hidden />
            {data.suggesting ? t('agent.procedures.suggesting') : t('agent.procedures.suggest')}
        </Button>
    ) : null;
    const setStatus = (p: AgentProcedure, next: boolean) =>
        status.mutate({ id: p.id, status: next ? 'active' : 'off' }, { onError: (e) => toast.error(isApiError(e, 'validation') ? (Object.values(e.fieldErrors)[0] ?? errorMessage(e, t)) : errorMessage(e, t)) });

    return (
        <div className="igr:space-y-4">
            <StaleLine query={list} />
            {/* Sin procedimientos ni nada que contar, solo el vacío, que dice cómo empezar (0.84.0). */}
            {none && !agentName && data.suggestions === 0 && !suggested ? null : (
                <StudioCard title={t('agent.procedures.title')} description={t('agent.procedures.help')}>
                    {none ? null : (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            {data.can_manage ? (
                                <>
                                    {create('default')}
                                    {fromTemplate('outline')}
                                    {propose}
                                </>
                            ) : null}
                            <span className="igr:ml-auto igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                {t('agent.procedures.usage', { active: data.usage.active, maxActive: data.usage.max_active, count: data.usage.count, max: data.usage.max })}
                            </span>
                        </div>
                    )}
                    {agentName ? <p className="igr:text-caption igr:text-muted-foreground">{t('agent.agents.proceduresOf', { name: agentName })}</p> : null}
                    {data.suggestions > 0 ? (
                        <Callout tone="brand" icon={Wand2} title={t('agent.procedures.suggestionsWaiting', { count: data.suggestions })}>
                            {t('agent.procedures.suggestionsWhere')}
                        </Callout>
                    ) : null}
                    {suggested && data.suggest_result ? (
                        <p className="igr:text-caption igr:text-muted-foreground">{data.suggest_result.failed ? t('agent.procedures.suggestFailed') : t('agent.procedures.suggestNone')}</p>
                    ) : null}
                </StudioCard>
            )}

            {mine.length === 0 ? (
                <EmptyState
                    illustration="strategies"
                    title={t('agent.procedures.emptyTitle')}
                    description={t('agent.procedures.emptyBody')}
                    action={data.can_manage ? fromTemplate('default') : undefined}
                    secondary={
                        data.can_manage ? (
                            <>
                                {create('outline')}
                                {propose}
                            </>
                        ) : undefined
                    }
                />
            ) : (
                <>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                        <div className="igr:relative igr:w-full igr:sm:w-72">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input className="igr:pl-8" value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('agent.procedures.search')} aria-label={t('agent.procedures.search')} />
                        </div>
                        <ChipGroup label={t('agent.procedures.filterLabel')} scroll>
                            {FILTERS.map((f) => (
                                <Chip key={f} pressed={filter === f} count={counts[f] > 0 ? counts[f] : undefined} onClick={() => setFilter(f)}>
                                    {t(`agent.procedures.filters.${f}`)}
                                </Chip>
                            ))}
                        </ChipGroup>
                    </div>
                    {rows.length === 0 ? <p className="igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.procedures.noMatch')}</p> : null}
                    <ul className="igr:grid igr:gap-3 igr:xl:grid-cols-2">
                        {rows.map((p) => (
                            <li key={p.id}>
                                <ProcedureCard
                                    p={p}
                                    days={data.stats_days}
                                    canManage={data.can_manage}
                                    busy={status.isPending && status.variables.id === p.id}
                                    onOpen={() => setEditing(p)}
                                    onStatus={(v) => setStatus(p, v)}
                                    onTest={() => onTest(p.id)}
                                    agentsText={lookup ? procedureAgentsText(t, p.agents, lookup) : null}
                                />
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {editing !== null ? (
                <ProcedureSheet
                    procedure={editing === 'new' ? null : editing}
                    tools={data.tools}
                    canManage={data.can_manage}
                    onClose={() => setEditing(null)}
                    onTest={onTest}
                    agents={lookup ? { lookup, start: agent === undefined || agent === MAIN_AGENT ? null : [agent] } : undefined}
                />
            ) : null}
            <TemplatesDialog open={templates} onOpenChange={setTemplates} onAdded={(p) => setEditing(p)} />
        </div>
    );
}

function PendingBadge({ pending }: { pending: AgentProcedure['pending'] }) {
    const { t } = useTranslation();
    if (pending === null) return null;
    return <Badge variant={pending === 'removed' ? 'destructive' : 'warning'}>{t(`agent.procedures.pending.${pending}`)}</Badge>;
}

function ProcedureCard({
    p,
    days,
    canManage,
    busy,
    onOpen,
    onStatus,
    onTest,
    agentsText = null,
}: {
    p: AgentProcedure;
    days: number;
    canManage: boolean;
    busy: boolean;
    onOpen: () => void;
    onStatus: (v: boolean) => void;
    onTest: () => void;
    /** Qué agentes lo usan (0.23.0), solo con varios agentes. */
    agentsText?: string | null;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const removed = p.pending === 'removed';
    return (
        <article className={cn('igr:flex igr:h-full igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:transition-colors', removed && 'igr:opacity-60')}>
            <div className="igr:flex igr:items-start igr:gap-3">
                <button type="button" onClick={onOpen} className="igr:min-w-0 igr:flex-1 igr:text-left igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:rounded-md">
                    <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        <span className="igr:text-body igr:font-semibold">{p.name}</span>
                        <PendingBadge pending={p.pending} />
                        {p.placeholders.length > 0 ? <Badge variant="warning">{t('agent.procedures.toComplete')}</Badge> : null}
                    </span>
                    <span className="igr:mt-1 igr:line-clamp-2 igr:block igr:text-support igr:text-muted-foreground">
                        <span className="igr:font-medium igr:text-foreground">{t('agent.procedures.when')}</span> {p.trigger}
                    </span>
                </button>
                <Switch checked={p.status === 'active'} onCheckedChange={onStatus} disabled={!canManage || busy || removed} label={t(p.status === 'active' ? 'agent.procedures.active' : 'agent.procedures.off')} />
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                {p.condition_text !== '' ? <Badge variant="outline">{p.condition_text}</Badge> : <Badge variant="outline">{t('agent.procedures.always')}</Badge>}
                {p.origin !== 'own' ? <Badge variant="secondary">{t(`agent.procedures.origin.${p.origin}`)}</Badge> : null}
                {agentsText ? <Badge variant="brand">{agentsText}</Badge> : null}
                {p.live ? (
                    <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-success">
                        <CircleDot className="igr:size-3" aria-hidden />
                        {t('agent.procedures.live')}
                    </span>
                ) : null}
            </div>
            <dl className="igr:mt-auto igr:grid igr:grid-cols-3 igr:gap-2 igr:rounded-lg igr:bg-muted/40 igr:p-2.5 igr:text-center" aria-label={t('agent.procedures.statsLabel', { days })}>
                <Stat icon={ListChecks} label={t('agent.procedures.stats.chats')} value={formatNumber(p.stats.chats, workspace.locale)} />
                <Stat icon={Hand} label={t('agent.procedures.stats.handoffs')} value={formatNumber(p.stats.handoffs, workspace.locale)} />
                <Stat
                    icon={ShoppingCart}
                    label={t('agent.procedures.stats.sales', { count: p.stats.orders })}
                    value={p.stats.orders > 0 ? formatMoney(p.stats.revenue, workspace.currency, workspace.locale) : formatNumber(0, workspace.locale)}
                />
            </dl>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="button" size="sm" variant="outline" onClick={onOpen}>
                    {t(canManage ? 'agent.procedures.edit' : 'agent.procedures.view')}
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={onTest} disabled={removed}>
                    <FlaskConical aria-hidden />
                    {t('agent.procedures.test')}
                </Button>
            </div>
        </article>
    );
}

function Stat({ icon: Icon, label, value }: { icon: typeof Hand; label: string; value: ReactNode }) {
    return (
        <div className="igr:min-w-0">
            <dt className="igr:flex igr:items-center igr:justify-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                <Icon className="igr:size-3" aria-hidden />
                <span className="igr:truncate">{label}</span>
            </dt>
            <dd className="igr:text-support igr:font-semibold igr:tabular-nums">{value}</dd>
        </div>
    );
}

/** Cuándo aplica (una sección o un procedimiento): horario, cliente, de dónde llega y canales. */
export function ConditionsFields({ value, onChange, idPrefix }: { value: AgentConditions; onChange: (c: AgentConditions) => void; idPrefix: string }) {
    const { t } = useTranslation();
    const toggleChannel = (ch: (typeof CHANNELS)[number], on: boolean) =>
        onChange({ ...value, channels: on ? [...new Set([...value.channels, ch])] : value.channels.filter((c) => c !== ch) });
    return (
        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
            <div>
                <Label htmlFor={`${idPrefix}-hours`}>{t('agent.conditions.hoursLabel')}</Label>
                <Select id={`${idPrefix}-hours`} className="igr:mt-1.5" value={value.hours} onChange={(e) => onChange({ ...value, hours: e.target.value as AgentConditions['hours'] })}>
                    {HOURS.map((h) => (
                        <option key={h} value={h}>
                            {t(`agent.conditions.hoursOptions.${h}`)}
                        </option>
                    ))}
                </Select>
            </div>
            <div>
                <Label htmlFor={`${idPrefix}-customer`}>{t('agent.conditions.customerLabel')}</Label>
                <Select id={`${idPrefix}-customer`} className="igr:mt-1.5" value={value.customer} onChange={(e) => onChange({ ...value, customer: e.target.value as AgentConditions['customer'] })}>
                    {CUSTOMERS.map((c) => (
                        <option key={c} value={c}>
                            {t(`agent.conditions.customerOptions.${c}`)}
                        </option>
                    ))}
                </Select>
            </div>
            <div>
                <Label htmlFor={`${idPrefix}-source`}>{t('agent.conditions.sourceLabel')}</Label>
                <Select id={`${idPrefix}-source`} className="igr:mt-1.5" value={value.source} onChange={(e) => onChange({ ...value, source: e.target.value as AgentConditions['source'] })}>
                    {SOURCES.map((s) => (
                        <option key={s} value={s}>
                            {t(`agent.conditions.sourceOptions.${s}`)}
                        </option>
                    ))}
                </Select>
            </div>
            <fieldset className="igr:sm:col-span-3">
                <legend className="igr:text-support igr:font-medium">{t('agent.conditions.channelsLabel')}</legend>
                <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-2">
                    {CHANNELS.map((ch) => (
                        <label key={ch} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <Checkbox checked={value.channels.includes(ch)} onChange={(e) => toggleChannel(ch, e.target.checked)} />
                            {t(`agent.page.channel.${ch}`)}
                        </label>
                    ))}
                </div>
                <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('agent.conditions.channelsHelp')}</p>
            </fieldset>
        </div>
    );
}

function emptyInput(): ProcedureInput {
    return { name: '', trigger: '', steps: '', cautions: '', handoff: '', example: '', tools: [], conditions: { ...ALWAYS } };
}

function inputOf(p: AgentProcedure): ProcedureInput {
    return { name: p.name, trigger: p.trigger, steps: p.steps, cautions: p.cautions ?? '', handoff: p.handoff ?? '', example: p.example ?? '', tools: p.tools, conditions: p.conditions };
}

/** «Qué agentes lo usan» (0.23.0): todos o algunos (el principal incluido). */
function AgentsField({ value, onChange, lookup, disabled }: { value: string[] | null; onChange: (v: string[] | null) => void; lookup: AgentLookup; disabled?: boolean }) {
    const { t } = useTranslation();
    const all: { key: string; label: string }[] = [
        { key: MAIN_AGENT, label: agentLabel({ name: t('agent.agents.main'), avatar: lookup.main.avatar }) },
        ...lookup.agents.map((a) => ({ key: a.key, label: agentLabel(a) })),
    ];
    return (
        <FieldGroup title={t('agent.agents.procedureAgents')} disabled={disabled} contentClassName="igr:space-y-0">
            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                <input type="radio" name="proc-agents" className="igr:accent-primary" checked={value === null} onChange={() => onChange(null)} />
                {t('agent.agents.procedureAll')}
            </label>
            <label className="igr:mt-1.5 igr:flex igr:items-center igr:gap-2 igr:text-support">
                <input type="radio" name="proc-agents" className="igr:accent-primary" checked={value !== null} onChange={() => onChange(value ?? [MAIN_AGENT])} />
                {t('agent.agents.procedureSome')}
            </label>
            {value !== null ? (
                <div className="igr:mt-2 igr:space-y-1.5 igr:pl-6">
                    {all.map((a) => (
                        <label key={a.key} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <Checkbox checked={value.includes(a.key)} onChange={(e) => onChange(e.target.checked ? [...value, a.key] : value.filter((k) => k !== a.key))} />
                            {a.label}
                        </label>
                    ))}
                </div>
            ) : null}
            <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t('agent.agents.procedureAgentsHelp')}</p>
        </FieldGroup>
    );
}

/** Los campos de un procedimiento en el orden en que se piensa: cuándo, qué hacer, con qué cuidado y cuándo pasarlo. */
function ProcedureFields({ value, onChange, tools, disabled, errors }: { value: ProcedureInput; onChange: (v: ProcedureInput) => void; tools: string[]; disabled?: boolean; errors?: Record<string, string> }) {
    const { t } = useTranslation();
    // Las herramientas de siempre y las acciones activas (0.22.0), con el nombre que les puso el dueño.
    const toolPicker = useActionTools(tools);
    const set = (patch: Partial<ProcedureInput>) => onChange({ ...value, ...patch });
    const counter = (text: string | null | undefined, max: number) => (
        <span className={cn('igr:text-caption igr:tabular-nums', (text ?? '').length > max ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
            {t('agent.procedures.count', { count: (text ?? '').length, max })}
        </span>
    );
    const field = (key: 'trigger' | 'steps' | 'cautions' | 'handoff' | 'example', rows: number) => (
        <div>
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <Label htmlFor={`proc-${key}`}>{t(`agent.procedures.fields.${key}`)}</Label>
                {counter(value[key], PROCEDURE_LIMITS[key])}
            </div>
            <Textarea
                id={`proc-${key}`}
                className="igr:mt-1.5"
                rows={rows}
                value={value[key] ?? ''}
                disabled={disabled}
                placeholder={t(`agent.procedures.placeholders.${key}`)}
                onChange={(e) => set({ [key]: e.target.value })}
            />
            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t(`agent.procedures.fieldHelp.${key}`)}</p>
            {errors?.[key] ? <p className="igr:mt-1 igr:text-caption igr:text-destructive">{errors[key]}</p> : null}
        </div>
    );
    return (
        <div className="igr:space-y-4">
            <div>
                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                    <Label htmlFor="proc-name">{t('agent.procedures.fields.name')}</Label>
                    {counter(value.name, PROCEDURE_LIMITS.name)}
                </div>
                <Input id="proc-name" className="igr:mt-1.5" value={value.name} disabled={disabled} placeholder={t('agent.procedures.placeholders.name')} onChange={(e) => set({ name: e.target.value })} />
                {errors?.name ? <p className="igr:mt-1 igr:text-caption igr:text-destructive">{errors.name}</p> : null}
            </div>
            {field('trigger', 2)}
            {field('steps', 7)}
            {field('cautions', 3)}
            {field('handoff', 2)}
            <BoxFold className="igr:bg-transparent" label={t('agent.procedures.more')} bodyClassName="igr:space-y-4">
                {field('example', 2)}
                {toolPicker.options.length > 0 ? (
                    <fieldset>
                        <legend className="igr:text-support igr:font-medium">{t('agent.procedures.fields.tools')}</legend>
                        <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-1.5">
                            {toolPicker.options.map((tool) => {
                                const on = (value.tools ?? []).includes(tool);
                                return (
                                    <Chip
                                        key={tool}
                                        pressed={on}
                                        disabled={disabled}
                                        onClick={() => set({ tools: on ? (value.tools ?? []).filter((x) => x !== tool) : [...(value.tools ?? []), tool] })}
                                    >
                                        {toolPicker.label(tool)}
                                    </Chip>
                                );
                            })}
                        </div>
                        <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('agent.procedures.fieldHelp.tools')}</p>
                    </fieldset>
                ) : null}
                <div>
                    <p className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.procedures.fields.conditions')}</p>
                    <ConditionsFields idPrefix="proc" value={value.conditions ?? ALWAYS} onChange={(c) => set({ conditions: c })} />
                </div>
            </BoxFold>
        </div>
    );
}

/** El editor lateral: crear o cambiar (en el borrador), probarlo, borrarlo o recuperarlo. */
function ProcedureSheet({
    procedure,
    tools,
    canManage,
    onClose,
    onTest,
    agents,
}: {
    procedure: AgentProcedure | null;
    tools: string[];
    canManage: boolean;
    onClose: () => void;
    onTest: (id: string) => void;
    /** Con varios agentes (0.23.0): quién lo usa; uno nuevo desde la página de un agente es solo de ese agente. */
    agents?: { lookup: AgentLookup; start: string[] | null };
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const save = useSaveProcedure(workspace.id);
    const remove = useDeleteProcedure(workspace.id);
    const restore = useRestoreProcedure(workspace.id);
    const [value, setValue] = useState<ProcedureInput>(() => {
        const base = procedure ? inputOf(procedure) : emptyInput();
        if (!agents) return base;
        return { ...base, agents: procedure ? (procedure.agents ?? null) : agents.start };
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [confirm, setConfirm] = useState(false);
    const [conflict, setConflict] = useState<{ then?: (p: AgentProcedure) => void } | null>(null);
    const [current, setCurrent] = useState<AgentProcedure | null>(procedure);
    const problem = procedureProblem(value) ?? (Array.isArray(value.agents) && value.agents.length === 0 ? 'agents' : null);
    const placeholders = placeholdersIn(`${value.name} ${value.trigger} ${value.steps} ${value.cautions ?? ''} ${value.handoff ?? ''}`);
    const removed = current?.pending === 'removed';

    const submit = (then?: (p: AgentProcedure) => void, overwrite = false) => {
        setErrors({});
        save.mutate(
            { id: current?.id, input: procedurePayload(current ? value : { ...value, status: 'active' }), seen: overwrite ? null : current?.updated_at },
            {
                onSuccess: (r) => {
                    setConflict(null);
                    setCurrent(r.procedure);
                    toast.success(t('agent.procedures.saved'));
                    if (then) then(r.procedure);
                    else onClose();
                },
                onError: (e) => {
                    if (isApiError(e, 'draft_conflict')) return setConflict({ then });
                    setConflict(null);
                    if (isApiError(e, 'validation')) setErrors(e.fieldErrors);
                    toast.error(errorMessage(e, t));
                },
            },
        );
    };

    return (
        <Sheet open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <ConflictDialog
                fields={conflict && current ? [current.name] : null}
                whole
                saving={save.isPending}
                onClose={() => setConflict(null)}
                onKeepMine={() => submit(conflict?.then, true)}
                onTakeTheirs={() => {
                    void qc.invalidateQueries({ queryKey: agentKeys.all(workspace.id) });
                    onClose();
                }}
            />
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        {current ? current.name : t('agent.procedures.newTitle')}
                        {current ? <PendingBadge pending={current.pending} /> : null}
                    </SheetTitle>
                    <SheetDescription>{t('agent.procedures.sheetHelp')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-4">
                    {removed ? (
                        <Callout tone="warning" title={t('agent.procedures.removedTitle')}>
                            {t('agent.procedures.removedBody')}
                        </Callout>
                    ) : null}
                    {placeholders.length > 0 ? (
                        <Callout tone="warning" title={t('agent.procedures.placeholdersTitle')}>
                            {t('agent.procedures.placeholdersBody', { list: placeholders.join(', ') })}
                        </Callout>
                    ) : null}
                    <ProcedureFields value={value} onChange={setValue} tools={tools} disabled={!canManage || removed} errors={errors} />
                    {agents && value.agents !== undefined ? (
                        <AgentsField value={value.agents} onChange={(next) => setValue((v) => ({ ...v, agents: next }))} lookup={agents.lookup} disabled={!canManage || removed} />
                    ) : null}
                    {current && current.condition_text !== '' ? <p className="igr:text-caption igr:text-muted-foreground">{conditionText(t, current.conditions)}</p> : null}
                </SheetBody>
                <SheetFooter className="igr:flex-wrap igr:gap-2">
                    {canManage && current && !removed ? (
                        <Button type="button" variant="ghost" className="igr:mr-auto igr:text-destructive" onClick={() => setConfirm(true)}>
                            <Trash2 aria-hidden />
                            {t('agent.procedures.delete')}
                        </Button>
                    ) : null}
                    {canManage && current && removed ? (
                        <Button
                            type="button"
                            variant="outline"
                            className="igr:mr-auto"
                            loading={restore.isPending}
                            onClick={() => restore.mutate(current.id, { onSuccess: (r) => setCurrent(r.procedure), onError: (e) => toast.error(errorMessage(e, t)) })}
                        >
                            <Undo2 aria-hidden />
                            {t('agent.procedures.restore')}
                        </Button>
                    ) : null}
                    {canManage && !removed ? (
                        <Button type="button" variant="outline" disabled={problem !== null} loading={save.isPending} onClick={() => submit((p) => onTest(p.id))}>
                            <FlaskConical aria-hidden />
                            {t('agent.procedures.saveAndTest')}
                        </Button>
                    ) : null}
                    {canManage && !removed ? (
                        <Button type="button" disabled={problem !== null} loading={save.isPending} onClick={() => submit()}>
                            {t('agent.procedures.save')}
                        </Button>
                    ) : null}
                </SheetFooter>
                {problem !== null && canManage ? <p className="igr:px-6 igr:pb-4 igr:text-caption igr:text-muted-foreground">{t(`agent.procedures.errors.${problem}`)}</p> : null}
            </SheetContent>
            {current ? (
                <ConfirmDialog
                    open={confirm}
                    onOpenChange={setConfirm}
                    tone="danger"
                    title={t('agent.procedures.deleteTitle', { name: current.name })}
                    description={t(current.published ? 'agent.procedures.deletePublished' : 'agent.procedures.deleteDraft')}
                    confirmLabel={t('agent.procedures.delete')}
                    loading={remove.isPending}
                    onConfirm={() =>
                        remove.mutate(current.id, {
                            onSuccess: (r) => {
                                setConfirm(false);
                                if (r.procedure) setCurrent(r.procedure);
                                else onClose();
                            },
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                />
            ) : null}
        </Sheet>
    );
}

/** «Desde una plantilla»: las del tipo de negocio primero; llegan apagadas para completar lo que está entre corchetes. */
function TemplatesDialog({ open, onOpenChange, onAdded }: { open: boolean; onOpenChange: (o: boolean) => void; onAdded: (p: AgentProcedure) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const templates = useProcedureTemplates(workspace.id, open);
    const add = useProcedureFromTemplate(workspace.id);
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('agent.procedures.templatesTitle')}</DialogTitle>
                    <DialogDescription>{t('agent.procedures.templatesHelp')}</DialogDescription>
                </DialogHeader>
                {templates.isPending ? <Skeleton className="igr:h-48 igr:rounded-xl" /> : null}
                <StaleLine query={templates} />
                {blockedByError(templates) ? <ErrorState error={templates.error} onRetry={() => void templates.refetch()} /> : null}
                <ul className="igr:max-h-[60vh] igr:space-y-2 igr:overflow-y-auto igr:pr-1">
                    {(templates.data?.templates ?? []).map((tpl) => (
                        <li key={tpl.key} className="igr:flex igr:items-start igr:gap-3 igr:rounded-lg igr:border igr:p-3">
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                    {tpl.name}
                                    {tpl.recommended ? <Badge variant="brand">{t('agent.procedures.recommended')}</Badge> : null}
                                </p>
                                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{tpl.trigger}</p>
                            </div>
                            <Button
                                type="button"
                                size="sm"
                                variant={tpl.added ? 'ghost' : 'outline'}
                                disabled={tpl.added || add.isPending}
                                loading={add.isPending && add.variables === tpl.key}
                                onClick={() =>
                                    add.mutate(tpl.key, {
                                        onSuccess: (r) => {
                                            onOpenChange(false);
                                            onAdded(r.procedure);
                                        },
                                        onError: (e) => toast.error(errorMessage(e, t)),
                                    })
                                }
                            >
                                {tpl.added ? <Check aria-hidden /> : <Plus aria-hidden />}
                                {t(tpl.added ? 'agent.procedures.added' : 'agent.procedures.add')}
                            </Button>
                        </li>
                    ))}
                </ul>
            </DialogContent>
        </Dialog>
    );
}

/** «Por revisar» → «Procedimientos»: lo que redactó la IA desde tus chats; nada se activa sin tu aprobación. */
export function ProcedureSuggestionsPart() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useProcedureSuggestions(workspace.id);
    const tools = useProcedures(workspace.id);
    if (blockedByError(list)) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (list.isPending) return <Skeleton className="igr:h-48 igr:rounded-xl" />;
    if (list.data.suggestions.length === 0) {
        return (
            <p className="igr:rounded-xl igr:border igr:border-dashed igr:p-6 igr:text-center igr:text-support igr:text-muted-foreground">
                {list.data.suggesting ? t('agent.procedures.suggesting') : t('agent.procedures.noSuggestions')}
            </p>
        );
    }
    return (
        <>
            <StaleLine query={list} />
            <ul className="igr:space-y-3">
                {list.data.suggestions.map((p) => (
                    <li key={p.id}>
                        <SuggestionCard p={p} tools={tools.data?.tools ?? p.tools} />
                    </li>
                ))}
            </ul>
        </>
    );
}

export function SuggestionCard({ p, tools }: { p: AgentProcedure; tools: string[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const accept = useAcceptProcedure(workspace.id);
    const dismiss = useDismissProcedure(workspace.id);
    const [value, setValue] = useState<ProcedureInput>(inputOf(p));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const placeholders = placeholdersIn(`${value.trigger} ${value.steps} ${value.cautions ?? ''} ${value.handoff ?? ''}`);
    const problem = procedureProblem(value);
    const approve = (activate: boolean) =>
        accept.mutate(
            { id: p.id, input: procedurePayload(value), activate },
            {
                onSuccess: (r) => toast.success(t(r.procedure.status === 'active' ? 'agent.procedures.acceptedOn' : 'agent.procedures.acceptedOff')),
                onError: (e) => {
                    if (isApiError(e, 'validation')) setErrors(e.fieldErrors);
                    toast.error(errorMessage(e, t));
                },
            },
        );
    return (
        <article className="igr:space-y-4 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Sparkles className="igr:size-4 igr:text-primary" aria-hidden />
                <p className="igr:text-body igr:font-semibold">{t('agent.procedures.suggestionTitle')}</p>
                <Badge variant="brand">{t('agent.procedures.origin.ai')}</Badge>
            </div>
            {placeholders.length > 0 ? (
                <Callout tone="warning" title={t('agent.procedures.placeholdersTitle')}>
                    {t('agent.procedures.placeholdersBody', { list: placeholders.join(', ') })}
                </Callout>
            ) : null}
            <ProcedureFields value={value} onChange={setValue} tools={tools} errors={errors} />
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="button" disabled={problem !== null || placeholders.length > 0} loading={accept.isPending && accept.variables.activate} onClick={() => approve(true)}>
                    <Check aria-hidden />
                    {t('agent.procedures.acceptOn')}
                </Button>
                <Button type="button" variant="outline" disabled={problem !== null} loading={accept.isPending && !accept.variables.activate} onClick={() => approve(false)}>
                    {t('agent.procedures.acceptOff')}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    className="igr:ml-auto"
                    loading={dismiss.isPending}
                    onClick={() => dismiss.mutate(p.id, { onSuccess: () => toast.success(t('agent.procedures.dismissed')), onError: (e) => toast.error(errorMessage(e, t)) })}
                >
                    <X aria-hidden />
                    {t('agent.procedures.dismiss')}
                </Button>
            </div>
            <p className="igr:text-caption igr:text-muted-foreground">{t('agent.procedures.acceptHelp')}</p>
        </article>
    );
}
