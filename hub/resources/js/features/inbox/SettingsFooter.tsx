import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CardFooter } from '@/components/ui/card';
import { useUnsaved } from '@/hooks/useUnsaved';

/**
 * El pie de una tarjeta de ajustes de la bandeja (0.84.0): sale solo cuando hay cambios, con «Guardar» y «Descartar». Al irse a
 * otra pestaña o a otra pantalla sin guardar, se pregunta antes.
 */
export function SettingsFooter({
    changed,
    blocked = false,
    saving,
    label,
    onSave,
    onDiscard,
}: {
    changed: boolean;
    /** Hay algo por corregir: no se puede guardar. */
    blocked?: boolean;
    saving: boolean;
    label: string;
    onSave: () => void;
    onDiscard: () => void;
}) {
    const { t } = useTranslation();
    useUnsaved(changed, blocked ? undefined : onSave, { within: ['tab'] });
    if (!changed) return null;
    return (
        <CardFooter className="igr-enter igr:justify-end">
            <p className="igr:mr-auto igr:text-caption igr:text-muted-foreground" role="status">
                {t('inbox.settings.unsaved')}
            </p>
            <Button size="sm" variant="ghost" onClick={onDiscard} disabled={saving}>
                {t('inbox.settings.discard')}
            </Button>
            <Button size="sm" loading={saving} disabled={blocked} onClick={onSave}>
                {label}
            </Button>
        </CardFooter>
    );
}
