import { CheckCheck, Copy, ExternalLink, FileText, Image, MapPin, PhoneCall, Play, Reply, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { chatPieces } from '@/features/agent/chatText';
import { EmailMock, PhoneMock, SmsBubble } from '@/features/templates/editor/MessageMock';
import { WA_FAINT, WA_LINE, WA_LINK, WA_SURFACE } from '@/features/templates/waColors';
import { cn } from '@/lib/cn';
import type { SeenMessage as Message } from './types';

/*
 * El mensaje de una campaña como lo ve quien la aprueba (0.94.0): sale de la copia que se guardó al pedirla, con los datos de una persona de
 * ejemplo, así que la app, la página del enlace y la prueba muestran lo mismo aunque después cambie.
 */

type WhatsApp = Extract<Message, { kind: 'whatsapp' }>;

const web = (value: string | null | undefined): string | null => (value && /^https?:\/\//i.test(value) ? value : null);
/** «ejemplo.com/tienda» */
const short = (url: string): string => url.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, '');

export function SeenMessage({ message, business, htmlHeight = 460 }: { message: Message; business: string; htmlHeight?: number }) {
    const { t } = useTranslation();
    if (message.kind === 'email') {
        return <EmailMock business={business} subject={message.subject} preheader={message.preheader} html={message.html} htmlHeight={htmlHeight} />;
    }
    if (message.kind === 'sms') {
        return (
            <>
                <PhoneMock business={business} variant="sms" compact>
                    <SmsBubble text={message.text} />
                </PhoneMock>
                {(message.segments ?? 1) > 1 ? <Below>{t('approvals.seen.smsParts', { count: message.segments })}</Below> : null}
            </>
        );
    }
    return (
        <>
            <PhoneMock business={business} compact>
                <WhatsAppBubble message={message} />
            </PhoneMock>
            {message.buttons.map((b, i) => {
                const url = b.type === 'URL' ? web(b.to) : null;
                if (url) return <Below key={i}>{t('approvals.seen.buttonGoes', { text: b.text, url: short(url) })}</Below>;
                return b.type === 'PHONE_NUMBER' && b.to ? <Below key={i}>{t('approvals.seen.buttonCalls', { text: b.text, phone: b.to })}</Below> : null;
            })}
            {message.asks_to_call ? <Below>{t('approvals.seen.asksToCall')}</Below> : null}
        </>
    );
}

function Below({ children }: { children: ReactNode }) {
    return <p className="igr:mt-2 igr:text-center igr:text-caption igr:break-words igr:text-muted-foreground">{children}</p>;
}

const BUTTON_ICON: Record<string, LucideIcon> = { URL: ExternalLink, PHONE_NUMBER: PhoneCall, VOICE_CALL: PhoneCall, COPY_CODE: Copy };

function WhatsAppBubble({ message: m }: { message: WhatsApp }) {
    const { t } = useTranslation();
    return (
        <div className="igr:w-[92%] igr:self-start">
            <div className={cn('igr:rounded-lg igr:rounded-tl-none igr:px-2 igr:pt-1.5 igr:pb-1 igr:text-support igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]', WA_SURFACE)}>
                {m.header ? <Header header={m.header} /> : null}
                <p className="igr:px-0.5 igr:break-words igr:whitespace-pre-wrap">
                    <Formatted text={m.text} />
                </p>
                {m.footer ? <p className={cn('igr:mt-1 igr:px-0.5 igr:text-caption', WA_FAINT)}>{m.footer}</p> : null}
                <p className={cn('igr:mt-0.5 igr:flex igr:items-center igr:justify-end igr:gap-1 igr:text-caption', WA_FAINT)} aria-hidden>
                    10:00
                    <CheckCheck className="igr:size-3.5 igr:text-[#53bdeb]" />
                </p>
            </div>
            {m.buttons.length > 0 ? (
                <ul aria-label={t('approvals.seen.buttons')} className={cn('igr:mt-0.5 igr:overflow-hidden igr:rounded-lg igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]', WA_SURFACE)}>
                    {m.buttons.map((b, i) => {
                        const Icon = BUTTON_ICON[b.type] ?? Reply;
                        return (
                            <li key={i} className={cn('igr:flex igr:items-center igr:justify-center igr:gap-1.5 igr:px-3 igr:py-2 igr:text-center igr:text-support igr:font-medium', WA_LINK, i > 0 && cn('igr:border-t', WA_LINE))}>
                                <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                {b.type === 'COPY_CODE' && b.to ? t('approvals.seen.copyCode', { code: b.to }) : b.text}
                            </li>
                        );
                    })}
                </ul>
            ) : null}
        </div>
    );
}

const MEDIA: Record<string, LucideIcon> = { image: Image, video: Play, document: FileText, location: MapPin };

/** La imagen, el video o el título de arriba. Sin su dirección (la pone un dato de cada persona) se nombra lo que va ahí. */
function Header({ header }: { header: NonNullable<WhatsApp['header']> }) {
    const { t } = useTranslation();
    if (header.type === 'text') return <p className="igr:mb-0.5 igr:px-0.5 igr:font-semibold igr:break-words">{header.value}</p>;
    const url = web(header.value);
    if (header.type === 'image' && url) return <img src={url} alt={t('approvals.seen.image')} referrerPolicy="no-referrer" className="igr:mb-1.5 igr:max-h-64 igr:w-full igr:rounded-md igr:object-cover" />;
    if (header.type === 'video' && url) return <video controls preload="metadata" src={url} aria-label={t('approvals.seen.video')} className="igr:mb-1.5 igr:max-h-64 igr:w-full igr:rounded-md igr:bg-black" />;
    const Icon = MEDIA[header.type] ?? FileText;
    const box = 'igr:mb-1.5 igr:flex igr:items-center igr:justify-center igr:gap-2 igr:rounded-md igr:bg-black/5 igr:px-3 igr:py-6 igr:text-support igr:dark:bg-white/10';
    const name = (
        <>
            <Icon className="igr:size-4 igr:shrink-0" aria-hidden />
            {t(`approvals.seen.media.${header.type}`)}
        </>
    );
    return url ? (
        <a href={url} target="_blank" rel="noopener noreferrer nofollow" className={cn(box, 'igr:underline igr:underline-offset-2')}>
            {name}
        </a>
    ) : (
        <p className={box}>{name}</p>
    );
}

/** *negrita*, _cursiva_, ~tachado~ y los enlaces, como los pinta WhatsApp. */
function Formatted({ text }: { text: string }) {
    return (
        <>
            {chatPieces(text).map((p, i) => {
                switch (p.kind) {
                    case 'bold':
                        return <strong key={i}>{p.text}</strong>;
                    case 'italic':
                        return <em key={i}>{p.text}</em>;
                    case 'strike':
                        return <s key={i}>{p.text}</s>;
                    case 'mono':
                        return <code key={i}>{p.text}</code>;
                    case 'link':
                        return (
                            <span key={i} className={cn('igr:break-all', WA_LINK)}>
                                {p.text}
                            </span>
                        );
                    default:
                        return <span key={i}>{p.text}</span>;
                }
            })}
        </>
    );
}
