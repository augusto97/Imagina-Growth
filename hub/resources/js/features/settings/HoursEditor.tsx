import { Copy } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/cn';
import { copyToOpenDays, DAY_KEYS, hoursProblems, type HoursDraft, type HoursRow } from './hours';

/**
 * El editor del único horario (0.34.0, A11): una fila por día con «Abre/Cerrado» y su franja, «Copiar a los días que
 * abres» y «Cerrado en festivos». Controlado: lo usan Tu negocio (`HoursCard`) y la bienvenida (el paso del horario).
 * `errors` son los del hub (`business_hours.mon`…, `business_hours`).
 */
export function HoursEditor({
    value,
    onChange,
    errors = {},
    disabled,
    idPrefix = 'hours',
}: {
    value: HoursDraft;
    onChange: (next: HoursDraft) => void;
    errors?: Record<string, string>;
    disabled?: boolean;
    idPrefix?: string;
}) {
    const { t } = useTranslation();
    const problems = hoursProblems(value);
    const setRow = (day: number, patch: Partial<HoursRow>) => onChange({ ...value, rows: value.rows.map((r) => (r.day === day ? { ...r, ...patch } : r)) });
    const firstOpen = value.rows.find((r) => r.open)?.day ?? null;

    return (
        <div className="igr:space-y-3">
            <ul className="igr:divide-y igr:divide-border igr:rounded-lg igr:border">
                {value.rows.map((row) => {
                    const name = t(`business.hours.long.${String(row.day)}`);
                    const wrong = problems.days.includes(row.day);
                    const serverError = errors[`business_hours.${DAY_KEYS[row.day - 1] ?? ''}`];
                    return (
                        <li key={row.day} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:px-3 igr:py-2">
                            <div className="igr:flex igr:w-36 igr:shrink-0 igr:items-center igr:gap-2">
                                <Switch
                                    size="sm"
                                    checked={row.open}
                                    disabled={disabled}
                                    onCheckedChange={(open) => setRow(row.day, { open })}
                                    aria-label={t('business.hours.openOn', { day: name })}
                                />
                                <span className="igr:text-support igr:font-medium igr:first-letter:uppercase">{name}</span>
                            </div>
                            {row.open ? (
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                    <Input
                                        id={`${idPrefix}-${String(row.day)}-start`}
                                        type="time"
                                        className="igr:w-32"
                                        value={row.start}
                                        disabled={disabled}
                                        aria-label={t('business.hours.startOn', { day: name })}
                                        aria-invalid={wrong || undefined}
                                        onChange={(e) => setRow(row.day, { start: e.target.value })}
                                    />
                                    <span className="igr:text-support igr:text-muted-foreground">{t('business.hours.to')}</span>
                                    <Input
                                        id={`${idPrefix}-${String(row.day)}-end`}
                                        type="time"
                                        className="igr:w-32"
                                        value={row.end}
                                        disabled={disabled}
                                        aria-label={t('business.hours.endOn', { day: name })}
                                        aria-invalid={wrong || undefined}
                                        onChange={(e) => setRow(row.day, { end: e.target.value })}
                                    />
                                    {row.day === firstOpen && value.rows.filter((r) => r.open).length > 1 ? (
                                        <Button type="button" variant="ghost" size="sm" disabled={disabled} onClick={() => onChange(copyToOpenDays(value, row.day))}>
                                            <Copy aria-hidden className="igr:size-3.5" />
                                            {t('business.hours.copy')}
                                        </Button>
                                    ) : null}
                                </div>
                            ) : (
                                <span className="igr:text-support igr:text-muted-foreground">{t('business.hours.closed')}</span>
                            )}
                            {wrong || serverError ? (
                                <p className={cn('igr:w-full igr:text-xs igr:text-destructive')} role="alert">
                                    {serverError ?? t('business.hours.dayError')}
                                </p>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {problems.noDays ? <FieldError message={t('business.hours.noDays')} /> : <FieldError message={errors.business_hours} />}
            <Switch
                checked={value.closedHolidays}
                disabled={disabled}
                onCheckedChange={(closedHolidays) => onChange({ ...value, closedHolidays })}
                label={t('business.hours.closedHolidays')}
                description={t('business.hours.closedHolidaysHelp')}
            />
        </div>
    );
}
