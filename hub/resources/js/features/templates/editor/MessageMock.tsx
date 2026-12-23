import { BatteryFull, CheckCheck, ChevronLeft, ExternalLink, Mail, Mic, PhoneCall, Plus, Reply, Signal, Wifi } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { SMS_SCREEN, SMS_SURFACE, WA_BAR, WA_CHAT, WA_FAINT, WA_LINE, WA_LINK, WA_SURFACE, WA_WALLPAPER } from '../waColors';

/*
 * Vistas previas «como las va a ver tu cliente» (Mensajes): un celular con el chat de WhatsApp o los mensajes de texto
 * y un correo en la bandeja. Imitan a propósito los colores de WhatsApp y, con el panel en modo oscuro, los de su modo
 * oscuro (`waColors.ts`); el correo va siempre en blanco, porque así llega. Se usan en el editor de plantillas, la galería,
 * el asistente de campañas y la vista previa de la biblioteca de automatizaciones.
 */

/** La sombra finísima de una burbuja. */
const SHADOW = 'igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]';
/** La barra de arriba de los mensajes de texto. */
const SMS_BAR = 'igr:bg-slate-100 igr:text-slate-900 igr:dark:bg-slate-900 igr:dark:text-slate-100';

function initials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);
    return ((parts[0]?.[0] ?? '') + (parts[1]?.[0] ?? '')).toUpperCase() || '·';
}

/**
 * El marco del celular con la barra del chat (WhatsApp o mensajes de texto). Desde la 0.61.0 lleva la barra de estado
 * del teléfono, el día del chat y, salvo `compact`, la barra para escribir abajo: se lee como un celular de verdad.
 * `compact`: sin el alto mínimo ni la barra de abajo (dentro de una lista).
 */
export function PhoneMock({ business, variant = 'whatsapp', compact = false, children, className }: { business: string; variant?: 'whatsapp' | 'sms'; compact?: boolean; children: ReactNode; className?: string }) {
    const { t } = useTranslation();
    const wa = variant === 'whatsapp';
    return (
        <div className={cn('igr:mx-auto igr:w-full igr:max-w-[320px]', className)}>
            <div className="igr:overflow-hidden igr:rounded-[32px] igr:border-[7px] igr:border-slate-900 igr:bg-slate-900 igr:shadow-[0_18px_40px_-18px_rgba(15,23,42,0.45)] igr:dark:border-slate-700">
                <div className={cn('igr:flex igr:items-center igr:justify-between igr:px-4 igr:pt-1.5 igr:pb-1 igr:text-[11px] igr:font-semibold igr:tabular-nums', wa ? WA_BAR : SMS_BAR)} aria-hidden>
                    <span>9:41</span>
                    <span className="igr:flex igr:items-center igr:gap-1">
                        <Signal className="igr:size-3" />
                        <Wifi className="igr:size-3" />
                        <BatteryFull className="igr:size-3.5" />
                    </span>
                </div>
                <div className={cn('igr:flex igr:items-center igr:gap-2 igr:px-2 igr:pt-1 igr:pb-2.5', wa ? WA_BAR : cn('igr:border-b igr:border-slate-200 igr:dark:border-slate-700', SMS_BAR))}>
                    <ChevronLeft className="igr:size-5 igr:shrink-0 igr:opacity-90" aria-hidden />
                    <span aria-hidden className={cn('igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-full igr:text-[12px] igr:font-semibold', wa ? 'igr:bg-white/20' : 'igr:bg-slate-300 igr:dark:bg-slate-600')}>
                        {initials(business)}
                    </span>
                    <div className="igr:min-w-0">
                        <p className="igr:truncate igr:text-[13.5px] igr:leading-tight igr:font-semibold">{business}</p>
                        <p className={cn('igr:text-[11px] igr:leading-tight', wa ? 'igr:text-white/80' : 'igr:text-slate-500 igr:dark:text-slate-400')}>{wa ? t('templates.mock.businessAccount') : t('templates.mock.sms')}</p>
                    </div>
                </div>
                <div className={cn('igr:flex igr:flex-col igr:gap-1 igr:p-3', !compact && 'igr:min-h-[300px]', wa ? WA_WALLPAPER : SMS_SCREEN)}>
                    <span className={cn('igr:mb-1 igr:self-center igr:rounded-md igr:px-2 igr:py-0.5 igr:text-[11px] igr:font-medium', wa ? 'igr:bg-white/90 igr:text-[#54656f] igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)] igr:dark:bg-[#182229] igr:dark:text-[#8696a0]' : 'igr:text-slate-500 igr:dark:text-slate-400')} aria-hidden>
                        {t('templates.mock.today')}
                    </span>
                    {children}
                </div>
                {!compact ? (
                    <div className={cn('igr:flex igr:items-center igr:gap-1.5 igr:px-2 igr:py-2', wa ? WA_CHAT : cn('igr:border-t igr:border-slate-200 igr:dark:border-slate-700', SMS_SCREEN))} aria-hidden>
                        <Plus className={cn('igr:size-5 igr:shrink-0', wa ? 'igr:text-[#54656f] igr:dark:text-[#8696a0]' : 'igr:text-slate-500 igr:dark:text-slate-400')} />
                        <span className={cn('igr:h-8 igr:flex-1 igr:rounded-full igr:px-3 igr:text-[12.5px] igr:leading-8', wa ? 'igr:bg-white igr:text-[#8696a0] igr:dark:bg-[#202c33]' : 'igr:border igr:border-slate-300 igr:text-slate-400 igr:dark:border-slate-700')}>
                            {wa ? t('templates.mock.typeMessage') : t('templates.mock.typeSms')}
                        </span>
                        <span className={cn('igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-full', wa ? 'igr:bg-[#00a884] igr:text-white' : 'igr:bg-slate-200 igr:text-slate-600 igr:dark:bg-slate-800 igr:dark:text-slate-300')}>
                            <Mic className="igr:size-4" />
                        </span>
                    </div>
                ) : null}
            </div>
        </div>
    );
}

