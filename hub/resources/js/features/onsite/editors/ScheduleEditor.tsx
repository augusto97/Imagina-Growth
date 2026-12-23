import { Link } from 'react-router';
import { useTranslation } from 'react-i18next';
import { Input, Select } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { TOUCH_TALL } from '@/components/ui/touch';
import { isoToWall, wallToIso } from '@/features/campaigns/time';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { DAYS, hoursMode, hoursProblem, overnight, toggleDay, withHoursMode, type HoursMode } from '../hours';
import type { OnsiteOptions, WidgetDraft, WidgetKind } from '../types';
import { Field, Section } from './fields';

/**
 * Cuándo se muestra en el calendario (0.59.0, antes la pestaña «Programación»): los días y las horas (siempre, en tu
 * horario de atención o los que elijas), las fechas de inicio y fin, el sitio y la prioridad. Va en la pestaña de reglas.
 */
export function ScheduleEditor({ kind, draft, options, onChange }: { kind: WidgetKind; draft: WidgetDraft; options: OnsiteOptions | undefined; onChange: (draft: WidgetDraft) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tz = workspace.timezone;
    // El botón de WhatsApp y el chat tienen su propio horario (el saludo y la ausencia): aquí solo fechas, sitio y prioridad.
    const withHours = kind !== 'wa_widget' && kind !== 'web_chat';
    const mode = hoursMode(draft.targeting);
    const hours = draft.targeting.hours;
    const problem = hoursProblem(hours);
    const setMode = (m: HoursMode) => onChange({ ...draft, targeting: withHoursMode(draft.targeting, m) });
    const setCustom = (patch: Partial<{ days: number[]; from: string; to: string }>) =>
        hours?.mode === 'custom' ? onChange({ ...draft, targeting: { ...draft.targeting, hours: { ...hours, ...patch } } }) : undefined;

    return (
        <>
            {withHours ? (
                <Section title={t('onsite.hours.title')} description={t('onsite.hours.help')}>
                    <SegmentedControl
                        label={t('onsite.hours.title')}
                        value={mode}
                        onChange={setMode}
                        options={(['always', 'business', 'custom'] as const).map((m) => ({ value: m, label: t(`onsite.hours.modes.${m}`) }))}
                    />
                    {mode === 'business' ? (
                        <p className="igr:text-support igr:text-muted-foreground">
                            {options?.business_hours ? `${options.business_hours} ` : null}
                            <Link to={`/w/${workspace.id}/ajustes#horario`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                {t('onsite.hours.change')}
                            </Link>
                        </p>
                    ) : null}
                    {hours?.mode === 'custom' ? (
                        <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-x-4 igr:gap-y-3">
                            <div className="igr:space-y-1.5">
                                <p className="igr:text-support igr:font-medium">{t('onsite.hours.days')}</p>
                                <div className="igr:flex igr:gap-1" role="group" aria-label={t('onsite.hours.days')}>
                                    {DAYS.map((d) => {
                                        const on = hours.days.includes(d);
                                        return (
                                            <button
                                                key={d}
                                                type="button"
                                                aria-pressed={on}
                                                aria-label={t(`business.hours.long.${String(d)}`)}
                                                onClick={() => setCustom({ days: toggleDay(hours.days, d) })}
                                                className={cn(
                                                    'igr:h-8 igr:w-11 igr:rounded-md igr:border igr:text-support igr:font-medium igr:transition-colors igr:max-sm:w-10',
                                                    TOUCH_TALL,
                                                    on ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:bg-background igr:text-muted-foreground igr:hover:bg-accent',
                                                )}
                                            >
                                                {t(`business.hours.short.${String(d)}`)}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="igr:flex igr:items-end igr:gap-2">
                                <Field label={t('onsite.hours.from')}>{(id) => <Input id={id} type="time" className="igr:w-28" value={hours.from} onChange={(e) => setCustom({ from: e.target.value })} />}</Field>
                                <Field label={t('onsite.hours.to')}>{(id) => <Input id={id} type="time" className="igr:w-28" value={hours.to} onChange={(e) => setCustom({ to: e.target.value })} />}</Field>
                            </div>
                        </div>
                    ) : null}
                    {problem ? (
                        <p className="igr:text-caption igr:font-medium igr:text-warning">{t(`onsite.hours.problem.${problem}`)}</p>
                    ) : hours?.mode === 'custom' && overnight(hours) ? (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('onsite.hours.overnight')}</p>
                    ) : null}
                    {mode !== 'always' ? <p className="igr:text-caption igr:text-muted-foreground">{t('onsite.hours.note', { tz })}</p> : null}
                </Section>
            ) : null}

            <Section title={t('onsite.schedule.title')} description={t('onsite.schedule.help')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.schedule.starts')}>
                        {(id) => (
                            <Input id={id} type="datetime-local" value={isoToWall(draft.starts_at, tz)} onChange={(e) => onChange({ ...draft, starts_at: e.target.value ? wallToIso(e.target.value, tz) : null })} />
                        )}
                    </Field>
                    <Field label={t('onsite.schedule.ends')}>
                        {(id) => <Input id={id} type="datetime-local" value={isoToWall(draft.ends_at, tz)} onChange={(e) => onChange({ ...draft, ends_at: e.target.value ? wallToIso(e.target.value, tz) : null })} />}
                    </Field>
                </div>
                <p className="igr:text-caption igr:text-muted-foreground">{t('onsite.schedule.timezone', { tz })}</p>
            </Section>

            <Section title={t('onsite.schedule.placeTitle')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.schedule.site')}>
                        {(id) => (
                            <Select id={id} value={draft.site_id ?? ''} onChange={(e) => onChange({ ...draft, site_id: e.target.value || null })}>
                                <option value="">{t('onsite.create.allSites')}</option>
                                {(options?.sites ?? []).map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                    <Field label={t('onsite.schedule.priority')} help={t('onsite.schedule.priorityHelp')}>
                        {(id) => <Input id={id} type="number" min={0} max={1000} value={draft.priority} onChange={(e) => onChange({ ...draft, priority: Number(e.target.value) })} />}
                    </Field>
                </div>
            </Section>
        </>
    );
}
