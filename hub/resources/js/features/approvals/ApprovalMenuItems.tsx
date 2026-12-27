import { ListChecks, Stamp } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Lo de las aprobaciones en el menú de «Campañas» (0.94.0): pedir varias de una vez y quién aprueba en el negocio. */
export function ApprovalMenuItems({ onMany }: { onMany: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <>
            <DropdownMenuSeparator />
            <DropdownMenuItem onSelect={onMany}>
                <ListChecks className="igr:size-4" />
                {t('approvals.menu.many')}
            </DropdownMenuItem>
            <DropdownMenuItem asChild>
                <Link to={`/w/${workspace.id}/consentimiento?seccion=envios#aprobacion`}>
                    <Stamp className="igr:size-4" />
                    {t('approvals.menu.who')}
                </Link>
            </DropdownMenuItem>
        </>
    );
}
