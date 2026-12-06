import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import type { InboxChannel } from './types';

/*
 * Íconos de los canales con sus colores de marca (0.9.0): la burbuja con el teléfono en verde de WhatsApp, la burbuja
 * con el rayo en azul de Messenger y la cámara con el degradado de Instagram; el globo del chat de la web (0.21.0).
 * Dibujados aquí (SVG en línea, sin archivos).
 */

function WhatsAppGlyph({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden>
            <path fill="#25D366" d="M12 2.2a9.8 9.8 0 0 0-8.4 14.8L2.2 21.8l4.9-1.3A9.8 9.8 0 1 0 12 2.2Z" />
            <path
                fill="#fff"
                d="M9.2 7.1c-.2-.4-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3c-.3.3-1 .9-1 2.2s1 2.6 1.1 2.8c.1.2 1.9 3 4.7 4.1 2.3.9 2.8.7 3.3.7s1.6-.7 1.8-1.3c.2-.7.2-1.2.2-1.3l-.6-.4-1.9-.9c-.3-.1-.5-.1-.7.1l-.9 1.1c-.2.2-.3.2-.6.1-.3-.1-1.2-.5-2.3-1.4a8.3 8.3 0 0 1-1.6-2c-.2-.3 0-.4.1-.6l.4-.5.3-.5c.1-.2 0-.4 0-.5l-.9-2.1Z"
            />
        </svg>
    );
}

function MessengerGlyph({ className }: { className?: string }) {
    const id = useId();
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden>
            <defs>
                <linearGradient id={id} x1="0" y1="1" x2="1" y2="0">
                    <stop offset="0" stopColor="#0866FF" />
                    <stop offset="1" stopColor="#A033FF" />
                </linearGradient>
            </defs>
            <path fill={`url(#${id})`} d="M12 2C6.4 2 2 6.1 2 11.3c0 2.9 1.4 5.4 3.6 7.1V22l3.3-1.8c1 .3 2 .4 3.1.4 5.6 0 10-4.1 10-9.3S17.6 2 12 2Z" />
            <path fill="#fff" d="m6.6 14.4 3-4.7c.5-.8 1.5-.9 2.2-.4l2.4 1.8c.2.2.5.2.7 0l3.2-2.4c.4-.3 1 .2.7.6l-3 4.7c-.5.8-1.5.9-2.2.4l-2.4-1.8a.6.6 0 0 0-.7 0l-3.2 2.4c-.4.3-1-.2-.7-.6Z" />
        </svg>
    );
}

function InstagramGlyph({ className }: { className?: string }) {
    const id = useId();
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden>
            <defs>
                <linearGradient id={id} x1="0" y1="1" x2="1" y2="0">
                    <stop offset="0" stopColor="#FEDA75" />
                    <stop offset=".35" stopColor="#FA7E1E" />
                    <stop offset=".6" stopColor="#D62976" />
                    <stop offset="1" stopColor="#4F5BD5" />
                </linearGradient>
            </defs>
            <rect x="2.5" y="2.5" width="19" height="19" rx="5.5" fill={`url(#${id})`} />
            <rect x="6.3" y="6.3" width="11.4" height="11.4" rx="3.6" fill="none" stroke="#fff" strokeWidth="1.7" />
            <circle cx="12" cy="12" r="2.7" fill="none" stroke="#fff" strokeWidth="1.7" />
            <circle cx="16.4" cy="7.6" r="1" fill="#fff" />
        </svg>
    );
}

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

const GLYPHS = { whatsapp: WhatsAppGlyph, messenger: MessengerGlyph, instagram: InstagramGlyph, web: WebGlyph } as const;

/** Ícono del canal de la conversación (WhatsApp, Messenger, Instagram o la web) en sus colores, con su nombre para lectores de pantalla. */
export function ChannelIcon({ channel, className }: { channel: InboxChannel; className?: string }) {
    const { t } = useTranslation();
    const Glyph = GLYPHS[channel];
    return (
        <span role="img" aria-label={t(`inbox.channel.${channel}`)} className={cn('igr:inline-flex igr:size-3.5 igr:shrink-0', className)}>
            <Glyph className="igr:size-full" />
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
