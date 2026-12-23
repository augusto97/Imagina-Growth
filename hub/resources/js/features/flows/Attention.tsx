import { Clock, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { FlowAttention } from './types';

/**
 * Una automatización activa que no está enviando algo (0.84.0): la marca «Revisar» junto a su estado y, debajo, qué pasa en
 * palabras y el enlace a donde se arregla. Si solo falta que Meta termine de revisar, dice «Esperando a Meta».
 */
export function AttentionBadge({ attention }: { attention: FlowAttention | null | undefined }) {
    const { t } = useTranslation();
    if (!attention) return null;
    return attention.waiting ? (
        <Badge variant="info">
            <Clock className="igr:size-3" aria-hidden />
            {t('flows.library.waiting')}
        </Badge>
    ) : (
        <Badge variant="warning">
            <TriangleAlert className="igr:size-3" aria-hidden />
            {t('flows.list.attention.badge')}
        </Badge>
    );
}

export function AttentionNote({ attention }: { attention: FlowAttention | null | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (!attention) return null;
    return (
        <p className={cn('igr:mt-1 igr:text-support', attention.waiting ? 'igr:text-muted-foreground' : 'igr:text-warning')}>
            {attention.message}{' '}
            {attention.waiting ? null : (
                <Link
                    to={`/w/${workspace.id}/${attention.path}`}
                    className="igr:font-medium igr:text-foreground igr:underline igr:underline-offset-2"
                    onClick={(e) => e.stopPropagation()}
                >
                    {t(`flows.list.attention.fix.${attention.kind}`)}
                </Link>
            )}
        </p>
    );
}