/**
 * Una burbuja de WhatsApp de la empresa: encabezado, cuerpo, pie, hora y los botones debajo. `call`: el botón «Llamar por
 * WhatsApp» o el de aceptar llamadas del permiso (0.36.0), con el ícono del teléfono.
 */
export function WaBubble({ header, body, footer, buttons = [], time = '10:00' }: { header?: string | null; body: string; footer?: string | null; buttons?: { text: string; url?: boolean; call?: boolean }[]; time?: string }) {
    return (
        <div className="igr:max-w-[88%] igr:self-start">
            <div className={cn('igr:rounded-lg igr:rounded-tl-none igr:px-2.5 igr:pt-1.5 igr:pb-1 igr:text-[13.5px] igr:leading-[19px]', WA_SURFACE, SHADOW)}>
                {header ? <p className="igr:mb-0.5 igr:font-semibold">{header}</p> : null}
                <p className="igr:break-words igr:whitespace-pre-wrap">{body}</p>
                {footer ? <p className={cn('igr:mt-1 igr:text-[12px]', WA_FAINT)}>{footer}</p> : null}
                <p className={cn('igr:mt-0.5 igr:flex igr:items-center igr:justify-end igr:gap-1 igr:text-[11px]', WA_FAINT)}>
                    {time}
                    <CheckCheck className="igr:size-3.5 igr:text-[#53bdeb]" aria-hidden />
                </p>
            </div>
            {buttons.length > 0 ? (
                <div className={cn('igr:mt-0.5 igr:overflow-hidden igr:rounded-lg', WA_SURFACE, SHADOW)}>
                    {buttons.map((b, i) => (
                        <p key={`${b.text}-${i}`} className={cn('igr:flex igr:items-center igr:justify-center igr:gap-1.5 igr:px-3 igr:py-2 igr:text-[13.5px] igr:font-medium', WA_LINK, i > 0 && cn('igr:border-t', WA_LINE))}>
                            {b.call ? <PhoneCall className="igr:size-3.5" aria-hidden /> : b.url ? <ExternalLink className="igr:size-3.5" aria-hidden /> : <Reply className="igr:size-3.5" aria-hidden />}
                            {b.text}
                        </p>
                    ))}
                </div>
            ) : null}
        </div>
    );
}

