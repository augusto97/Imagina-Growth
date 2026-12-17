import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { ChannelIcon } from '@/features/inbox/ChannelIcon';
import { channelOf, type CommentNetwork } from './logic';

/*
 * El ícono de la red de un comentario (0.66.0): Instagram y Facebook usan los de la bandeja (Facebook con el de Messenger,
 * por donde llegan sus chats) y LinkedIn el suyo, el cuadro azul con «in», dibujado aquí (SVG en línea, sin archivos).
 */

function LinkedInGlyph({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden>
            <rect x="2" y="2" width="20" height="20" rx="4" fill="#0A66C2" />
            <path fill="#fff" d="M6.4 9.6h2.5V18H6.4V9.6Zm1.25-4a1.45 1.45 0 1 1 0 2.9 1.45 1.45 0 0 1 0-2.9ZM10.6 9.6H13v1.15h.04c.33-.63 1.15-1.3 2.37-1.3 2.53 0 3 1.67 3 3.83V18h-2.5v-4.15c0-.99-.02-2.26-1.38-2.26-1.38 0-1.6 1.08-1.6 2.19V18h-2.5V9.6Z" />
        </svg>
    );
}

/** El ícono de la red con su nombre para lectores de pantalla. */
export function NetworkIcon({ network, className }: { network: CommentNetwork; className?: string }) {
    const { t } = useTranslation();
    if (network !== 'linkedin') return <ChannelIcon channel={channelOf(network)} className={className} />;
    return (
        <span role="img" aria-label={t('comments.networks.linkedin')} className={cn('igr:inline-flex igr:size-3.5 igr:shrink-0', className)}>
            <LinkedInGlyph className="igr:size-full" />
        </span>
    );
}
