import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Field } from '@/components/ui/field';
import { Fold } from '@/components/ui/fold';
import { Input, Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { serverProblems } from '@/lib/forms';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useCaseSettings, useSaveCaseSettings } from './api';
import { useCaseForm } from './form/api';
import { useCasePeople, useCaseTeams } from './people';
import { moveStep, overLegal, STEP_KINDS, type SettingsForm, settingsForm, settingsPatch, settingsProblems, type StepKind, stepLabels, type StepRow, stepRow } from './settings';
import { CASE_KINDS, type CaseKind, type CaseSettingsData } from './types';
import { KIND_ICONS } from './words';

/**
 * Cómo se atienden los casos (0.91.0): de qué puede tratarse y en cuántos días se responde, quién los recibe, los pasos de una devolución o una
 * garantía, sin promociones mientras alguien reclama y si «Casos» sale en el menú antes del primero. Los casos abiertos no cambian.
 */
export function CaseRules() {
    const { workspace } = useWorkspace();
    const settings = useCaseSettings(workspace.id);
    if (settings.isPending) {
        return (
            <div className="igr:grid igr:gap-4 igr:xl:grid-cols-[minmax(0,6fr)_minmax(0,5fr)]" aria-busy>
                <Skeleton className="igr:h-[430px] igr:rounded-xl" />
                <Skeleton className="igr:h-64 igr:rounded-xl" />
            </div>
        );
    }
    if (blockedByError(settings)) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    return (
        <>
            <StaleLine query={settings} />
            <Editor data={settings.data} />
        </>
    );
}

function Editor({ data }: { data: CaseSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveCaseSettings(workspace.id);
    const saved = data.settings;
    const [draft, setDraft] = useState<SettingsForm | null>(null);
    const [tried, setTried] = useState(false);
    const server = useMemo(() => settingsForm(saved), [saved]);
    const form = draft ?? server;
    const patch = settingsPatch(saved, form, data.limits.days);
    const wrong = settingsProblems(form, data.limits.days);
    const dirty = Object.keys(patch).length > 0;
    const problems = serverProblems(save.error, ['kinds', ...CASE_KINDS.map((k) => `kinds.${k}.days`), 'owner', 'team'], t('cases.settings.failed'));
    const set = (next: Partial<SettingsForm>) => {
        setDraft({ ...form, ...next });
        // Lo que rechazó el hub se quita al corregirlo, no se queda en rojo.
        if (save.isError) save.reset();
    };
    const store = () => {
        setTried(true);
        if (wrong.none || wrong.days.length > 0) return;
        save.mutate(patch, {
            onSuccess: () => {
                setDraft(null);
                setTried(false);
                toast.success(t('cases.settings.saved'));
            },
        });
    };
    useUnsaved(dirty, store);
    const daysError = (kind: CaseKind) =>
        problems.field[`kinds.${kind}.days`] ?? (tried && wrong.days.includes(kind) ? t('cases.settings.kinds.bad', { max: data.limits.days }) : undefined);

    return (
        <div>
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,6fr)_minmax(0,5fr)]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <KindsCard data={data} form={form} onChange={(kinds) => set({ kinds })} none={wrong.none ? t('cases.settings.kinds.none') : problems.field.kinds} daysError={daysError} />
                    <WhoCard data={data} value={form.who} onChange={(who) => set({ who })} error={problems.field.owner ?? problems.field.team} />
                </div>
                <div className="igr:min-w-0 igr:space-y-4">
                    <SilentNote />
                    <StepsCard data={data} form={form} onChange={(steps) => set({ steps })} />
                    <Card className="igr:space-y-4 igr:p-4 igr:sm:p-5">
                        <Switch checked={form.quiet} onCheckedChange={(quiet) => set({ quiet })} label={t('cases.settings.quiet.label')} description={t('cases.settings.quiet.help')} />
                        {data.alone ? null : <Switch checked={form.menu} onCheckedChange={(menu) => set({ menu })} label={t('cases.settings.menu.label')} description={t('cases.settings.menu.help')} />}
                    </Card>
                </div>
            </div>
            {problems.general ? (
                <Callout tone="danger" className="igr:mt-4">
                    {problems.general}
                </Callout>
            ) : null}
            <SaveBar dirty={dirty} saving={save.isPending} onSave={store} onDiscard={() => (setDraft(null), setTried(false), save.reset())} />
        </div>
    );
}

