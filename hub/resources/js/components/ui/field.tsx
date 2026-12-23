import { type ReactNode, useId } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { Label } from './label';
import { FieldError } from './misc';

/** Lo que recibe el control: su `id` (el de la etiqueta) y, si falla, la marca y el texto que lo explica. Se pasa entero: `{...field}`. */
export interface FieldProps {
    id: string;
    'aria-invalid': true | undefined;
    'aria-describedby': string | undefined;
}

/**
 * Un campo de formulario en una pieza (0.84.0): la etiqueta arriba, el control, el error debajo y la ayuda. Une las cuatro cosas para
 * el lector de pantalla y, al guardar, el foco va al primer campo que falla (lo hace `FieldError`).
 *
 *     <Field label={t('…')} hint={t('…')} error={errors.name}>
 *         {(field) => <Input {...field} value={name} onChange={…} />}
 *     </Field>
 */
export function Field({
    label,
    hint,
    error,
    optional = false,
    id,
    className,
    children,
}: {
    label: ReactNode;
    /** Una línea de ayuda debajo. */
    hint?: ReactNode;
    error?: string | undefined;
    /** Agrega «(opcional)»: se marca lo que se puede dejar vacío, no lo obligatorio. */
    optional?: boolean;
    id?: string;
    className?: string;
    children: (field: FieldProps) => ReactNode;
}) {
    const { t } = useTranslation();
    const own = useId();
    const control = id ?? own;
    const failed = error !== undefined && error !== '';
    const about = [failed ? `${control}-error` : null, hint ? `${control}-hint` : null].filter(Boolean).join(' ');
    return (
        <div className={cn('igr:min-w-0 igr:space-y-1.5', className)}>
            <Label htmlFor={control}>
                {label}
                {optional ? (
                    <>
                        {' '}
                        <span className="igr:font-normal igr:text-muted-foreground">{t('ui.field.optional')}</span>
                    </>
                ) : null}
            </Label>
            {children({ id: control, 'aria-invalid': failed || undefined, 'aria-describedby': about === '' ? undefined : about })}
            <FieldError id={`${control}-error`} htmlFor={control} message={error} />
            {hint ? (
                <p id={`${control}-hint`} className="igr:text-caption igr:text-muted-foreground">
                    {hint}
                </p>
            ) : null}
        </div>
    );
}
