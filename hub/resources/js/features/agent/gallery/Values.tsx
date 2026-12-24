import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { cn } from '@/lib/cn';
import { parseOptions, sampleValues } from '../actions';
import { sampleOf } from './model';
import type { AskedDraft } from './types';

/* Los datos de un cliente de ejemplo con los que se prueba una acción (0.90.0): ya vienen puestos, y se cambian si hace falta. */

/**
 * Lo que se escribió o, si no se ha tocado, el ejemplo de cada dato. Un texto obligatorio sin ejemplo dice «Prueba»: se puede probar de una vez y, en
 * la otra app, se nota cuál es la de probar.
 */
const samplesOf = (fields: readonly AskedDraft[], typed: Record<string, string>, blank: string): Record<string, string> =>
    Object.fromEntries(fields.map((f) => [f.key, typed[f.key] ?? (f.required && f.type === 'string' && sampleOf(f) === '' ? blank : sampleOf(f))]));

/** Los datos con los que se prueba: los que se ven en pantalla, cada uno con su tipo. */
export function useSamples(fields: readonly AskedDraft[], typed: Record<string, string>) {
    const { t } = useTranslation();
    const samples = samplesOf(fields, typed, t('actionGallery.try.sample'));
    return { samples, values: sampleValues(fields, samples) };
}

export function ValueFields({ fields, typed, onChange, errors, legend }: { fields: readonly AskedDraft[]; typed: Record<string, string>; onChange: (typed: Record<string, string>) => void; errors: Record<string, string>; legend: string }) {
    const { t } = useTranslation();
    const { samples } = useSamples(fields, typed);
    if (fields.length === 0) return null;
    return (
        <fieldset className="igr:min-w-0">
            <legend className="igr:mb-2 igr:text-support igr:font-medium igr:text-foreground">{legend}</legend>
            <div className={cn('igr:grid igr:gap-3', fields.length > 1 && 'igr:sm:grid-cols-2')}>
                {fields.map((f) => {
                    const value = samples[f.key] ?? '';
                    const change = (now: string) => onChange({ ...typed, [f.key]: now });
                    return (
                        <Field key={f.key} label={f.label === '' ? t('actionGallery.asked.thisOne') : f.label} optional={!f.required} error={errors[`values.${f.key}`]}>
                            {(a) =>
                                f.type === 'boolean' || f.type === 'enum' ? (
                                    <Select {...a} value={value} onChange={(e) => change(e.target.value)}>
                                        <option value="">—</option>
                                        {f.type === 'boolean' ? (
                                            <>
                                                <option value="true">{t('agent.actions.test.yes')}</option>
                                                <option value="false">{t('agent.actions.test.no')}</option>
                                            </>
                                        ) : (
                                            parseOptions(f.options).map((o) => (
                                                <option key={o} value={o}>
                                                    {o}
                                                </option>
                                            ))
                                        )}
                                    </Select>
                                ) : (
                                    <Input {...a} type={f.type === 'date' ? 'date' : f.type === 'string' ? 'text' : 'number'} step={f.type === 'number' ? 'any' : undefined} value={value} onChange={(e) => change(e.target.value)} />
                                )
                            }
                        </Field>
                    );
                })}
            </div>
        </fieldset>
    );
}
