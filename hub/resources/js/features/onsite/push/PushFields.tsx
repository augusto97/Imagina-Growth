import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/cn';

/**
 * Un texto corto con su contador («23/60»): los textos de la tarjeta del carrito, los del aviso de «Avísame» y los del
 * paso «Aviso del navegador». El contador se pone rojo al pasarse; el campo no deja escribir más allá del tope.
 */
export function CountedField({
    label,
    value,
    max,
    onChange,
    multiline = false,
    disabled,
    placeholder,
    error,
    help,
    id,
}: {
    label: string;
    value: string;
    max: number;
    onChange: (value: string) => void;
    multiline?: boolean;
    disabled?: boolean;
    placeholder?: string;
    error?: string | null;
    help?: string;
    id?: string;
}) {
    const { t } = useTranslation();
    const auto = useId();
    const fieldId = id ?? `push-${auto}`;
    const counterId = `${fieldId}-count`;
    const errorId = `${fieldId}-error`;
    const over = value.length > max;
    const describedBy = [counterId, error ? errorId : null].filter(Boolean).join(' ');
    const props = {
        id: fieldId,
        value,
        maxLength: max,
        disabled,
        placeholder,
        'aria-invalid': error ? true : undefined,
        'aria-describedby': describedBy,
    };
    return (
        <div className="igr:space-y-1">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <Label htmlFor={fieldId}>{label}</Label>
                <span id={counterId} className={cn('igr:text-caption igr:tabular-nums', over ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                    {t('webPush.prompt.count', { count: value.length, max })}
                </span>
            </div>
            {multiline ? (
                <Textarea {...props} rows={2} className="igr:min-h-16" onChange={(e) => onChange(e.target.value)} />
            ) : (
                <Input {...props} onChange={(e) => onChange(e.target.value)} />
            )}
            {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
            {error ? (
                <p id={errorId} className="igr:text-caption igr:text-destructive">
                    {error}
                </p>
            ) : null}
        </div>
    );
}
