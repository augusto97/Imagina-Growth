import { useTranslation } from 'react-i18next';
import { BrandGlyph } from '@/components/ui/brand-mark';
import { cn } from '@/lib/cn';
import type { InboxChannel } from './types';

/*
 * Íconos de los canales con sus colores de marca (0.9.0): WhatsApp, Messenger e Instagram usan los logos compartidos
 * (`components/ui/brand-mark.tsx`); el chat de la web (0.21.0) y el correo (0.96.0), que no son de una marca, se dibujan aquí.
 */

/** El chat de la web (0.21.0): un globo terráqueo en el índigo de la marca. */
function WebGlyph({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden>
            <circle cx="12" cy="12" r="10" fill="#4F46E5" />
            <g fill="none" stroke="#fff" strokeWidth="1.5" strokeLinecap="round">
                <circle cx="12" cy="12" r="6.3" />
                <path d="M5.7 12h12.6M12 5.7c-1.9 1.8-2.8 3.9-2.8 6.3s.9 4.5 2.8 6.3M12 5.7c1.9 1.8 2.8 3.9 2.8 6.3s-.9 4.5-2.8 6.3" />
            </g>
        </svg>
    );
}

/** El correo (0.96.0): un sobre en azul, para que no se confunda con el globo de la web. */
export function MailGlyph({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden>
            <circle cx="12" cy="12" r="10" fill="#0369A1" />
            <g fill="none" stroke="#fff" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round">
                <rect x="6" y="7.8" width="12" height="8.6" rx="1.4" />
                <path d="m6.4 8.8 5.6 4.3 5.6-4.3" />
            </g>
        </svg>
    );
}

/** Ícono del canal de la conversación (WhatsApp, Messenger, Instagram, la web o el correo) en sus colores, con su nombre para lectores de pantalla. */
export function ChannelIcon({ channel, className }: { channel: InboxChannel; className?: string }) {
    const { t } = useTranslation();
    // El nombre se escribe como va dentro de una frase («por correo»); solo, empieza con mayúscula.
    const name = t(`inbox.channel.${channel}`);
    return (
        <span role="img" aria-label={name.charAt(0).toUpperCase() + name.slice(1)} className={cn('igr:inline-flex igr:size-3.5 igr:shrink-0', className)}>
            {channel === 'web' ? <WebGlyph className="igr:size-full" /> : channel === 'email' ? <MailGlyph className="igr:size-full" /> : <BrandGlyph brand={channel} className="igr:size-full" />}
        </span>
    );
}

/** El ícono del canal montado sobre la esquina del avatar (como en las apps de mensajería). */
export function ChannelBadge({ channel, className }: { channel: InboxChannel; className?: string }) {
    return (
        <span className={cn('igr:absolute igr:-right-0.5 igr:-bottom-0.5 igr:flex igr:size-4 igr:items-center igr:justify-center igr:rounded-full igr:bg-card igr:ring-2 igr:ring-card', className)}>
            <ChannelIcon channel={channel} className="igr:size-3.5" />
        </span>
    );
}
