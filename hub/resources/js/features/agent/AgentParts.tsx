import { Check, ChevronDown, PenLine, Share2, TicketPercent, Undo2, UsersRound } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useAgentActions } from './actionsApi';
import {
    AGENT_LIMITS,
    type AgentBadge,
    type AgentDraft,
    agentDraftProblem,
    agentLabel,
    agentSettingsView,
    agentState,
    type AgentRow,
    agentUpdateBase,
    agentUpdatePayload,
    applySettingsPatch,
    customizeStart,
    draftOfAgent,
    inherits,
    isEmptyUpdate,
    MAIN_AGENT,
    normalizeAgent,
    type OwnField,
    sharedSections,
} from './agents';
import { agentsKeys, useAgent, useUpdateAgent } from './agentsApi';
import { AVATARS } from './logic';
import { conditionText } from './procedures';
import { SectionsEditor } from './Sections';
import { FollowUpSection } from './FollowUp';
import { PersonalitySection, SkillsCard, StudioCard } from './Studio';
import type { AgentSettings } from './types';

/*
 * Varios agentes en el estudio (0.23.0, docs/diseno/varios-agentes.md §2): el selector de agente, el aviso de lo que se
 * comparte y el editor de lo que cada agente personaliza. Lo que el agente no define usa lo del principal: se ve con sus
 * valores, sin poder cambiarlo, y «Personalizar» lo copia para cambiarlo solo para ese agente.
 */

/* ---- El agente que se está editando ---- */

export interface AgentEditor {
    key: string;
    loading: boolean;
    error: unknown;
    retry: () => void;
    name: string;
    draft: AgentDraft | null;
    change: (fn: (d: AgentDraft) => AgentDraft) => void;
    dirty: boolean;
    problem: ReturnType<typeof agentDraftProblem>;
    errors: Record<string, string>;
    /** Con `overwrite`, aunque otra persona haya cambiado lo mismo. */
    save: (overwrite?: boolean) => void;
    saving: boolean;
    discard: () => void;
    /** Otra persona cambió lo mismo: falta elegir con cuál se queda (`ConflictDialog`). */
    conflict: boolean;
    closeConflict: () => void;
    takeTheirs: () => void;
}

/** Lo del agente elegido, con sus cambios sin guardar (se conservan al moverse entre las partes del estudio). */
export function useAgentEditor(agentKey: string): AgentEditor {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const detail = useAgent(workspace.id, agentKey === MAIN_AGENT ? null : agentKey);
    const update = useUpdateAgent(workspace.id);
    // `from`: cómo estaba al empezar a cambiarlo; lo que otra persona guarde después no se cuenta como un cambio de esta.
    const [edit, setEdit] = useState<{ key: string; draft: AgentDraft; from: AgentRow } | null>(null);
    const [conflict, setConflict] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const loaded = detail.data?.agent ?? null;
    const editing = edit !== null && edit.key === agentKey ? edit : null;
    const original = editing?.from ?? loaded;
    const draft = editing?.draft ?? (original ? draftOfAgent(original) : null);
    const payload = original && draft ? agentUpdatePayload(original, draft) : {};
    const dirty = editing !== null && !isEmptyUpdate(payload);
    return {
        key: agentKey,
        loading: detail.isPending && agentKey !== MAIN_AGENT,
        error: detail.isError ? detail.error : detail.data === null ? new Error('not_found') : null,
        retry: () => void detail.refetch(),
        name: original ? agentLabel(original) : '',
        draft,
        change: (fn) => {
            if (draft && original) setEdit({ key: agentKey, draft: fn(draft), from: original });
        },
        dirty,
        problem: draft ? agentDraftProblem(draft) : null,
        errors,
        saving: update.isPending,
        discard: () => {
            setEdit(null);
            setErrors({});
        },
        conflict,
        closeConflict: () => setConflict(false),
        takeTheirs: () => {
            setConflict(false);
            setEdit(null);
            void detail.refetch();
        },
        save: (overwrite = false) => {
            if (!original || isEmptyUpdate(payload)) return;
            setErrors({});
            update.mutate(
                { key: agentKey, input: payload, base: agentUpdateBase(original, payload), overwrite },
                {
                    onSuccess: (res) => {
                        setConflict(false);
                        const saved = normalizeAgent(res?.agent);
                        if (saved) qc.setQueryData(agentsKeys.detail(workspace.id, agentKey), (old: unknown) => (old && typeof old === 'object' ? { ...old, agent: saved } : old));
                        setEdit(null);
                        toast.success(t('agent.agents.saved', { name: saved ? agentLabel(saved) : agentLabel(original) }));
                    },
                    onError: (e) => {
                        if (isApiError(e, 'draft_conflict')) return setConflict(true);
                        setConflict(false);
                        if (isApiError(e, 'validation')) setErrors(e.fieldErrors);
                        toast.error(errorMessage(e, t));
                    },
                },
            );
        },
    };
}

