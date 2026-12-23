import { TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import type { PackageIssue } from './types';

/** Qué impide vender un paquete y, si es la cuenta de cobros, por dónde se arregla. */
export function PackageIssueNote({ issue, onLeave }: { issue: PackageIssue; onLeave?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canConnect = useCan('viewWorkspace');
    return (
        <p className="igr:relative igr:z-10 igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-warning">
            <TriangleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
            <span className="igr:min-w-0">
                {t(`packages.list.issue.${issue}`)}{' '}
                {issue !== 'services' && canConnect ? (
                    <Link className="igr:font-medium igr:underline igr:underline-offset-2" to={`/w/${workspace.id}/conexiones?tarjeta=cobros`} onClick={onLeave}>
                        {t('packages.list.connect')}
                    </Link>
                ) : null}
            </span>
        </p>
    );
}
