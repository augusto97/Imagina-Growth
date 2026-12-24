import { ArrowDown, ArrowUp, Pencil, Plus, Trash2, Users, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { SaysField } from '@/features/says/SaysField';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { useInboxAgents, useInboxSettings, useSaveInboxSettings } from './api';
import { SettingsFooter } from './SettingsFooter';
import { PersonStatusLine } from './StatusMark';
import {
    CONDITION_KEYS,
    type ConditionKey,
    conditionDefault,
    type InboxTeam,
    moveRule,
    newRule,
    nextCondition,
    parseMaxOpen,
    parseTarget,
    ROUTING_METHODS,
    RULE_CHANNELS,
    RULE_INTENTS,
    type RoutingAccount,
    type RoutingDraft,
    type RoutingRule,
    routingBody,
    ruleProblem,
    shownConditions,
    targetValue,
    teamAvailability,
    type TeamDraft,
    teamDraft,
    teamProblem,
    toggleMember,
    useDeleteTeam,
    useInboxTeams,
    useSaveTeam,
    withoutCondition,
} from './routing';
import type { InboxAgent, InboxSettings } from './types';

/** Dónde está el reparto, como lo dice el hub (`RoutingPhrases::PATH`). */
const ROUTING_PATH = 'ajustes?seccion=bandeja';

/*
 * Equipos y reparto de chats en Ajustes de la bandeja (0.39.0, modulos.md M11). La lógica está en `routing.ts`.
 */

/** Los equipos: quiénes son, cómo reparten, quién está disponible y cuántos chats esperan en su cola. */
export function TeamsCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const teams = useInboxTeams(workspace.id);
    const agents = useInboxAgents(workspace.id);
    const remove = useDeleteTeam(workspace.id);
    const [editing, setEditing] = useState<InboxTeam | 'new' | null>(null);
    const [deleting, setDeleting] = useState<InboxTeam | null>(null);
    const list = teams.data?.data ?? [];
    const max = teams.data?.max ?? 20;

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('inbox.teams.title')}
                description={t(teams.isSuccess && list.length === 0 ? 'inbox.teams.empty' : 'inbox.teams.help')}
                action={
                    canManage ? (
                        <Button size="sm" variant="outline" disabled={list.length >= max} onClick={() => setEditing('new')}>
                            <Plus aria-hidden />
                            {t('inbox.teams.add')}
                        </Button>
                    ) : null
                }
            />
            {blockedByError(teams) ? (
                <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    <ErrorState error={teams.error} onRetry={() => void teams.refetch()} />
                </div>
            ) : null}
            {teams.isPending ? <Skeleton className="igr:mx-4 igr:mb-4 igr:h-14 igr:sm:mx-5" /> : null}
            <div className={list.length > 0 ? CARD_ROWS : undefined}>
                {list.map((team) => {
                    const { online, total } = teamAvailability(team);
                    return (
                        <div key={team.id} className={CARD_ROW} data-testid="team-row">
                            <Users className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                                    <span className="igr:truncate">{team.name}</span>
                                    {team.mine ? <Badge variant="secondary">{t('inbox.teams.mine')}</Badge> : null}
                                    {team.waiting > 0 ? <Badge variant="warning">{t('inbox.teams.waiting', { count: team.waiting })}</Badge> : null}
                                </p>
                                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">
                                    {total === 0 ? t('inbox.teams.noMembers') : t('inbox.teams.available', { online, count: total })} · {t(`inbox.routing.method.${team.method}`)}
                                </p>
                            </div>
                            <div className="igr:hidden igr:-space-x-1.5 igr:sm:flex">
                                {team.members.slice(0, 4).map((m) => (
                                    <Avatar key={m.id} name={m.name} seed={m.id} size="xs" className="igr:size-6 igr:ring-2 igr:ring-background" />
                                ))}
                            </div>
                            {canManage ? (
                                <>
                                    <Button size="icon" variant="ghost" aria-label={t('inbox.teams.edit', { name: team.name })} onClick={() => setEditing(team)}>
                                        <Pencil aria-hidden />
                                    </Button>
                                    <Button size="icon" variant="ghost" aria-label={t('inbox.teams.delete', { name: team.name })} onClick={() => setDeleting(team)}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                </>
                            ) : null}
                        </div>
                    );
                })}
            </div>
            {editing !== null ? (
                <TeamDialog team={editing === 'new' ? undefined : editing} teams={list} agents={agents.data?.data ?? []} onClose={() => setEditing(null)} />
            ) : null}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(o) => (o ? undefined : setDeleting(null))}
                title={t('inbox.teams.deleteTitle', { name: deleting?.name ?? '' })}
                description={t('inbox.teams.deleteHelp')}
                confirmLabel={t('inbox.teams.deleteConfirm')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    deleting &&
                    remove.mutate(deleting.id, {
                        onSuccess: () => {
                            toast.success(t('inbox.teams.deleted'));
                            setDeleting(null);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </Card>
    );
}

function TeamDialog({ team, teams, agents, onClose }: { team?: InboxTeam; teams: InboxTeam[]; agents: InboxAgent[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveTeam(workspace.id);
    const [draft, setDraft] = useState<TeamDraft>(() => teamDraft(team));
    const [touched, setTouched] = useState(false);
    const problem = teamProblem(draft, teams, team?.id);

    return (
        <Dialog open onOpenChange={(o) => (o ? undefined : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{team ? t('inbox.teams.editTitle') : t('inbox.teams.newTitle')}</DialogTitle>
                    <DialogDescription>{t('inbox.teams.dialogHelp')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-4">
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="team-name">{t('inbox.teams.name')}</Label>
                        <Input
                            id="team-name"
                            value={draft.name}
                            maxLength={60}
                            placeholder={t('inbox.teams.namePlaceholder')}
                            onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                            onBlur={() => setTouched(true)}
                        />
                        <FieldError htmlFor="team-name" message={touched && problem ? t(`inbox.teams.problem.${problem}`) : undefined} />
                    </div>
                    <fieldset className="igr:space-y-1.5">
                        <legend className="igr:text-support igr:font-medium">{t('inbox.teams.members')}</legend>
                        {agents.length === 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.teams.noAgents')}</p> : null}
                        <div className="igr:max-h-56 igr:space-y-1 igr:overflow-y-auto">
                            {agents.map((a) => (
                                <label key={a.id} className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2 igr:rounded-md igr:px-1.5 igr:py-1 igr:hover:bg-accent">
                                    <Checkbox checked={draft.members.includes(a.id)} onChange={() => setDraft({ ...draft, members: toggleMember(draft.members, a.id) })} />
                                    <Avatar name={a.name} seed={a.id} size="xs" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:truncate">{a.name}</span>
                                        <PersonStatusLine person={a} />
                                    </span>
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="team-method">{t('inbox.routing.methodLabel')}</Label>
                        <Select id="team-method" value={draft.method} onChange={(e) => setDraft({ ...draft, method: e.target.value as TeamDraft['method'] })}>
                            {ROUTING_METHODS.map((m) => (
                                <option key={m} value={m}>
                                    {t(`inbox.routing.method.${m}`)}
                                </option>
                            ))}
                        </Select>
                        <p className="igr:text-caption igr:text-muted-foreground">{t(`inbox.routing.methodHelp.${draft.method}`)}</p>
                    </div>
                </div>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        loading={save.isPending}
                        disabled={problem !== null}
                        onClick={() =>
                            save.mutate(
                                { id: team?.id, body: { ...draft, name: draft.name.trim() } },
                                {
                                    onSuccess: () => {
                                        toast.success(t('inbox.teams.saved'));
                                        onClose();
                                    },
                                    onError: (e) => toast.error(errorMessage(e, t)),
                                },
                            )
                        }
                    >
                        {t('inbox.teams.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** El reparto: encendido, reglas en orden, «a quien tiene menos», tope, «al mismo asesor de antes» y chats que vuelven. */
export function RoutingCard() {
    const { workspace } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    if (blockedByError(settings)) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    if (settings.isPending) return <Skeleton className="igr:h-48" />;
    const { auto_assign, rules, routing } = settings.data;
    // La clave reinicia el borrador cuando cambia lo guardado (por ejemplo, después de guardar).
    return <RoutingForm key={JSON.stringify({ auto_assign, rules, routing })} settings={settings.data} />;
}

function RoutingForm({ settings }: { settings: InboxSettings }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const agents = useInboxAgents(workspace.id);
    const teams = useInboxTeams(workspace.id);
    const save = useSaveInboxSettings(workspace.id);
    const saved: RoutingDraft = { auto_assign: settings.auto_assign, rules: settings.rules, routing: settings.routing };
    const savedMax = settings.routing.max_open === null ? '' : String(settings.routing.max_open);
    const [draft, setDraft] = useState<RoutingDraft>(saved);
    const [maxText, setMaxText] = useState(savedMax);
    const limits = settings.routing_limits;
    const people = agents.data?.data ?? [];
    const teamList = teams.data?.data ?? [];
    const firstTarget = teamList[0] ? { team: teamList[0].id } : people[0] ? { user: people[0].id } : null;
    const max = parseMaxOpen(maxText, limits.max_open);
    const problems = draft.rules.map(ruleProblem);
    const blocked = max === 'invalid' || problems.some((p) => p !== null);
    // Lo que dijo el hub de cada idea al guardar (0.93.0); al cambiar las reglas ya no vale.
    const [saysErrors, setSaysErrors] = useState<Record<string, string>>({});
    const setRules = (rules: RoutingRule[]) => {
        setSaysErrors({});
        setDraft({ ...draft, rules });
    };
    const setRule = (i: number, rule: RoutingRule) => setRules(draft.rules.map((r, k) => (k === i ? rule : r)));
    const setRouting = (patch: Partial<RoutingDraft['routing']>) => setDraft({ ...draft, routing: { ...draft.routing, ...patch } });

    return (
        <Card className="igr:overflow-hidden igr:lg:col-span-2">
            <CardHeader>
                <CardTitle>{t('inbox.settings.assignment')}</CardTitle>
                <CardDescription>{t('inbox.settings.assignmentHelp')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-5">
                <Switch
                    checked={draft.auto_assign}
                    disabled={!canManage}
                    onCheckedChange={(v) => setDraft({ ...draft, auto_assign: v })}
                    label={t('inbox.settings.autoAssign')}
                    description={t('inbox.settings.autoAssignHelp')}
                />
                <section className="igr:space-y-2" aria-labelledby="routing-rules">
                    <p id="routing-rules" className="igr:text-support igr:font-medium">
                        {t('inbox.settings.rules')}
                    </p>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.routing.rulesHelp')}</p>
                    {draft.rules.map((rule, i) => (
                        <RuleRow
                            key={i}
                            index={i}
                            count={draft.rules.length}
                            rule={rule}
                            problem={problems[i] ?? null}
                            saysError={saysErrors[`rules.${i}.when.says`]}
                            people={people}
                            teams={teamList}
                            accounts={settings.accounts}
                            labelMax={limits.label}
                            disabled={!canManage}
                            onChange={(r) => setRule(i, r)}
                            onMove={(d) => setRules(moveRule(draft.rules, i, d))}
                            onRemove={() => setRules(draft.rules.filter((_, k) => k !== i))}
                        />
                    ))}
                    {canManage ? (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={firstTarget === null || draft.rules.length >= limits.rules}
                            onClick={() => firstTarget && setRules([...draft.rules, newRule(firstTarget)])}
                        >
                            <Plus aria-hidden />
                            {t('inbox.settings.addRule')}
                        </Button>
                    ) : null}
                </section>
                <section className="igr:grid igr:gap-4 igr:sm:grid-cols-2" aria-label={t('inbox.routing.rest')}>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="routing-method">{t('inbox.routing.methodLabel')}</Label>
                        <Select id="routing-method" disabled={!canManage} value={draft.routing.method} onChange={(e) => setRouting({ method: e.target.value as RoutingDraft['routing']['method'] })}>
                            {ROUTING_METHODS.map((m) => (
                                <option key={m} value={m}>
                                    {t(`inbox.routing.method.${m}`)}
                                </option>
                            ))}
                        </Select>
                        <p className="igr:text-caption igr:text-muted-foreground">{t(`inbox.routing.methodHelp.${draft.routing.method}`)}</p>
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="routing-max">{t('inbox.routing.maxOpen')}</Label>
                        <Input
                            id="routing-max"
                            inputMode="numeric"
                            disabled={!canManage}
                            placeholder={t('inbox.routing.noLimit')}
                            value={maxText}
                            onChange={(e) => {
                                setMaxText(e.target.value);
                                const v = parseMaxOpen(e.target.value, limits.max_open);
                                if (v !== 'invalid') setRouting({ max_open: v });
                            }}
                        />
                        <p className={max === 'invalid' ? 'igr:text-caption igr:text-destructive' : 'igr:text-caption igr:text-muted-foreground'}>
                            {max === 'invalid' ? t('inbox.routing.maxOpenInvalid', { max: limits.max_open }) : t('inbox.routing.maxOpenHelp')}
                        </p>
                    </div>
                    {/* Estas dos solo actúan al repartir (0.85.0): con el reparto apagado dicen por qué no se pueden tocar. */}
                    <Switch
                        checked={draft.routing.sticky}
                        disabled={!canManage || !draft.auto_assign}
                        onCheckedChange={(v) => setRouting({ sticky: v })}
                        label={t('inbox.routing.sticky')}
                        description={draft.auto_assign ? t('inbox.routing.stickyHelp', { days: limits.sticky_days }) : t('inbox.routing.needsAutoAssign')}
                    />
                    <Switch
                        checked={draft.routing.reopen_offline}
                        disabled={!canManage || !draft.auto_assign}
                        onCheckedChange={(v) => setRouting({ reopen_offline: v })}
                        label={t('inbox.routing.reopenOffline')}
                        description={draft.auto_assign ? t('inbox.routing.reopenOfflineHelp') : t('inbox.routing.needsAutoAssign')}
                    />
                </section>
            </CardContent>
            <SettingsFooter
                changed={canManage && (JSON.stringify(routingBody(draft)) !== JSON.stringify(routingBody(saved)) || maxText.trim() !== savedMax)}
                blocked={blocked}
                saving={save.isPending}
                label={t('inbox.settings.save')}
                onDiscard={() => {
                    setDraft(saved);
                    setMaxText(savedMax);
                }}
                onSave={() =>
                    save.mutate(routingBody(draft), {
                        onSuccess: () => toast.success(t('inbox.settings.saved')),
                        onError: (e) => {
                            const errors = isApiError(e, 'validation') ? Object.fromEntries(Object.entries(e.fieldErrors).filter(([key]) => key.endsWith('.when.says'))) : {};
                            setSaysErrors(errors);
                            if (Object.keys(errors).length === 0) toast.error(errorMessage(e, t));
                        },
                    })
                }
            />
        </Card>
    );
}

function RuleRow({
    index,
    count,
    rule,
    problem,
    saysError,
    people,
    teams,
    accounts,
    labelMax,
    disabled,
    onChange,
    onMove,
    onRemove,
}: {
    index: number;
    count: number;
    rule: RoutingRule;
    problem: ReturnType<typeof ruleProblem>;
    saysError: string | undefined;
    people: InboxAgent[];
    teams: InboxTeam[];
    accounts: RoutingAccount[];
    labelMax: number;
    disabled: boolean;
    onChange: (rule: RoutingRule) => void;
    onMove: (delta: -1 | 1) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const used = shownConditions(rule.when);
    const next = nextCondition(rule.when);
    const setWhen = (patch: RoutingRule['when']) => onChange({ ...rule, when: { ...rule.when, ...patch } });

    return (
        <div className="igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-3" data-testid="routing-rule">
            <div className="igr:flex igr:items-center igr:gap-1">
                <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('inbox.routing.ruleN', { n: index + 1 })}</span>
                <span className="igr:flex-1" />
                {!disabled ? (
                    <>
                        <Button size="icon" variant="ghost" className="igr:size-7" disabled={index === 0} aria-label={t('inbox.routing.up')} onClick={() => onMove(-1)}>
                            <ArrowUp aria-hidden />
                        </Button>
                        <Button size="icon" variant="ghost" className="igr:size-7" disabled={index === count - 1} aria-label={t('inbox.routing.down')} onClick={() => onMove(1)}>
                            <ArrowDown aria-hidden />
                        </Button>
                        <Button size="icon" variant="ghost" className="igr:size-7" aria-label={t('inbox.settings.removeRule')} onClick={onRemove}>
                            <Trash2 aria-hidden />
                        </Button>
                    </>
                ) : null}
            </div>
            <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.routing.when')}</p>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                {used.filter((key) => key !== 'says').map((key) => (
                    <span key={key} className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:border igr:bg-card igr:py-0.5 igr:pr-0.5 igr:pl-2">
                        <span className="igr:text-caption">{t(`inbox.routing.condition.${key}`)}</span>
                        <ConditionValue condKey={key} rule={rule} accounts={accounts} labelMax={labelMax} disabled={disabled} onChange={setWhen} />
                        {!disabled ? (
                            <Button size="icon" variant="ghost" className="igr:size-6" aria-label={t('inbox.routing.removeCondition')} onClick={() => onChange({ ...rule, when: withoutCondition(rule.when, key) })}>
                                <X aria-hidden />
                            </Button>
                        ) : null}
                    </span>
                ))}
                {!disabled && next !== null ? (
                    <Select
                        aria-label={t('inbox.routing.addCondition')}
                        className="igr:h-7 igr:w-auto igr:text-caption"
                        value=""
                        onChange={(e) => {
                            const key = CONDITION_KEYS.find((k) => k === e.target.value);
                            if (key !== undefined) setWhen(conditionDefault(key, accounts));
                        }}
                    >
                        <option value="">{t('inbox.routing.addCondition')}</option>
                        {CONDITION_KEYS
                            .filter((k) => !used.includes(k) && (k !== 'account' || accounts.length > 0))
                            .map((k) => (
                                <option key={k} value={k}>
                                    {t(`inbox.routing.condition.${k}`)}
                                </option>
                            ))}
                    </Select>
                ) : null}
            </div>
            {rule.when.says !== undefined ? (
                <div className="igr:flex igr:items-start igr:gap-1.5">
                    <div className="igr:min-w-0 igr:flex-1">
                        <SaysField id={`rule-says-${index}`} value={rule.when.says} path={ROUTING_PATH} readOnly={disabled} error={saysError} hint={`${t('says.hint')} ${t('inbox.routing.saysHelp')}`} onChange={(says) => setWhen({ says })} />
                    </div>
                    {!disabled ? (
                        <Button size="icon" variant="ghost" className="igr:size-6" aria-label={t('inbox.routing.removeCondition')} onClick={() => onChange({ ...rule, when: withoutCondition(rule.when, 'says') })}>
                            <X aria-hidden />
                        </Button>
                    ) : null}
                </div>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <span className="igr:text-caption igr:text-muted-foreground">{t('inbox.routing.goesTo')}</span>
                <Select aria-label={t('inbox.routing.goesTo')} className="igr:h-8 igr:w-auto igr:min-w-44" disabled={disabled} value={targetValue(rule.to)} onChange={(e) => onChange({ ...rule, to: parseTarget(e.target.value) })}>
                    {teams.length > 0 ? (
                        <optgroup label={t('inbox.routing.teamsGroup')}>
                            {teams.map((tm) => (
                                <option key={tm.id} value={`team:${tm.id}`}>
                                    {tm.name}
                                </option>
                            ))}
                        </optgroup>
                    ) : null}
                    <optgroup label={t('inbox.routing.peopleGroup')}>
                        {people.map((p) => (
                            <option key={p.id} value={`user:${p.id}`}>
                                {p.name}
                            </option>
                        ))}
                    </optgroup>
                </Select>
            </div>
            {problem ? <p className="igr:text-caption igr:text-destructive">{t(`inbox.routing.problem.${problem}`)}</p> : null}
        </div>
    );
}

function ConditionValue({
    condKey,
    rule,
    accounts,
    labelMax,
    disabled,
    onChange,
}: {
    condKey: ConditionKey;
    rule: RoutingRule;
    accounts: RoutingAccount[];
    labelMax: number;
    disabled: boolean;
    onChange: (patch: RoutingRule['when']) => void;
}) {
    const { t } = useTranslation();
    const label = t(`inbox.routing.condition.${condKey}`);
    const cls = 'igr:h-6 igr:w-auto igr:border-0 igr:bg-background igr:py-0 igr:text-caption';
    switch (condKey) {
        case 'channel':
            return (
                <Select aria-label={label} className={cls} disabled={disabled} value={rule.when.channel ?? 'whatsapp'} onChange={(e) => onChange({ channel: e.target.value as RoutingRule['when']['channel'] })}>
                    {RULE_CHANNELS.map((c) => (
                        <option key={c} value={c}>
                            {t(`inbox.routing.channel.${c}`)}
                        </option>
                    ))}
                </Select>
            );
        case 'account':
            return (
                <Select aria-label={label} className={cls} disabled={disabled} value={rule.when.account ?? ''} onChange={(e) => onChange({ account: e.target.value })}>
                    {accounts.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.name}
                        </option>
                    ))}
                </Select>
            );
        case 'intent':
            return (
                <Select aria-label={label} className={cls} disabled={disabled} value={rule.when.intent ?? 'purchase'} onChange={(e) => onChange({ intent: e.target.value as RoutingRule['when']['intent'] })}>
                    {RULE_INTENTS.map((x) => (
                        <option key={x} value={x}>
                            {t(`inbox.intent.${x}`)}
                        </option>
                    ))}
                </Select>
            );
        case 'label':
            return (
                <Input
                    aria-label={label}
                    className={`${cls} igr:w-28`}
                    disabled={disabled}
                    maxLength={labelMax}
                    placeholder={t('inbox.routing.labelPlaceholder')}
                    value={rule.when.label ?? ''}
                    onChange={(e) => onChange({ label: e.target.value })}
                />
            );
        case 'from_ad':
        case 'says':
            return null;
        case 'hours':
            return (
                <Select aria-label={label} className={cls} disabled={disabled} value={rule.when.hours ?? 'out'} onChange={(e) => onChange({ hours: e.target.value as 'in' | 'out' })}>
                    <option value="in">{t('inbox.routing.hours.in')}</option>
                    <option value="out">{t('inbox.routing.hours.out')}</option>
                </Select>
            );
    }
}
