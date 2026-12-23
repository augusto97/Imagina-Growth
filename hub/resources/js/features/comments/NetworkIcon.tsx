import { useTranslation } from 'react-i18next';
import { BrandGlyph } from '@/components/ui/brand-mark';
import { cn } from '@/lib/cn';
import type { CommentNetwork } from './logic';

/**
 * El logo de la red de un comentario con su nombre para lectores de pantalla. Un comentario de Facebook lleva el de Facebook
 * (hasta la 0.83.0 salía el de Messenger, que es por donde llegan los chats, no los comentarios).
 */
export function NetworkIcon({ network, className }: { network: CommentNetwork; className?: string }) {
    const { t } = useTranslation();
    return (
        <span role="img" aria-label={t(`comments.networks.${network}`)} className={cn('igr:inline-flex igr:size-3.5 igr:shrink-0', className)}>
            <BrandGlyph brand={network} className="igr:size-full" />
        </span>
    );
}
