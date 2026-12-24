import { ArrowRight, CheckCheck, Clock, Filter, type LucideIcon, Plus, Tag, X } from 'lucide-react';
import { type ReactNode, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Select } from '@/components/ui/input';
import { useLeadSettings } from '@/features/leads/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useInboxAgents, useInboxSettings } from '../api';
import { LATER_PRESETS, type LaterPresetKey } from '../later';
import { outcomeOf } from '../outcomes/outcomes';
import { useInboxTeams } from '../routing';
import type { QuickReply } from '../types';
import { LabelBox, useLabelName } from './LabelBox';
import { MAX_STEP_LABELS, STEP_KEYS, type StepKey, type StepsDraft, stepsDraft, withoutStep, withStep } from './steps';

const ICONS: Record<StepKey, LucideIcon> = { add: Tag, remove: Tag, stage: Filter, assign: ArrowRight, snooze: Clock, close: CheckCheck };

/**
 * «Y además» al crear o editar una respuesta rápida (0.88.0, docs/diseno/equipo-en-orden.md §2.3): un renglón por cada cosa que se hace con el
 * chat, y «Agregar» con las que faltan. `saved`: la respuesta como está guardada, para decir al lado de cada una si ya no se puede.
 */
export function StepsEditor({ value, onChange, saved }: { value: StepsDraft; onChange: (next: StepsDraft) => void; saved: QuickReply | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const addRef = useRef<HTMLButtonElement>(null);
    // El que se acaba de agregar toma el foco: se sigue llenando ahí mismo.
    const [added, setAdded] = useState<StepKey | null>(null);
    const funnels = !Array.isArray(workspace.modules) || workspace.modules.includes('services');
    const used = STEP_KEYS.filter((key) => value[key] !== undefined);
    const left = STEP_KEYS.filter((key) => value[key] === undefined && (key !== 'stage' || funnels));
    const was = stepsDraft(saved?.steps);
    const problem = (key: StepKey) => (value[key] !== undefined && value[key] === was[key] ? (saved?.does?.find((d) => d.type === key)?.problem ?? null) : null);
    const set = (change: Partial<StepsDraft>) => onChange({ ...value, ...change });
    const field = (key: StepKey) => `${id}-${key}`;
    const control = (key: StepKey): ReactNode => {
        const title = t(`inboxBulk.steps.names.${key}`);
        if (key === 'add' || key === 'remove') return <LabelsStep id={field(key)} title={title} value={value[key] ?? []} openNow={added === key} onChange={(labels) => set({ [key]: labels })} />;
        if (key === 'assign') return <AssignStep id={field(key)} value={value.assign ?? ''} onChange={(assign) => set({ assign })} />;
        if (key === 'stage') return <StageStep id={field(key)} value={value.stage ?? ''} onChange={(stage) => set({ stage })} />;
        if (key === 'close') return <CloseStep id={field(key)} value={value.close ?? ''} onChange={(close) => set({ close })} />;
        return (
            <Select id={field(key)} value={value.snooze} onChange={(e) => set({ snooze: e.target.value as LaterPresetKey })}>
                {LATER_PRESETS.map((preset) => (
                    <option key={preset} value={preset}>
                        {t(`inbox.later.presets.${preset}`)}
                    </option>
                ))}
            </Select>
        );
    };
    return (
        <div role="group" aria-labelledby={`${id}-title`} aria-describedby={`${id}-help`} className="igr:space-y-2">
            <div>
                <p id={`${id}-title`} className="igr:text-support igr:font-medium">
                    {t('inboxBulk.steps.title')}
                </p>
                <p id={`${id}-help`} className="igr:text-caption igr:text-muted-foreground">
                    {t('inboxBulk.steps.help')}
                </p>
            </div>
            {used.length > 0 ? (
                <ul className="igr:divide-y igr:rounded-lg igr:border igr:bg-card">
                    {used.map((key) => {
                        const Icon = ICONS[key];
                        const name = t(`inboxBulk.steps.names.${key}`);
                        const why = problem(key);
                        return (
                            <li key={key} className="igr:flex igr:items-start igr:gap-2 igr:py-2 igr:pr-1.5 igr:pl-3">
                                <div className="igr:min-w-0 igr:flex-1 igr:sm:grid igr:sm:grid-cols-[11rem_minmax(0,1fr)] igr:sm:gap-x-2">
                                    <div className="igr:flex igr:min-h-9 igr:items-center igr:gap-2 igr:text-support">
                                        <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                        {key === 'add' || key === 'remove' ? <span>{name}</span> : <label htmlFor={field(key)}>{name}</label>}
                                    </div>
                                    <div className="igr:min-w-0">
                                        {control(key)}
                                        {why !== null ? <p className="igr:mt-1 igr:text-caption igr:text-warning">{why}</p> : null}
                                    </div>
                                </div>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    className="igr:shrink-0"
                                    aria-label={t('inboxBulk.steps.remove', { name })}
                                    onClick={() => {
                                        onChange(withoutStep(value, key));
                                        window.requestAnimationFrame(() => addRef.current?.focus());
                                    }}
                                >
                                    <X aria-hidden />
                                </Button>
                            </li>
                        );
                    })}
                </ul>
            ) : null}
            {left.length > 0 ? (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button ref={addRef} type="button" size="sm" variant="outline">
                            <Plus aria-hidden />
                            {t('inboxBulk.steps.add')}
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="start"
                        onCloseAutoFocus={(e) => {
                            if (added === null) return;
                            e.preventDefault();
                            document.getElementById(field(added))?.focus();
                            setAdded(null);
                        }}
                    >
                        {left.map((key) => {
                            const Icon = ICONS[key];
                            return (
                                <DropdownMenuItem
                                    key={key}
                                    onSelect={() => {
                                        onChange(withStep(value, key));
                                        setAdded(key);
                                    }}
                                >
                                    <Icon aria-hidden />
                                    {t(`inboxBulk.steps.names.${key}`)}
                                </DropdownMenuItem>
                            );
                        })}
                    </DropdownMenuContent>
                </DropdownMenu>
            ) : null}
        </div>
    );
}

/** Las etiquetas elegidas, cada una con su ✕, y el cuadro para elegir más. */
function LabelsStep({ id, title, value, openNow, onChange }: { id: string; title: string; value: string[]; openNow: boolean; onChange: (labels: string[]) => void }) {
    const { t } = useTranslation();
    const name = useLabelName();
    const [open, setOpen] = useState(openNow);
    const full = value.length >= MAX_STEP_LABELS;
    const toggle = (label: string) => onChange(value.includes(label) ? value.filter((l) => l !== label) : [...value, label]);
    return (
        <div role="group" aria-label={title} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:py-0.5">
            {value.length > 0 ? (
                <ul className="igr:flex igr:max-w-full igr:flex-wrap igr:gap-1.5">
                    {value.map((label) => (
                        <li key={label} className="igr:flex igr:h-8 igr:max-w-full igr:items-center igr:rounded-full igr:border igr:bg-muted/60 igr:pl-3 igr:text-support">
                            <span className="igr:truncate">{name(label)}</span>
                            <button
                                type="button"
                                aria-label={t('inboxBulk.steps.removeLabel', { label: name(label) })}
                                onClick={() => toggle(label)}
                                className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:size-10"
                            >
                                <X className="igr:size-3.5" aria-hidden />
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
            <DropdownMenu open={open} onOpenChange={setOpen}>
                <DropdownMenuTrigger asChild aria-haspopup="dialog">
                    <Button id={id} type="button" size="sm" variant="outline">
                        {t('inboxBulk.steps.pickLabels')}
                    </Button>
                </DropdownMenuTrigger>
                <LabelBox
                    title={title}
                    first={value}
                    state={(label) => value.includes(label)}
                    blocked={(label) => full && !value.includes(label)}
                    canAdd={!full}
                    onToggle={toggle}
                    onAdd={toggle}
                    onDone={() => setOpen(false)}
                >
                    {full ? <p className="igr:px-2 igr:text-caption igr:text-muted-foreground">{t('inboxBulk.steps.maxLabels', { count: MAX_STEP_LABELS })}</p> : null}
                </LabelBox>
            </DropdownMenu>
        </div>
    );
}

/** A quién pasa el chat: un equipo o una persona, como en las reglas del reparto. */
function AssignStep({ id, value, onChange }: { id: string; value: string; onChange: (value: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const agents = useInboxAgents(workspace.id, false).data?.data ?? [];
    const teams = useInboxTeams(workspace.id).data?.data ?? [];
    return (
        <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
            <option value="">{t('inboxBulk.steps.pickWho')}</option>
            {teams.length > 0 ? (
                <optgroup label={t('inbox.routing.teamsGroup')}>
                    {teams.map((team) => (
                        <option key={team.id} value={`team:${team.id}`}>
                            {team.name}
                        </option>
                    ))}
                </optgroup>
            ) : null}
            <optgroup label={t('inbox.routing.peopleGroup')}>
                {agents.map((person) => (
                    <option key={person.id} value={`user:${person.id}`}>
                        {person.name}
                    </option>
                ))}
            </optgroup>
        </Select>
    );
}

/** Cómo termina el chat que se cierra: los del negocio, o sin decirlo si no lo pide. El guardado que ya no se ofrece se sigue viendo. */
function CloseStep({ id, value, onChange }: { id: string; value: string; onChange: (value: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const close = useInboxSettings(workspace.id).data?.close;
    const saved = close?.outcomes.some((o) => o.key === value) ? null : outcomeOf(close, value);
    return (
        <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
            <option value="">{t(close?.mode === 'required' ? 'inboxBulk.steps.pickOutcome' : 'inboxBulk.steps.noOutcome')}</option>
            {[...(close?.outcomes ?? []), ...(saved ? [saved] : [])].map((o) => (
                <option key={o.key} value={o.key}>
                    {o.name}
                </option>
            ))}
        </Select>
    );
}

/** Las etapas abiertas de cada embudo: ganado y perdido se marcan en el chat, porque piden el valor o el motivo. */
function StageStep({ id, value, onChange }: { id: string; value: string; onChange: (value: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const funnels = useLeadSettings(workspace.id).data?.pipelines ?? [];
    const stages = (funnel: (typeof funnels)[number]) =>
        funnel.stages
            .filter((stage) => stage.kind === 'open')
            .map((stage) => (
                <option key={stage.key} value={`${funnel.id}:${stage.key}`}>
                    {stage.label}
                </option>
            ));
    return (
        <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
            <option value="">{t('inboxBulk.steps.pickStage')}</option>
            {funnels.length === 1
                ? funnels.map(stages)
                : funnels.map((funnel) => (
                      <optgroup key={funnel.id} label={funnel.name}>
                          {stages(funnel)}
                      </optgroup>
                  ))}
        </Select>
    );
}
