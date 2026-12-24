import { useTranslation } from 'react-i18next';
import { Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import type { FlowOptions, Trigger, WatchOption, WatchUnit } from '../types';
import { DurationInput, Field } from './NodePanel';

type WatchTrigger = Extract<Trigger, { type: 'watch' }>;

/** Cómo nace «Cuando algo no pasa»: lo primero que este negocio puede usar, con su tiempo de siempre y contando solo su horario. */
export function defaultWatch(watches: WatchOption[] | undefined): WatchTrigger {
    const first = watches?.find((w) => w.available);
    return { type: 'watch', moment: first?.key ?? null, for: first?.default ?? { value: null, unit: 'hours' }, business_hours: first?.business_hours ?? false, settings: {} };
}

/** «Cuando algo no pasa» (0.93.0): qué no pasa, cuánto tiempo y si solo cuenta el que el negocio está abierto. */
export function WatchFields({ trigger, options, readOnly, errors, onChange }: { trigger: WatchTrigger; options: FlowOptions; readOnly: boolean; errors: Record<string, string>; onChange: (next: WatchTrigger) => void }) {
    const { t } = useTranslation();
    const watches = (options.watches ?? []).filter((w) => w.available || w.key === trigger.moment);
    const watch = watches.find((w) => w.key === trigger.moment);
    const settingsError = Object.entries(errors).find(([key]) => key.startsWith('trigger.settings.'))?.[1];

    return (
        <>
            <Field label={t('flows.settings.watchMoment')} htmlFor="flow-set-watch">
                <Select id="flow-set-watch" value={trigger.moment ?? ''} disabled={readOnly} onChange={(e) => onChange({ ...defaultWatch(watches.filter((w) => w.key === e.target.value)), moment: e.target.value })}>
                    {trigger.moment === null ? <option value="">—</option> : null}
                    {watches.map((w) => (
                        <option key={w.key} value={w.key}>
                            {t(`flows.watch.${w.key}.name`)}
                        </option>
                    ))}
                </Select>
                <FieldError message={errors['trigger.moment'] ?? settingsError} />
            </Field>
            {watch ? (
                <Field label={t(watch.direction === 'before' ? 'flows.settings.watchBefore' : 'flows.settings.watchAfter')} htmlFor="flow-set-watch-for">
                    <DurationInput id="flow-set-watch-for" value={trigger.for} units={watch.units} disabled={readOnly} onChange={(d) => onChange({ ...trigger, for: { value: d.value, unit: d.unit as WatchUnit } })} />
                    <FieldError message={errors['trigger.for']} />
                </Field>
            ) : null}
            {watch?.business_hours && trigger.for.unit !== 'days' ? (
                <label className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                    <input type="checkbox" className="igr:mt-0.5" checked={trigger.business_hours} disabled={readOnly} onChange={(e) => onChange({ ...trigger, business_hours: e.target.checked })} />
                    <span>
                        {t('flows.settings.watchHours')}
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('flows.settings.watchHoursHelp')}</span>
                    </span>
                </label>
            ) : null}
        </>
    );
}
