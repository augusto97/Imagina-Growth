import { LifeBuoy } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { ConnectionGuideCard } from './model';

/**
 * «Ver cómo se arregla» en una pantalla que no trae la guía (0.81.0): abre la tarjeta de Conexiones con la guía en el
 * problema (`?tarjeta=google&ayuda=audiences`). Si la guía no lo explica, sale la lista completa.
 */
export function GuideHelpLink({ card, problem = '', className }: { card: ConnectionGuideCard; problem?: string; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Link to={`/w/${workspace.id}/conexiones?tarjeta=${card}&ayuda=${problem}`} className={`igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-primary igr:hover:underline ${className ?? ''}`}>
            <LifeBuoy className="igr:size-3.5" aria-hidden />
            {t('guides.ui.howToFix')}
        </Link>
    );
}
