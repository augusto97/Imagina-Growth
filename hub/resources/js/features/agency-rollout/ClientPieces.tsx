import { ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useClientPieces } from './api';
import type { Tone } from './model';
import { rolloutPath } from './path';
import type { ClientPiece } from './types';

const TONE: Record<ClientPiece['state'], Tone> = { behind: 'info', draft: 'info', waiting: 'info', current: 'success', detached: 'outline', deleted: 'outline' };

/** Lo que un cliente tiene de la agencia, en qué versión y si la cambió (0.94.0). Cada una lleva a compararla con la plantilla. */
export function ClientPieces({ client }: { client: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useClientPieces(workspace.id, client);
    if (blockedByError(query)) {
        return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    }
    if (!query.data) {
        return <Skeleton className="igr:h-24 igr:w-full" />;
    }
    const { pieces } = query.data;
    if (pieces.length === 0) {
        return <p className="igr:text-support igr:text-muted-foreground">{t('agencyRollout.file.empty')}</p>;
    }
    return (
        <ul className="igr:-mx-2 igr:space-y-0.5">
            {pieces.map((p) => {
                const name = p.piece?.name || (p.kind === 'agent' ? t('agency.templates.kinds.agent') : p.template.name);
                const kit = p.template.kind === 'kit';
                const facts = [
                    t(`agency.templates.kinds.${p.kind}`),
                    t('agencyRollout.file.version', { version: p.version }),
                    kit ? t('agencyRollout.file.kit', { name: p.template.name }) : name === p.template.name ? null : t('agencyRollout.file.from', { name: p.template.name }),
                    p.origin ? t('agencyRollout.file.origin') : p.changed ? t('agencyRollout.file.changed') : null,
                ];
                return (
                    <li key={`${p.template.id}|${p.unit}`}>
                        <Link
                            to={rolloutPath(workspace.id, p.template.id, client)}
                            className="igr:flex igr:min-h-11 igr:items-center igr:gap-3 igr:rounded-lg igr:px-2 igr:py-2 igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none"
                        >
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                                    <span className="igr:text-support igr:font-medium igr:break-words igr:text-foreground">{name}</span>
                                    <Badge variant={TONE[p.state]}>{t(`agencyRollout.file.states.${p.state}`)}</Badge>
                                </span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{facts.filter(Boolean).join(' · ')}</span>
                            </span>
                            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        </Link>
                    </li>
                );
            })}
        </ul>
    );
}
