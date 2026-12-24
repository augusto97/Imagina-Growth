import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { WatchUnit } from '../types';

/* Los campos que comparten los pasos y los ajustes de una automatización: su nombre arriba y, si hace falta, una línea que lo explica. */

export function Field({ label, htmlFor, help, children }: { label: string; htmlFor?: string; help?: ReactNode; children: ReactNode }) {
    return (
        <div className="igr:space-y-1">
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}

export function DurationInput({ id, value, onChange, disabled, units = ['minutes', 'hours', 'days'] }: { id: string; value: unknown; onChange: (v: { value: number; unit: string }) => void; disabled: boolean; units?: WatchUnit[] }) {
    const { t } = useTranslation();
    const d = (value ?? {}) as { value?: number; unit?: string };
    const amount = typeof d.value === 'number' ? d.value : 1;
    const unit = d.unit ?? 'hours';
    return (
        <div className="igr:flex igr:gap-2">
            <Input id={id} type="number" min={1} max={365} className="igr:w-24" value={amount} disabled={disabled} onChange={(e) => onChange({ value: Math.max(1, Number(e.target.value) || 1), unit })} />
            <Select aria-label={t('flows.config.unit')} value={unit} disabled={disabled} onChange={(e) => onChange({ value: amount, unit: e.target.value })}>
                {units.map((u) => (
                    <option key={u} value={u}>
                        {t(`flows.unitNames.${u}`)}
                    </option>
                ))}
            </Select>
        </div>
    );
}

/** Una persona del equipo (asignar o dueño de la tarea). */
export function PersonSelect({ id, value, team, disabled, onChange }: { id: string; value: string; team: { id: string; name: string }[]; disabled: boolean; onChange: (v: string | null) => void }) {
    const { t } = useTranslation();
    return (
        <Field label={t('flows.config.person')} htmlFor={id}>
            <Select id={id} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value || null)}>
                <option value="">—</option>
                {team.map((m) => (
                    <option key={m.id} value={m.id}>
                        {m.name}
                    </option>
                ))}
            </Select>
        </Field>
    );
}
