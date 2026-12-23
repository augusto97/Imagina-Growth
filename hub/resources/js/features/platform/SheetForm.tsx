import type { ReactNode, SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';

/** El ancho completo de un campo dentro de `SheetForm` (que va en dos columnas desde 640 px). */
export const WIDE = 'igr:sm:col-span-2';

/** Un formulario dentro de la ficha de un cliente: qué se va a hacer, los campos y «Cancelar» con la acción. */
export function SheetForm({
    title,
    hint,
    action,
    tone = 'default',
    busy,
    disabled,
    icon,
    onSubmit,
    onCancel,
    children,
}: {
    title: string;
    hint?: ReactNode;
    action: string;
    tone?: 'default' | 'destructive';
    busy: boolean;
    disabled?: boolean;
    icon?: ReactNode;
    onSubmit: () => void;
    onCancel: () => void;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        onSubmit();
    };
    return (
        <form onSubmit={submit} className="igr:space-y-4 igr:text-support" noValidate>
            <div className="igr:space-y-1">
                <h3 className="igr:text-body igr:font-semibold">{title}</h3>
                {hint ? <p className="igr:text-muted-foreground">{hint}</p> : null}
            </div>
            <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">{children}</div>
            <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-2 igr:pt-1">
                <Button type="button" variant="ghost" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" variant={tone} loading={busy} disabled={disabled}>
                    {icon}
                    {action}
                </Button>
            </div>
        </form>
    );
}
