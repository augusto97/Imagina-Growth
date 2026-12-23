import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/cn';

/**
 * «Guardar» siempre a la vista (v5, receta de Ajustes): sale abajo cuando hay algo sin guardar y se queda ahí mientras se recorre la
 * página. Va de última dentro del contenedor de lo que se edita: al llegar al final queda debajo del último campo, sin taparlo.
 */
export function SaveBar({
    dirty,
    saving,
    onSave,
    onDiscard,
    disabled = false,
    hint,
    saveLabel,
    className,
}: {
    dirty: boolean;
    saving: boolean;
    /** Sin `onSave`, el botón envía el formulario que la contiene. */
    onSave?: () => void;
    onDiscard: () => void;
    /** Falta corregir algo: se ve la barra, pero no se puede guardar. */
    disabled?: boolean;
    /** Otra frase en lugar de «Cambios sin guardar» (por ejemplo, lo que falta corregir). */
    hint?: ReactNode;
    saveLabel?: string;
    className?: string;
}) {
    const { t } = useTranslation();
    if (!dirty) return null;
    return (
        <div
            role="region"
            aria-label={t('common.unsaved')}
            className={cn('igr:sticky igr:bottom-3 igr:z-10 igr:mt-4 igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:rounded-xl igr:border igr:bg-popover igr:p-2 igr:shadow-lg igr:sm:pl-4', className)}
        >
            {/* En el celular bastan los dos botones, a todo el ancho; una frase propia sí se lee. */}
            <p className={cn('igr:mr-auto igr:text-support igr:text-muted-foreground', hint ? 'igr:max-sm:w-full igr:max-sm:px-2 igr:max-sm:pt-1' : 'igr:max-sm:sr-only')}>{hint ?? t('common.unsaved')}</p>
            <Button type="button" variant="ghost" className="igr:max-sm:flex-1" disabled={saving} onClick={onDiscard}>
                {t('common.discard')}
            </Button>
            <Button type={onSave ? 'button' : 'submit'} className="igr:max-sm:flex-1" loading={saving} disabled={disabled} onClick={onSave}>
                {saveLabel ?? t('common.save')}
            </Button>
        </div>
    );
}