/** Cada tipo con su interruptor y sus días. Lo que dice la ley de su país, y un aviso si quedaron más días: se puede guardar igual. */
function KindsCard({
    data,
    form,
    onChange,
    none,
    daysError,
}: {
    data: CaseSettingsData;
    form: SettingsForm;
    onChange: (kinds: SettingsForm['kinds']) => void;
    none: string | undefined;
    daysError: (kind: CaseKind) => string | undefined;
}) {
    const { t, i18n } = useTranslation();
    const over = overLegal(form, data);
    const put = (kind: CaseKind, next: Partial<SettingsForm['kinds'][CaseKind]>) => onChange({ ...form.kinds, [kind]: { ...form.kinds[kind], ...next } });
    const names = new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(over.map((k) => t(`cases.kinds.${k}`).toLowerCase()));
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('cases.settings.kinds.title')} description={t('cases.settings.kinds.help')} />
            <ul className={CARD_ROWS}>
                {CASE_KINDS.map((kind) => {
                    const Icon = KIND_ICONS[kind];
                    const { on, days } = form.kinds[kind];
                    const error = on ? daysError(kind) : undefined;
                    const id = `cases-days-${kind}`;
                    return (
                        <li key={kind} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:sm:px-5">
                            <Switch
                                className="igr:min-w-0 igr:flex-1 igr:basis-60"
                                checked={on}
                                onCheckedChange={(next) => put(kind, { on: next })}
                                label={
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                        <Icon className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                        {t(`cases.kinds.${kind}`)}
                                    </span>
                                }
                                description={t(`cases.kindHelp.${kind}`)}
                            />
                            {on ? (
                                <div className="igr:max-sm:pl-14">
                                    <div className="igr:flex igr:items-center igr:gap-2">
                                        <Input
                                            id={id}
                                            type="number"
                                            inputMode="numeric"
                                            min={1}
                                            max={data.limits.days}
                                            value={days}
                                            onChange={(e) => put(kind, { days: e.target.value })}
                                            aria-label={t('cases.settings.kinds.days', { kind: t(`cases.kinds.${kind}`) })}
                                            aria-invalid={error !== undefined || undefined}
                                            aria-describedby={error !== undefined ? `${id}-error` : undefined}
                                            className="igr:w-18 igr:text-right igr:tabular-nums"
                                        />
                                        <span className="igr:text-support igr:text-muted-foreground" aria-hidden>
                                            {t('cases.settings.kinds.unit', { count: Number(days) || 0 })}
                                        </span>
                                    </div>
                                    <FieldError id={`${id}-error`} htmlFor={id} message={error} />
                                </div>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            <div className="igr:space-y-2 igr:border-t igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                {none !== undefined ? <FieldError message={none} /> : null}
                {over.length > 0 ? <Callout tone="warning">{t('cases.settings.kinds.over', { count: data.legal ?? 0, kinds: names })}</Callout> : null}
                {data.legal !== null ? <p>{t('cases.settings.kinds.law', { count: data.legal })}</p> : null}
                <p>{t('cases.settings.kinds.keeps')}</p>
            </div>
        </Card>
    );
}

/** A quién le quedan: quien lo abre, una persona o un equipo. Lo que cada opción hace con los que llegan solos se dice debajo. */
function WhoCard({ data, value, onChange, error }: { data: CaseSettingsData; value: string; onChange: (who: string) => void; error: string | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const agents = useCasePeople(workspace.id).data?.data ?? [];
    const teams = useCaseTeams(workspace.id).data?.data ?? [];
    const { owner, team } = data.settings;
    // Quien ya no atiende, o lo que todavía no carga, sigue en la lista: sin su opción se vería elegido otro.
    const people = [...agents.map((a) => ({ id: a.id, name: a.name })), ...(owner !== null && !agents.some((a) => a.id === owner.id) ? [{ id: owner.id, name: owner.name ?? t('cases.someone') }] : [])];
    const groups = [...teams.map((g) => ({ id: g.id, name: g.name })), ...(team !== null && !teams.some((g) => g.id === team.id) ? [team] : [])];
    const gone = owner !== null && !owner.here && value === owner.id;
    return (
        <Card>
            <CardHeading title={t('cases.settings.who.title')} description={t('cases.settings.who.help')} className="igr:pb-0 igr:sm:pb-0" />
            <div className="igr:space-y-3 igr:p-4 igr:pt-3 igr:sm:p-5 igr:sm:pt-3">
                <Field label={t('cases.settings.who.label')} hint={t(`cases.settings.who.hint.${value === '' ? 'opener' : value.startsWith('itm_') ? 'team' : 'person'}`)} error={error}>
                    {(field) => (
                        <Select {...field} value={value} onChange={(e) => onChange(e.target.value)}>
                            <option value="">{t('cases.settings.who.opener')}</option>
                            {groups.length > 0 ? (
                                <optgroup label={t('cases.owner.teams')}>
                                    {groups.map((g) => (
                                        <option key={g.id} value={g.id}>
                                            {g.name}
                                        </option>
                                    ))}
                                </optgroup>
                            ) : null}
                            <optgroup label={t('cases.owner.people')}>
                                {people.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </optgroup>
                        </Select>
                    )}
                </Field>
                {gone ? <Callout tone="warning">{t('cases.settings.who.gone', { name: owner.name ?? t('cases.someone') })}</Callout> : null}
            </div>
        </Card>
    );
}

/** Si al cliente no le llega nada, se dice donde se arregla: en la otra pestaña, con «Cómo se entera tu cliente». */
function SilentNote() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const news = useCaseForm(workspace.id).data?.news;
    if (news === undefined || news.email.status !== 'none' || news.whatsapp.status === 'approved' || news.whatsapp.status === 'unofficial') return null;
    return (
        <Callout
            tone="warning"
            title={t('cases.settings.silent.title')}
            action={
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspace.id}/casos/formulario`}>{t('cases.settings.silent.go')}</Link>
                </Button>
            }
        >
            {t('cases.settings.silent.help')}
        </Callout>
    );
}

/** Los pasos de una devolución y de una garantía, plegados con lo que dicen: se cambian pocas veces. */
function StepsCard({ data, form, onChange }: { data: CaseSettingsData; form: SettingsForm; onChange: (steps: SettingsForm['steps']) => void }) {
    const { t } = useTranslation();
    const kinds = STEP_KINDS.filter((k) => form.kinds[k].on);
    if (kinds.length === 0) return null;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('cases.settings.steps.title')} description={t('cases.settings.steps.help')} />
            <div className={CARD_ROWS}>
                {kinds.map((kind) => {
                    const labels = stepLabels(form.steps[kind]);
                    return (
                        <Fold key={kind} label={t(`cases.kinds.${kind}`)} hint={labels.length > 0 ? labels.join(' → ') : t('cases.settings.steps.none')}>
                            <StepsEditor kind={kind} rows={form.steps[kind]} limits={data.limits} onChange={(rows) => onChange({ ...form.steps, [kind]: rows })} />
                        </Fold>
                    );
                })}
            </div>
        </Card>
    );
}

function StepsEditor({ kind, rows, limits, onChange }: { kind: StepKind; rows: StepRow[]; limits: CaseSettingsData['limits']; onChange: (rows: StepRow[]) => void }) {
    const { t } = useTranslation();
    const full = rows.length >= limits.steps;
    const id = (row: StepRow) => `cases-step-${kind}-${row.id}`;
    // Quien quita uno o agrega otro sigue en la lista: el foco no se va al comienzo de la página.
    const focus = (row: StepRow | undefined) => setTimeout(() => (row !== undefined ? document.getElementById(id(row)) : document.getElementById(`cases-step-${kind}-add`))?.focus(), 0);
    return (
        <div className="igr:space-y-2 igr:px-4 igr:pt-1 igr:pb-4 igr:sm:px-5">
            {rows.length > 0 ? (
                <ol className="igr:space-y-2">
                    {rows.map((row, i) => (
                        <li key={row.id} className="igr:flex igr:items-center igr:gap-1">
                            <span className="igr:w-5 igr:shrink-0 igr:text-support igr:text-muted-foreground igr:tabular-nums" aria-hidden>
                                {i + 1}
                            </span>
                            <Input
                                id={id(row)}
                                value={row.label}
                                maxLength={limits.step}
                                placeholder={t('cases.settings.steps.placeholder')}
                                aria-label={t('cases.settings.steps.name', { n: i + 1 })}
                                onChange={(e) => onChange(rows.map((r) => (r.id === row.id ? { ...r, label: e.target.value } : r)))}
                                className="igr:min-w-0 igr:flex-1"
                            />
                            <Button type="button" size="icon" variant="ghost" aria-label={t('cases.settings.steps.up', { n: i + 1 })} disabled={i === 0} onClick={() => onChange(moveStep(rows, i, -1))}>
                                <ArrowUp aria-hidden />
                            </Button>
                            <Button type="button" size="icon" variant="ghost" aria-label={t('cases.settings.steps.down', { n: i + 1 })} disabled={i === rows.length - 1} onClick={() => onChange(moveStep(rows, i, 1))}>
                                <ArrowDown aria-hidden />
                            </Button>
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                aria-label={t('cases.settings.steps.remove', { n: i + 1 })}
                                onClick={() => {
                                    onChange(rows.filter((r) => r.id !== row.id));
                                    focus(rows[i + 1] ?? rows[i - 1]);
                                }}
                            >
                                <Trash2 aria-hidden />
                            </Button>
                        </li>
                    ))}
                </ol>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                <Button
                    id={`cases-step-${kind}-add`}
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={full}
                    onClick={() => {
                        const row = stepRow();
                        onChange([...rows, row]);
                        focus(row);
                    }}
                >
                    <Plus aria-hidden />
                    {t('cases.settings.steps.add')}
                </Button>
                {full ? <p className="igr:text-caption igr:text-muted-foreground">{t('cases.settings.steps.full', { max: limits.steps })}</p> : null}
            </div>
        </div>
    );
}
