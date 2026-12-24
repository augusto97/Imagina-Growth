import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { actionsLink } from '../origin';
import { shownMode } from './permissions';
import { usePermissions } from './permissionsApi';

/**
 * En Habilidades y en Cobros, donde se prende y se escribe con qué (0.90.0): si antes le pregunta a alguien y dónde se cambia. Es el
 * mismo permiso de la fila de Acciones; aquí no hay otro control. Cotizar (0.92.0) se prende allá: aquí se dice si está apagada.
 */
export function OwnPermissionLine({ what }: { what: 'coupon' | 'charge' | 'quote' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const row = usePermissions(workspace.id).data?.items.find((i) => i.key === what);
    if (!row) return null;
    const mode = shownMode(row);
    const off = what === 'quote' && mode === 'off';
    return (
        <p className="igr:text-support igr:text-muted-foreground">
            {off ? t('actionPermission.elsewhere.quoteOff') : <>{t(`actionPermission.elsewhere.${what}`)} <span className="igr:font-medium igr:text-foreground">{t(`actionPermission.modes.${mode === 'off' ? row.permission : mode}.name`)}</span>.</>}{' '}
            <Link className={cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)} to={actionsLink(workspace.id)}>
                {t(off ? 'actionPermission.elsewhere.turnOn' : 'actionPermission.elsewhere.change')}
            </Link>
        </p>
    );
}
