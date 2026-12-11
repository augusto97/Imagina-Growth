import { LifeBuoy } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { useWorkspace } from '@/hooks/useWorkspace';
import { supportOrigin, supportReturnPath } from './support';

/**
 * «Estás como soporte en X · Volver a la agencia» arriba de cada pantalla de un cliente al que se entró por la agencia
 * (0.34.0, A14). En el propio panel de agencia no se repite.
 */
export function SupportBanner() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const { pathname } = useLocation();
    const back = supportReturnPath(me, workspace, supportOrigin());
    if (back === null || pathname.endsWith('/agencia')) {
        return null;
    }

    return (
        <div role="status" className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:rounded-md igr:border igr:border-info/25 igr:bg-info/7 igr:px-3 igr:py-2 igr:text-sm">
            <LifeBuoy aria-hidden className="igr:size-4 igr:shrink-0 igr:text-info" />
            <p className="igr:min-w-0 igr:flex-1">
                <span className="igr:font-medium">{t('workspace.support.title', { name: workspace.name })}</span>
                <span className="igr:text-muted-foreground"> · {t('workspace.support.hint')}</span>
            </p>
            <Link to={back} className="igr:shrink-0 igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                {t('workspace.support.back')}
            </Link>
        </div>
    );
}
