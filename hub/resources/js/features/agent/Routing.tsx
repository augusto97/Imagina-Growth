import { ArrowDown, ArrowRight, ArrowUp, FlaskConical, PencilLine, Plus, Route, Trash2, TriangleAlert } from 'lucide-react';
import { Fragment, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import {
    accountChannelTag,
    AGENT_LIMITS,
    agentBadge,
    agentLabel,
    type AgentLookup,
    type AgentsResponse,
    emptyConditions,
    moveItem,
    ROUTING_TOPICS,
    type RoutingRule,
    type RoutingTopic,
    ruleAlways,
    ruleParts,
    rulePayload,
    ruleProblem,
    RULE_CUSTOMERS,
    RULE_HOURS,
    RULE_SOURCES,
    type RuleChannel,
    type SimulateInput,
    type SimulateResult,
    simulateSummary,
    skippedRule,
} from './agents';
import { agentKeys } from './api';
import { useSaveRouting, useSimulateRouting } from './agentsApi';
import { CHANNELS } from './procedures';
import { StudioCard } from './Studio';

/*
 * «A quién va cada chat» (0.23.0, docs/diseno/varios-agentes.md §2 y §3.3): las reglas en orden, cada una en una frase;
 * gana la primera que se cumple y, si ninguna, el principal. Cada cambio guarda la lista entera en el borrador.
 */

/** La frase de una regla con los valores en negrita: «Si llega por **WhatsApp** y el cliente **quiere comprar** → 🛍️ Ventas». */
export function RuleSentence({ rule, lookup, className }: { rule: RoutingRule; lookup: AgentLookup; className?: string }) {
    const { t } = useTranslation();
    const parts = ruleParts(t, rule.conditions, lookup);
    const agent = agentLabel(agentBadge(rule.agent, lookup));
    return (
        <p className={cn('igr:text-support', className)}>
            {parts.length === 0 ? (
                <span>{t('agent.agents.rules.allChats')}</span>
            ) : (
                <>
                    {t('agent.agents.rules.if')}{' '}
                    {parts.map((p, i) => (
                        <Fragment key={p.key}>
                            {i > 0 ? t('agent.agents.rules.and') : null}
                            {p.lead ? `${p.lead} ` : null}
                            <strong className="igr:font-semibold">{p.value}</strong>
                        </Fragment>
                    ))}
                </>
            )}{' '}
            <ArrowRight className="igr:inline igr:size-3.5 igr:align-[-2px] igr:text-muted-foreground" aria-label={t('agent.agents.rules.goesTo')} /> <span className="igr:font-medium">{agent}</span>
        </p>
    );
}

export function RoutingCard({ data, lookup }: { data: AgentsResponse; lookup: AgentLookup }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const save = useSaveRouting(workspace.id);
    const [editing, setEditing] = useState<{ index: number | null; rule: RoutingRule } | null>(null);
    const [simulating, setSimulating] = useState(false);
    const rules = data.routing;
    const selectable = data.agents.filter((a) => !a.pending_delete);

    const fail = (e: unknown) => {
        // Otra persona cambió las reglas mientras tanto: se muestran las de ahora para volver a hacer el cambio sobre ellas.
        if (isApiError(e, 'draft_conflict')) {
            void qc.invalidateQueries({ queryKey: agentKeys.all(workspace.id) });
            toast.error(t('agent.agents.rules.conflict'));
            return;
        }
        toast.error(errorMessage(e, t));
    };
    const store = (next: RoutingRule[], done?: string, undo?: RoutingRule[]) =>
        save.mutate({ rules: next.map(rulePayload), base: rules.map(rulePayload) }, {
            onSuccess: () => {
                if (done && undo) toast.undo(done, t('agent.agents.undo'), () => save.mutate({ rules: undo.map(rulePayload), base: next.map(rulePayload) }, { onError: fail }));
                else if (done) toast.success(done);
            },
            onError: fail,
        });

    return (
        <StudioCard title={t('agent.agents.rules.title')} description={t('agent.agents.rules.help')}>
            {rules.length === 0 ? (
                <p className="igr:rounded-lg igr:border igr:border-dashed igr:p-4 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.agents.rules.empty')}</p>
            ) : (
                <ol className="igr:space-y-2" aria-label={t('agent.agents.rules.title')}>
                    {rules.map((rule, i) => {
                        const skipped = skippedRule(rule, data.agents);
                        const shadows = ruleAlways(rule.conditions) && i < rules.length - 1;
                        return (
                            <li key={`${i}-${rule.agent}`} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:rounded-lg igr:border igr:bg-card igr:p-3">
                                <span className="igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-caption igr:font-semibold igr:tabular-nums" aria-hidden>
                                    {i + 1}
                                </span>
                                {/* En el celular los botones bajan a su propia línea y la frase se lee entera. */}
                                <div className="igr:min-w-48 igr:flex-1">
                                    <RuleSentence rule={rule} lookup={lookup} />
                                    {skipped || shadows ? (
                                        <p className="igr:mt-1 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-warning">
                                            <TriangleAlert className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                            {skipped ? t(`agent.agents.rules.skipped.${skipped}`) : t('agent.agents.rules.shadows')}
                                        </p>
                                    ) : null}
                                </div>
                                <div className="igr:ml-auto igr:flex igr:shrink-0 igr:items-center">
                                    <Button type="button" size="icon" variant="ghost" aria-label={t('agent.agents.rules.up', { number: i + 1 })} disabled={i === 0 || save.isPending} onClick={() => store(moveItem(rules, i, -1))}>
                                        <ArrowUp aria-hidden />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        aria-label={t('agent.agents.rules.down', { number: i + 1 })}
                                        disabled={i === rules.length - 1 || save.isPending}
                                        onClick={() => store(moveItem(rules, i, 1))}
                                    >
                                        <ArrowDown aria-hidden />
                                    </Button>
                                    <Button type="button" size="icon" variant="ghost" aria-label={t('agent.agents.rules.edit', { number: i + 1 })} onClick={() => setEditing({ index: i, rule })}>
                                        <PencilLine aria-hidden />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        aria-label={t('agent.agents.rules.remove', { number: i + 1 })}
                                        disabled={save.isPending}
                                        onClick={() =>
                                            store(
                                                rules.filter((_, j) => j !== i),
                                                t('agent.agents.rules.removed'),
                                                rules,
                                            )
                                        }
                                    >
                                        <Trash2 aria-hidden />
                                    </Button>
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}
            <p className="igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                <Route className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {t('agent.agents.rules.fallback', { agent: agentLabel(lookup.main) })}
            </p>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button
                    type="button"
                    variant="outline"
                    disabled={selectable.length === 0 || rules.length >= AGENT_LIMITS.rules}
                    onClick={() => setEditing({ index: null, rule: { agent: selectable[0]?.key ?? '', conditions: emptyConditions() } })}
                >
                    <Plus aria-hidden />
                    {t('agent.agents.rules.add')}
                </Button>
                <Button type="button" variant="ghost" onClick={() => setSimulating(true)}>
                    <FlaskConical aria-hidden />
                    {t('agent.agents.simulate.open')}
                </Button>
                {rules.length >= AGENT_LIMITS.rules ? <span className="igr:self-center igr:text-caption igr:text-muted-foreground">{t('agent.agents.rules.full', { max: AGENT_LIMITS.rules })}</span> : null}
            </div>
            {editing !== null ? (
                <RuleSheet
                    initial={editing.rule}
                    isNew={editing.index === null}
                    number={editing.index === null ? rules.length + 1 : editing.index + 1}
                    data={data}
                    lookup={lookup}
                    saving={save.isPending}
                    onClose={() => setEditing(null)}
                    onSave={(rule) => {
                        const next = editing.index === null ? [...rules, rule] : rules.map((r, j) => (j === editing.index ? rule : r));
                        save.mutate({ rules: next.map(rulePayload), base: rules.map(rulePayload) }, {
                            onSuccess: () => {
                                setEditing(null);
                                toast.success(t('agent.agents.rules.saved'));
                            },
                            onError: fail,
                        });
                    }}
                />
            ) : null}
            <SimulateDialog open={simulating} onOpenChange={setSimulating} data={data} lookup={lookup} />
        </StudioCard>
    );
}

/** El nombre de un tema en el editor: el que manda el hub o el de fábrica. */
function topicLabel(t: ReturnType<typeof useTranslation>['t'], data: AgentsResponse, topic: RoutingTopic): string {
    if (topic === 'custom') return t('agent.agents.rules.topics.custom');
    return data.topics.find((x) => x.key === topic)?.label || t(`agent.agents.rules.value.topic_${topic}`);
}

/** El editor de una regla (hoja): todas las condiciones elegidas deben cumplirse. */
export function RuleSheet({
    initial,
    isNew,
    number,
    data,
    lookup,
    saving,
    onClose,
    onSave,
}: {
    initial: RoutingRule;
    isNew: boolean;
    number: number;
    data: AgentsResponse;
    lookup: AgentLookup;
    saving: boolean;
    onClose: () => void;
    onSave: (rule: RoutingRule) => void;
}) {
    const { t } = useTranslation();
    const [rule, setRule] = useState<RoutingRule>(initial);
    const c = rule.conditions;
    const set = (patch: Partial<RoutingRule['conditions']>) => setRule((r) => ({ ...r, conditions: { ...r.conditions, ...patch } }));
    const problem = ruleProblem(rule);
    const accounts = data.accounts.filter((a) => c.channels.length === 0 || (c.channels as readonly string[]).includes(a.channel));
    const toggleChannel = (ch: RuleChannel, on: boolean) => {
        const channels = on ? [...c.channels, ch] : c.channels.filter((x) => x !== ch);
        // Una cuenta de un canal que ya no está elegido deja de contar.
        const keep = data.accounts.filter((a) => channels.length === 0 || (channels as readonly string[]).includes(a.channel)).map((a) => a.id);
        set({ channels, accounts: c.accounts.filter((id) => keep.includes(id)) });
    };
    const agents = data.agents.filter((a) => !a.pending_delete);
    return (
        <Sheet open onOpenChange={(o) => (!o ? onClose() : undefined)}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-lg">
                <SheetHeader>
                    <SheetTitle>{isNew ? t('agent.agents.rules.newTitle') : t('agent.agents.rules.editTitle', { number })}</SheetTitle>
                    <SheetDescription>{t('agent.agents.rules.sheetHelp')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-5">
                    <div>
                        <Label htmlFor="rule-agent">{t('agent.agents.rules.fields.agent')}</Label>
                        <Select id="rule-agent" className="igr:mt-1.5 igr:w-full" value={rule.agent} onChange={(e) => setRule((r) => ({ ...r, agent: e.target.value }))}>
                            {agents.map((a) => (
                                <option key={a.key} value={a.key}>
                                    {agentLabel(a)}
                                    {a.status === 'paused' ? ` (${t('agent.agents.state.paused')})` : ''}
                                </option>
                            ))}
                        </Select>
                    </div>

                    <fieldset>
                        <legend className="igr:text-support igr:font-medium">{t('agent.agents.rules.fields.channels')}</legend>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('agent.agents.rules.fields.channelsHelp')}</p>
                        <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-2">
                            {CHANNELS.map((ch) => (
                                <label key={ch} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                    <Checkbox checked={c.channels.includes(ch)} onChange={(e) => toggleChannel(ch, e.target.checked)} />
                                    {t(`agent.page.channel.${ch}`)}
                                </label>
                            ))}
                        </div>
                    </fieldset>

                    {accounts.length > 0 ? (
                        <fieldset>
                            <legend className="igr:text-support igr:font-medium">{t('agent.agents.rules.fields.accounts')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('agent.agents.rules.fields.accountsHelp')}</p>
                            <div className="igr:mt-2 igr:space-y-2">
                                {accounts.map((a) => (
                                    <label key={a.id} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                        <Checkbox
                                            checked={c.accounts.includes(a.id)}
                                            onChange={(e) => set({ accounts: e.target.checked ? [...c.accounts, a.id] : c.accounts.filter((x) => x !== a.id) })}
                                        />
                                        <span className="igr:min-w-0 igr:truncate">{a.name}</span>
                                        {accountChannelTag(t, a) ? <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{accountChannelTag(t, a)}</span> : null}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    ) : null}

                    {/* Una por fila: en la hoja, tres columnas cortaban las opciones («Venga de don…»). */}
                    <div className="igr:grid igr:gap-4">
                        <div>
                            <Label htmlFor="rule-source">{t('agent.agents.rules.fields.source')}</Label>
                            <Select id="rule-source" className="igr:mt-1.5 igr:w-full" value={c.source} onChange={(e) => set({ source: e.target.value as RoutingRule['conditions']['source'] })}>
                                {RULE_SOURCES.map((v) => (
                                    <option key={v} value={v}>
                                        {t(`agent.agents.rules.options.source_${v}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div>
                            <Label htmlFor="rule-customer">{t('agent.agents.rules.fields.customer')}</Label>
                            <Select id="rule-customer" className="igr:mt-1.5 igr:w-full" value={c.customer} onChange={(e) => set({ customer: e.target.value as RoutingRule['conditions']['customer'] })}>
                                {RULE_CUSTOMERS.map((v) => (
                                    <option key={v} value={v}>
                                        {t(`agent.agents.rules.options.customer_${v}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div>
                            <Label htmlFor="rule-hours">{t('agent.agents.rules.fields.hours')}</Label>
                            <Select id="rule-hours" className="igr:mt-1.5 igr:w-full" value={c.hours} onChange={(e) => set({ hours: e.target.value as RoutingRule['conditions']['hours'] })}>
                                {RULE_HOURS.map((v) => (
                                    <option key={v} value={v}>
                                        {t(`agent.agents.rules.options.hours_${v}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    </div>

                    <div>
                        <Label htmlFor="rule-topic">{t('agent.agents.rules.fields.topic')}</Label>
                        <Select
                            id="rule-topic"
                            className="igr:mt-1.5 igr:w-full"
                            value={c.topic ?? ''}
                            onChange={(e) => {
                                const topic = e.target.value === '' ? null : (e.target.value as RoutingTopic);
                                set({ topic, topic_text: topic === 'custom' ? (c.topic_text ?? '') : null });
                            }}
                        >
                            <option value="">{t('agent.agents.rules.topics.any')}</option>
                            {ROUTING_TOPICS.map((v) => (
                                <option key={v} value={v}>
                                    {topicLabel(t, data, v)}
                                </option>
                            ))}
                        </Select>
                        <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('agent.agents.rules.fields.topicHelp')}</p>
                        {c.topic === 'custom' ? (
                            <div className="igr:mt-3">
                                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                    <Label htmlFor="rule-topic-text">{t('agent.agents.rules.fields.topicText')}</Label>
                                    <span className={cn('igr:text-caption igr:tabular-nums', (c.topic_text ?? '').length > AGENT_LIMITS.topicText ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                                        {t('agent.procedures.count', { count: (c.topic_text ?? '').length, max: AGENT_LIMITS.topicText })}
                                    </span>
                                </div>
                                <Textarea
                                    id="rule-topic-text"
                                    className="igr:mt-1.5"
                                    rows={2}
                                    value={c.topic_text ?? ''}
                                    placeholder={t('agent.agents.rules.fields.topicTextPlaceholder')}
                                    onChange={(e) => set({ topic_text: e.target.value })}
                                />
                            </div>
                        ) : null}
                    </div>

                    <div className="igr:rounded-lg igr:bg-muted/50 igr:p-3" aria-live="polite">
                        <p className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agent.agents.rules.preview')}</p>
                        <RuleSentence rule={rule} lookup={lookup} />
                        {ruleAlways(c) ? <p className="igr:mt-1 igr:text-caption igr:text-warning">{t('agent.agents.rules.alwaysWarning')}</p> : null}
                    </div>
                </SheetBody>
                <SheetFooter className="igr:flex-wrap igr:gap-2">
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('agent.agents.cancel')}
                    </Button>
                    <Button type="button" disabled={problem !== null} loading={saving} onClick={() => onSave(rulePayload(rule))}>
                        {t('agent.agents.rules.save')}
                    </Button>
                </SheetFooter>
                {problem !== null ? <p className="igr:px-6 igr:pb-4 igr:text-caption igr:text-muted-foreground">{t(`agent.agents.rules.errors.${problem}`)}</p> : null}
            </SheetContent>
        </Sheet>
    );
}

/** «Probar una situación»: canal, número, si viene de un anuncio, si ya es cliente, el horario y un mensaje de ejemplo. */
export function SimulateDialog({ open, onOpenChange, data, lookup }: { open: boolean; onOpenChange: (o: boolean) => void; data: AgentsResponse; lookup: AgentLookup }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const simulate = useSimulateRouting(workspace.id);
    const [input, setInput] = useState<SimulateInput>({ channel: 'whatsapp', account_id: null, source: 'any', customer: 'new', hours: 'open', text: '' });
    const [result, setResult] = useState<SimulateResult | null>(null);
    const set = (patch: Partial<SimulateInput>) => {
        setResult(null);
        setInput((i) => ({ ...i, ...patch }));
    };
    const accounts = data.accounts.filter((a) => a.channel === input.channel);
    const run = () =>
        simulate.mutate(
            { ...input, account_id: input.account_id || null, text: input.text.trim() },
            {
                onSuccess: setResult,
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const summary = result ? simulateSummary(t, result, lookup) : null;
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent dirty={false} className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('agent.agents.simulate.title')}</DialogTitle>
                    <DialogDescription>{t('agent.agents.simulate.help')}</DialogDescription>
                </DialogHeader>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <div>
                        <Label htmlFor="sim-channel">{t('agent.agents.simulate.channel')}</Label>
                        <Select id="sim-channel" className="igr:mt-1.5 igr:w-full" value={input.channel} onChange={(e) => set({ channel: e.target.value as RuleChannel, account_id: null })}>
                            {CHANNELS.map((ch) => (
                                <option key={ch} value={ch}>
                                    {t(`agent.page.channel.${ch}`)}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <div>
                        <Label htmlFor="sim-account">{t('agent.agents.simulate.account')}</Label>
                        <Select id="sim-account" className="igr:mt-1.5 igr:w-full" value={input.account_id ?? ''} onChange={(e) => set({ account_id: e.target.value || null })} disabled={accounts.length === 0}>
                            <option value="">{t('agent.agents.simulate.anyAccount')}</option>
                            {accounts.map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.name}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <div>
                        <Label htmlFor="sim-source">{t('agent.agents.simulate.source')}</Label>
                        <Select id="sim-source" className="igr:mt-1.5 igr:w-full" value={input.source} onChange={(e) => set({ source: e.target.value === 'ad' ? 'ad' : 'any' })}>
                            <option value="any">{t('agent.agents.simulate.sourceNo')}</option>
                            <option value="ad">{t('agent.agents.simulate.sourceAd')}</option>
                        </Select>
                    </div>
                    <div>
                        <Label htmlFor="sim-customer">{t('agent.agents.simulate.customer')}</Label>
                        <Select id="sim-customer" className="igr:mt-1.5 igr:w-full" value={input.customer} onChange={(e) => set({ customer: e.target.value === 'returning' ? 'returning' : 'new' })}>
                            <option value="new">{t('agent.agents.rules.options.customer_new')}</option>
                            <option value="returning">{t('agent.agents.rules.options.customer_returning')}</option>
                        </Select>
                    </div>
                    <div className="igr:sm:col-span-2">
                        <Label htmlFor="sim-hours">{t('agent.agents.simulate.hours')}</Label>
                        <Select id="sim-hours" className="igr:mt-1.5 igr:w-full" value={input.hours} onChange={(e) => set({ hours: e.target.value === 'closed' ? 'closed' : 'open' })}>
                            <option value="open">{t('agent.agents.rules.options.hours_open')}</option>
                            <option value="closed">{t('agent.agents.rules.options.hours_closed')}</option>
                        </Select>
                    </div>
                    <div className="igr:sm:col-span-2">
                        <Label htmlFor="sim-text">{t('agent.agents.simulate.text')}</Label>
                        <Textarea
                            id="sim-text"
                            className="igr:mt-1.5"
                            rows={3}
                            maxLength={AGENT_LIMITS.simulateText}
                            value={input.text}
                            placeholder={t('agent.agents.simulate.textPlaceholder')}
                            onChange={(e) => set({ text: e.target.value })}
                        />
                    </div>
                </div>
                {summary ? (
                    <Callout tone="brand" icon={Route} title={summary.title}>
                        {summary.detail}
                    </Callout>
                ) : null}
                {result?.rule !== null && result?.rule !== undefined && data.routing[result.rule] ? (
                    <div className="igr:rounded-lg igr:border igr:p-3">
                        <Badge variant="secondary" className="igr:mb-1">
                            {t('agent.agents.simulate.ruleLabel', { number: result.rule + 1 })}
                        </Badge>
                        <RuleSentence rule={data.routing[result.rule] as RoutingRule} lookup={lookup} />
                    </div>
                ) : null}
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                        {t('agent.agents.close')}
                    </Button>
                    <Button type="button" onClick={run} loading={simulate.isPending} disabled={input.text.trim() === ''}>
                        <FlaskConical aria-hidden />
                        {t('agent.agents.simulate.run')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
