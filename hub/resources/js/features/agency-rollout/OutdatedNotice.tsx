import { RefreshCw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useOutdated } from './api';
import { rolloutPath } from './path';

const SHOWN = 3;

/** «3 clientes tienen una versión anterior de Recordatorio de cita» (0.94.0), con el botón para ponerlos al día. */
export function OutdatedNotice() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useOutdated(workspace.id).data?.templates ?? [];
    const [first] = list;
    if (!first) {
        return null;
    }
    const go = (id: string, name: string, clients: number) => (
        <Button asChild size="sm" variant="outline">
            <Link to={rolloutPath(workspace.id, id)} aria-label={`${t('agencyRollout.outdated.go', { count: clients })}: ${name}`}>
                {t('agencyRollout.outdated.go', { count: clients })}
            </Link>
        </Button>
    );
    const says = (name: string, clients: number) => t('agencyRollout.outdated.says', { name, count: clients });
    if (list.length === 1) {
        return <Callout tone="info" icon={RefreshCw} title={says(first.name, first.clients)} action={go(first.id, first.name, first.clients)} />;
    }
    return (
        <Callout tone="info" icon={RefreshCw} title={t('agencyRollout.outdated.title')}>
            <ul className="igr:mt-2 igr:space-y-2">
                {list.slice(0, SHOWN).map((tpl) => (
                    <li key={tpl.id} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-1.5">
                        <span className="igr:min-w-0 igr:flex-1 igr:basis-56">{says(tpl.name, tpl.clients)}</span>
                        {go(tpl.id, tpl.name, tpl.clients)}
                    </li>
                ))}
            </ul>
            {list.length > SHOWN ? (
                <Link to="?tab=plantillas" className="igr:mt-2 igr:inline-block igr:rounded-sm igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none">
                    {t('agencyRollout.outdated.more', { count: list.length - SHOWN })}
                </Link>
            ) : null}
        </Callout>
    );
}