/* ---- Selector y avisos ---- */

/** «Principal ▾»: con qué agente se ve y se edita lo de cada uno (`?agente=`). Solo se muestra si hay agentes. */
export function AgentSelector({
    value,
    main,
    agents,
    onChange,
    onManage,
}: {
    value: string;
    main: AgentBadge;
    agents: readonly (AgentBadge & { status: 'active' | 'paused'; is_new: boolean; pending_delete: boolean })[];
    onChange: (key: string) => void;
    onManage: () => void;
}) {
    const { t } = useTranslation();
    const current = value === MAIN_AGENT ? main : (agents.find((a) => a.key === value) ?? main);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button type="button" variant="outline" className="igr:max-w-full igr:justify-between" aria-label={t('agent.agents.selector.label', { name: agentLabel(current) })}>
                    <span className="igr:text-base igr:leading-none" aria-hidden>
                        {current.avatar?.trim() || '🤖'}
                    </span>
                    <span className="igr:truncate">{current.key === MAIN_AGENT ? t('agent.agents.main') : current.name}</span>
                    <ChevronDown aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:max-w-[calc(100vw-2rem)]">
                <DropdownMenuLabel>{t('agent.agents.selector.title')}</DropdownMenuLabel>
                <DropdownMenuItem onSelect={() => onChange(MAIN_AGENT)}>
                    <span aria-hidden>{main.avatar?.trim() || '🤖'}</span>
                    <span className="igr:min-w-0 igr:flex-1 igr:truncate">{t('agent.agents.main')}</span>
                    {value === MAIN_AGENT ? <Check aria-hidden /> : null}
                </DropdownMenuItem>
                {agents.map((a) => {
                    const state = agentState(a);
                    return (
                        <DropdownMenuItem key={a.key} onSelect={() => onChange(a.key)}>
                            <span aria-hidden>{a.avatar?.trim() || '🤖'}</span>
                            <span className="igr:min-w-0 igr:flex-1 igr:truncate">{a.name}</span>
                            {state !== 'active' ? <span className="igr:text-xs igr:text-muted-foreground">{t(`agent.agents.state.${state}`)}</span> : null}
                            {value === a.key ? <Check aria-hidden /> : null}
                        </DropdownMenuItem>
                    );
                })}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={onManage}>
                    <UsersRound aria-hidden />
                    {t('agent.agents.selector.manage')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** «Compartido por todos los agentes»: lo que se cambia aquí lo usan el principal y los demás. */
export function SharedNotice({ className }: { className?: string }) {
    const { t } = useTranslation();
    return (
        <p className={cn('igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-support igr:text-muted-foreground', className)}>
            <Share2 className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
            <span>
                <span className="igr:font-medium igr:text-foreground">{t('agent.agents.shared')}</span> {t('agent.agents.sharedHelp')}
            </span>
        </p>
    );
}

/**
 * Una parte que el agente puede tomar del principal: heredada se ve con los valores del principal sin poder cambiarse,
 * con «Personalizar»; personalizada, con «Volver a usar lo del principal» (que guarda `null`).
 */
export function InheritBlock({
    title,
    agentName,
    inherited,
    onCustomize,
    onInherit,
    children,
}: {
    title: string;
    agentName: string;
    inherited: boolean;
    onCustomize: () => void;
    onInherit: () => void;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    return (
        <section className={cn('igr:space-y-3 igr:rounded-xl igr:border igr:p-3 igr:sm:p-4', inherited ? 'igr:border-dashed igr:bg-muted/30' : 'igr:border-primary/30 igr:bg-brand-soft/20')} aria-label={title}>
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <h3 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                        {title}
                        <Badge variant={inherited ? 'outline' : 'brand'}>{inherited ? t('agent.agents.inherit.badge') : t('agent.agents.inherit.ownBadge')}</Badge>
                    </h3>
                    <p className="igr:mt-0.5 igr:text-xs igr:text-muted-foreground">{inherited ? t('agent.agents.inherit.help', { name: agentName }) : t('agent.agents.inherit.ownHelp', { name: agentName })}</p>
                </div>
                {inherited ? (
                    <Button type="button" size="sm" variant="outline" onClick={onCustomize}>
                        <PenLine aria-hidden />
                        {t('agent.agents.inherit.customize')}
                    </Button>
                ) : (
                    <Button type="button" size="sm" variant="ghost" onClick={onInherit}>
                        <Undo2 aria-hidden />
                        {t('agent.agents.inherit.useMain')}
                    </Button>
                )}
            </div>
            <fieldset disabled={inherited} className={cn('igr:min-w-0', inherited && 'igr:opacity-75')}>
                <legend className="igr:sr-only">{title}</legend>
                {children}
            </fieldset>
        </section>
    );
}

/* ---- Lo de cada agente, por parte ---- */

export interface AgentPartContext {
    principal: AgentSettings;
    store: boolean;
    services: boolean;
    bookings: boolean;
}

/** Lo que muestra cada parte del estudio cuando se edita otro agente (`section`/`part` de la URL). */
export function AgentPart({ editor, part, ctx }: { editor: AgentEditor; part: 'personalidad' | 'instrucciones' | 'habilidades' | 'acciones' | 'seguimiento'; ctx: AgentPartContext }) {
    const { t } = useTranslation();
    if (editor.error) return <ErrorState error={editor.error} onRetry={editor.retry} />;
    if (editor.loading || !editor.draft) {
        return (
            <div className="igr:space-y-3" aria-busy>
                <Skeleton className="igr:h-28 igr:rounded-xl" />
                <Skeleton className="igr:h-40 igr:rounded-xl" />
            </div>
        );
    }
    const draft = editor.draft;
    const view = agentSettingsView(ctx.principal, draft);
    const set = (patch: Partial<AgentSettings>) => editor.change((d) => applySettingsPatch(d, patch));
    const block = (field: OwnField, title: string, children: ReactNode, activeActions?: readonly string[]) => (
        <InheritBlock
            title={title}
            agentName={editor.name}
            inherited={inherits(draft.own, field)}
            onCustomize={() => editor.change((d) => ({ ...d, own: { ...d.own, [field]: customizeStart(field, ctx.principal, activeActions) } }))}
            onInherit={() => editor.change((d) => ({ ...d, own: { ...d.own, [field]: null } }))}
        >
            {children}
        </InheritBlock>
    );

    if (part === 'personalidad') {
        return (
            <div className="igr:space-y-4">
                <AgentIdentityCard editor={editor} draft={draft} />
                {block(
                    'persona_name',
                    t('agent.page.tone.personaName'),
                    <div>
                        <Label htmlFor="agent-own-persona" className="igr:sr-only">
                            {t('agent.page.tone.personaName')}
                        </Label>
                        <Input id="agent-own-persona" maxLength={40} placeholder={t('agent.page.tone.personaPlaceholder')} value={view.persona_name ?? ''} onChange={(e) => set({ persona_name: e.target.value })} />
                        <p className="igr:mt-1.5 igr:text-xs igr:text-muted-foreground">{t('agent.agents.personaHelp')}</p>
                    </div>,
                )}
                {block('personality', t('agent.agents.parts.personality'), <PersonalitySection s={view} set={set} styleOnly />)}
            </div>
        );
    }
    if (part === 'instrucciones') {
        const shared = sharedSections(ctx.principal);
        return (
            <div className="igr:max-w-4xl igr:space-y-4">
                {shared.length > 0 ? (
                    <StudioCard title={t('agent.agents.sharedSectionsTitle')} description={t('agent.agents.sharedSectionsHelp')}>
                        <ul className="igr:space-y-2">
                            {shared.map((sec) => {
                                const when = conditionText(t, sec.conditions);
                                return (
                                    <li key={sec.key} className="igr:rounded-lg igr:border igr:bg-muted/30 igr:p-3">
                                        <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                                            {sec.title || t('agent.sections.titlePlaceholder')}
                                            {when !== '' ? <Badge variant="info">{when}</Badge> : null}
                                        </p>
                                        <p className="igr:mt-1 igr:line-clamp-4 igr:whitespace-pre-wrap igr:text-xs igr:text-muted-foreground">{sec.body}</p>
                                    </li>
                                );
                            })}
                        </ul>
                    </StudioCard>
                ) : null}
                {block('instruction_sections', t('agent.agents.parts.instructions'), <SectionsEditor s={view} set={set} errors={editor.errors} dirty={editor.dirty} reviewable={false} title={t('agent.agents.ownSectionsTitle')} />)}
            </div>
        );
    }
    if (part === 'habilidades') {
        return (
            <div className="igr:space-y-4">
                {block('skills', t('agent.studio.skills.title'), <SkillsCard s={view} set={set} store={ctx.store} services={ctx.services} bookings={ctx.bookings} />)}
                {ctx.store ? block('discount_rules', t('agent.settings.discountTitle'), <DiscountFields value={view.discount_rules} onChange={(discount_rules) => set({ discount_rules })} />) : null}
                {block(
                    'max_steps',
                    t('agent.settings.maxSteps'),
                    <div>
                        <Label htmlFor="agent-own-steps" className="igr:sr-only">
                            {t('agent.settings.maxSteps')}
                        </Label>
                        <Input id="agent-own-steps" className="igr:w-24" type="number" min={2} max={10} value={view.max_steps} onChange={(e) => set({ max_steps: Number(e.target.value) })} />
                        <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('agent.settings.maxStepsHelp')}</p>
                    </div>,
                )}
            </div>
        );
    }
    if (part === 'acciones') return <AgentActionsPart editor={editor} draft={draft} principal={ctx.principal} />;
    return block('follow_up', t('agent.studio.parts.atiende.seguimiento'), <FollowUpSection s={view} set={set} />);
}

/** Nombre, emoji y para qué sirve: siempre del agente (los demás agentes leen «para qué sirve» para saber cuándo pasarle el chat). */
function AgentIdentityCard({ editor, draft }: { editor: AgentEditor; draft: AgentDraft }) {
    const { t } = useTranslation();
    const set = (patch: Partial<AgentDraft>) => editor.change((d) => ({ ...d, ...patch }));
    return (
        <StudioCard title={t('agent.agents.identity.title')} description={t('agent.agents.identity.help')}>
            <div>
                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                    <Label htmlFor="agent-own-name">{t('agent.agents.identity.name')}</Label>
                    <span className="igr:text-xs igr:text-muted-foreground igr:tabular-nums">{t('agent.procedures.count', { count: draft.name.length, max: AGENT_LIMITS.name })}</span>
                </div>
                <Input id="agent-own-name" className="igr:mt-1.5" maxLength={AGENT_LIMITS.name} value={draft.name} onChange={(e) => set({ name: e.target.value })} aria-invalid={editor.problem === 'name'} />
                <FieldError message={editor.errors.name ?? (editor.problem === 'name' ? t('agent.agents.errors.name') : undefined)} />
            </div>
            <fieldset>
                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.studio.personality.avatar')}</legend>
                <div className="igr:flex igr:flex-wrap igr:gap-1.5" role="radiogroup" aria-label={t('agent.studio.personality.avatar')}>
                    {[...new Set([...(draft.avatar && !(AVATARS as readonly string[]).includes(draft.avatar) ? [draft.avatar] : []), ...AVATARS])].map((a) => (
                        <button
                            key={a}
                            type="button"
                            role="radio"
                            aria-checked={draft.avatar === a}
                            aria-label={a}
                            onClick={() => set({ avatar: a })}
                            className={cn(
                                'igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-xl igr:border igr:bg-card igr:text-xl igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                draft.avatar === a ? 'igr:border-primary igr:bg-brand-soft igr:ring-1 igr:ring-primary' : 'igr:hover:bg-accent',
                            )}
                        >
                            {a}
                        </button>
                    ))}
                </div>
            </fieldset>
            <div>
                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                    <Label htmlFor="agent-own-description">{t('agent.agents.identity.description')}</Label>
                    <span className={cn('igr:text-xs igr:tabular-nums', draft.description.length > AGENT_LIMITS.description ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                        {t('agent.procedures.count', { count: draft.description.length, max: AGENT_LIMITS.description })}
                    </span>
                </div>
                <Textarea
                    id="agent-own-description"
                    className="igr:mt-1.5"
                    rows={3}
                    value={draft.description}
                    placeholder={t('agent.agents.identity.descriptionPlaceholder')}
                    onChange={(e) => set({ description: e.target.value })}
                />
                <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('agent.agents.identity.descriptionHelp')}</p>
                <FieldError message={editor.errors.description} />
            </div>
        </StudioCard>
    );
}

function DiscountFields({ value, onChange }: { value: AgentSettings['discount_rules']; onChange: (v: AgentSettings['discount_rules']) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const set = (patch: Partial<AgentSettings['discount_rules']>) => onChange({ ...value, ...patch });
    return (
        <div className="igr:space-y-3">
            <Switch checked={value.enabled} onCheckedChange={(enabled) => set({ enabled })} label={t('agent.settings.discountEnabled')} description={t('agent.settings.discountDescription')} />
            {value.enabled ? (
                <div className="igr:grid igr:gap-3 igr:md:grid-cols-2">
                    <div>
                        <Label htmlFor="agent-own-coupon">{t('agent.settings.couponCode')}</Label>
                        <Input id="agent-own-coupon" className="igr:mt-1.5" maxLength={40} value={value.coupon_code ?? ''} onChange={(e) => set({ coupon_code: e.target.value })} />
                    </div>
                    <div>
                        <Label htmlFor="agent-own-min">{t('agent.settings.minSubtotal')}</Label>
                        <MoneyInput id="agent-own-min" wrapperClassName="igr:mt-1.5" currency={workspace.currency} locale={workspace.locale} value={value.min_subtotal} onValueChange={(v) => set({ min_subtotal: v })} />
                    </div>
                    <div className="igr:md:col-span-2">
                        <Label htmlFor="agent-own-discount">{t('agent.settings.discountText')}</Label>
                        <Input
                            id="agent-own-discount"
                            className="igr:mt-1.5"
                            maxLength={160}
                            placeholder={t('agent.settings.discountPlaceholder')}
                            value={value.description ?? ''}
                            onChange={(e) => set({ description: e.target.value })}
                        />
                    </div>
                </div>
            ) : (
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                    <TicketPercent className="igr:size-3.5" aria-hidden />
                    {t('agent.agents.noDiscount')}
                </p>
            )}
        </div>
    );
}

/** «Lo que hace» → «Acciones» de un agente: cuáles de las acciones activas puede usar (se crean en el principal). */
function AgentActionsPart({ editor, draft, principal }: { editor: AgentEditor; draft: AgentDraft; principal: AgentSettings }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useAgentActions(workspace.id);
    if (list.isError) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (list.isPending) return <Skeleton className="igr:h-32 igr:rounded-xl" />;
    const active = list.data.actions.filter((a) => a.status === 'active');
    const chosen = draft.own.actions;
    const inherited = chosen === null;
    const toggle = (key: string, on: boolean) =>
        editor.change((d) => {
            const now = d.own.actions ?? active.map((a) => a.key);
            return { ...d, own: { ...d.own, actions: on ? [...new Set([...now, key])] : now.filter((k) => k !== key) } };
        });
    return (
        <div className="igr:space-y-4">
            <InheritBlock
                title={t('agent.agents.actionsTitle')}
                agentName={editor.name}
                inherited={inherited}
                onCustomize={() =>
                    editor.change((d) => ({
                        ...d,
                        own: {
                            ...d.own,
                            actions: customizeStart(
                                'actions',
                                principal,
                                active.map((a) => a.key),
                            ),
                        },
                    }))
                }
                onInherit={() => editor.change((d) => ({ ...d, own: { ...d.own, actions: null } }))}
            >
                {active.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('agent.agents.noActions')}</p>
                ) : (
                    <ul className="igr:divide-y igr:rounded-lg igr:border igr:bg-card">
                        {active.map((a) => {
                            const on = inherited || chosen.includes(a.key);
                            return (
                                <li key={a.id} className="igr:flex igr:items-start igr:gap-3 igr:px-3 igr:py-2.5">
                                    <Checkbox id={`agent-action-${a.key}`} checked={on} onChange={(e) => toggle(a.key, e.target.checked)} className="igr:mt-0.5" />
                                    <label htmlFor={`agent-action-${a.key}`} className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:text-support igr:font-medium">{a.name}</span>
                                        <span className="igr:block igr:text-xs igr:text-muted-foreground">{a.when}</span>
                                    </label>
                                    <Badge variant="outline">{t(`agent.actions.kinds.${a.kind}`)}</Badge>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </InheritBlock>
            <Callout tone="neutral">{t('agent.agents.actionsWhere')}</Callout>
        </div>
    );
}

/** La barra de guardar de un agente: aparte de la del principal (cada uno se guarda por su lado, en el borrador). */
export function AgentSaveBar({ editor, raised }: { editor: AgentEditor; raised: boolean }) {
    const { t } = useTranslation();
    if (!editor.dirty) return null;
    return (
        <div className={cn('igr:sticky igr:z-10 igr:flex igr:justify-end', raised ? 'igr:bottom-20' : 'igr:bottom-3')}>
            <div className="igr:flex igr:w-full igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:rounded-xl igr:border igr:border-primary/30 igr:bg-card igr:px-4 igr:py-3 igr:shadow-lg igr:sm:w-auto">
                <span className="igr:text-support igr:text-muted-foreground">{t('agent.agents.unsaved', { name: editor.name })}</span>
                <div className="igr:flex igr:gap-2">
                    <Button type="button" variant="ghost" onClick={editor.discard}>
                        {t('agent.agents.discardEdits')}
                    </Button>
                    <Button type="button" onClick={() => editor.save()} loading={editor.saving} disabled={editor.problem !== null}>
                        {t('agent.agents.save')}
                    </Button>
                </div>
            </div>
        </div>
    );
}