/** Un mensaje de texto (SMS) recibido. */
export function SmsBubble({ text }: { text: string }) {
    return <div className={cn('igr:max-w-[85%] igr:self-start igr:rounded-2xl igr:rounded-bl-sm igr:px-3 igr:py-2 igr:text-[13.5px] igr:whitespace-pre-wrap', SMS_SURFACE)}>{text}</div>;
}

/**
 * Un correo HTML a escala (0.61.0): el correo de 600 px como se ve en una pantalla de ese ancho, reducido para caber en el
 * contenedor, en un iframe aislado (sin scripts). `interactive`: se puede desplazar; si no, es una miniatura.
 */
export function ScaledEmail({ html, title, height, width = 640, interactive = false, className }: { html: string; title: string; height: number; width?: number; interactive?: boolean; className?: string }) {
    const ref = useRef<HTMLDivElement>(null);
    const [scale, setScale] = useState(1);
    useEffect(() => {
        const el = ref.current;
        if (!el || typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver((entries) => {
            const w = entries[0]?.contentRect.width ?? width;
            setScale(w > 0 ? Math.min(1, w / width) : 1);
        });
        observer.observe(el);
        return () => observer.disconnect();
    }, [width]);
    return (
        <div ref={ref} className={cn('igr:relative igr:w-full igr:overflow-hidden igr:bg-white', className)} style={{ height }}>
            <iframe
                title={title}
                sandbox=""
                srcDoc={html}
                tabIndex={interactive ? 0 : -1}
                aria-hidden={interactive ? undefined : true}
                className={cn('igr:absolute igr:top-0 igr:left-0 igr:origin-top-left igr:border-0 igr:bg-white', !interactive && 'igr:pointer-events-none')}
                style={{ width, height: height / scale, transform: `scale(${String(scale)})` }}
            />
        </div>
    );
}

/**
 * Un correo en la bandeja de entrada: quién lo envía, asunto, preencabezado y el inicio del texto. Con `html` (0.61.0),
 * el correo abierto: el mismo encabezado y debajo el correo de verdad a escala, para ver lo que verá la persona.
 */
export function EmailMock({ business, subject, preheader, text, html, htmlHeight = 440, className }: { business: string; subject: string | null; preheader?: string | null; text?: string | null; html?: string | null; htmlHeight?: number; className?: string }) {
    const { t } = useTranslation();
    return (
        <div className={cn('igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs', className)}>
            <div className="igr:flex igr:items-center igr:gap-2.5 igr:border-b igr:bg-muted/40 igr:px-3 igr:py-2.5">
                <span aria-hidden className="igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-brand-soft igr:text-[12px] igr:font-semibold igr:text-brand-soft-foreground">
                    {initials(business)}
                </span>
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:truncate igr:text-support igr:font-semibold igr:text-foreground">{business}</p>
                    <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{t('templates.mock.toYou')}</p>
                </div>
                <Mail className="igr:size-4 igr:text-muted-foreground" aria-hidden />
            </div>
            <div className="igr:space-y-1 igr:px-3 igr:py-3">
                <p className="igr:text-body igr:font-semibold igr:text-foreground">{subject ?? t('templates.mock.noSubject')}</p>
                {preheader ? <p className="igr:text-support igr:text-muted-foreground">{preheader}</p> : null}
                {!html && text ? <p className="igr:mt-2 igr:line-clamp-6 igr:text-support igr:whitespace-pre-wrap igr:text-foreground/90">{text}</p> : null}
            </div>
            {html ? <ScaledEmail html={html} title={t('templates.preview.title')} height={htmlHeight} interactive className="igr:border-t" /> : null}
        </div>
    );
}
