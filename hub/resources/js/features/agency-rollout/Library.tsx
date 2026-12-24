import { Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { rolloutPath } from './path';

/* Lo de «Llevar a mis clientes» que va en la tarjeta de una plantilla o de un kit (0.94.0). */

interface Shelved {
    id: string;
    name: string;
    version: number;
    clients: number;
    behind: number;
}

/** En cuántos clientes está y a cuántos les falta la última versión. */
export function Standing({ template, className }: { template: Shelved; className?: string }) {
    const { t } = useTranslation();
    return (
        <p className={cn('igr:text-support igr:text-muted-foreground', className)}>
            {t(template.clients > 0 ? 'agencyRollout.library.standing' : 'agencyRollout.library.nowhere', { version: template.version, count: template.clients })}
            {template.behind > 0 ? <span className="igr:block igr:font-medium igr:text-foreground">{t('agencyRollout.library.behind', { count: template.behind })}</span> : null}
        </p>
    );
}

export function CarryLink({ template }: { template: Shelved }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Button asChild size="sm" variant="soft">
            <Link to={rolloutPath(workspace.id, template.id)} aria-label={t('agencyRollout.library.carryOf', { name: template.name })}>
                <Send aria-hidden />
                {t('agencyRollout.library.carry')}
            </Link>
        </Button>
    );
}
