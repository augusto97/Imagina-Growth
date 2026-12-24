import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { HelpBrief } from './types';

const LINK = 'igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline';

/** Al lado de una respuesta de la biblioteca (0.91.0): está en la página de ayuda, o espera a que alguien la lea. */
export function HelpBadge({ help }: { help?: HelpBrief | null }) {
    const { t } = useTranslation();
    if (!help || help.state === 'off') return null;
    if (help.state === 'held') return <Badge variant="warning">{t('helpPage.library.held')}</Badge>;
    return <Badge variant="secondary">{t(help.url ? 'helpPage.library.badge' : 'helpPage.library.badgeOff')}</Badge>;
}

/** Debajo de una política de la ficha que se muestra en la página. `changed`: la están cambiando, y allá cambia al publicar los cambios del agente. */
export function PolicyLine({ id, help, changed }: { id: string; help: HelpBrief | undefined; changed: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (help === undefined || help.state === 'off') return null;
    const held = help.state === 'held';
    return (
        <p id={id} className={held ? 'igr:mt-1.5 igr:text-caption igr:text-warning igr:md:mt-0' : 'igr:mt-1.5 igr:text-caption igr:text-muted-foreground igr:md:mt-0'}>
            {t(held ? 'helpPage.policy.held' : changed ? 'helpPage.policy.changed' : 'helpPage.policy.on')}{' '}
            {held ? (
                <Link to={`/w/${workspace.id}/bandeja/agente?seccion=conocimiento&parte=ayuda`} className={LINK}>
                    {t('helpPage.policy.read')}
                </Link>
            ) : help.url ? (
                <a href={help.url} target="_blank" rel="noopener noreferrer" className={LINK}>
                    {t('helpPage.policy.see')}
                </a>
            ) : null}
        </p>
    );
}
