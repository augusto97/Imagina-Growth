import { useEffect, useRef, useState, type RefObject } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { type TemplateSummary, useTemplateThumbnail } from './api';
import { humanizeLiquid, readableExcerpt } from './content';
import { ScaledEmail } from './editor/MessageMock';
import { SMS_SCREEN, SMS_SURFACE, WA_SURFACE, WA_WALLPAPER } from './waColors';

/** ¿Ya se ve en pantalla? (una vez visible queda así). Sin IntersectionObserver (pruebas), sí. */
export function useInView<T extends Element>(ref: RefObject<T | null>, margin = '200px'): boolean {
    const [seen, setSeen] = useState(() => typeof IntersectionObserver === 'undefined');
    useEffect(() => {
        const el = ref.current;
        if (seen || !el || typeof IntersectionObserver === 'undefined') return;
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((e) => e.isIntersecting)) {
                    setSeen(true);
                    observer.disconnect();
                }
            },
            { rootMargin: margin },
        );
        observer.observe(el);
        return () => observer.disconnect();
    }, [ref, seen, margin]);
    return seen;
}

/**
 * La miniatura de una plantilla (0.61.0): la burbuja de WhatsApp sobre el fondo del chat o el mensaje de texto, con los
 * datos de ejemplo; en un correo, el correo de verdad a escala (se pide al hub solo cuando se ve en pantalla).
 */
export function TemplateThumb({ tpl, examples, height = 168, className }: { tpl: TemplateSummary; examples: Record<string, string>; height?: number; className?: string }) {
    const { workspace } = useWorkspace();
    const text = readableExcerpt(tpl.preview ?? tpl.excerpt, { business: workspace.name, examples });
    if (tpl.channel === 'email') return <EmailThumb tpl={tpl} height={height} className={className} />;
    const wa = tpl.channel === 'whatsapp';
    return (
        <div className={cn('igr:relative igr:overflow-hidden igr:p-3', wa ? WA_WALLPAPER : SMS_SCREEN, className)} style={{ height }} aria-hidden>
            {text !== '' ? (
                <div
                    className={cn(
                        'igr:max-w-[92%] igr:px-2.5 igr:py-1.5 igr:text-caption igr:leading-4 igr:break-words igr:whitespace-pre-line igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]',
                        wa ? cn('igr:rounded-lg igr:rounded-tl-none', WA_SURFACE) : cn('igr:rounded-2xl igr:rounded-bl-sm', SMS_SURFACE),
                    )}
                >
                    <p className="igr:line-clamp-[8]">{text}</p>
                </div>
            ) : (
                <div className="igr:h-16 igr:w-3/4 igr:rounded-lg igr:rounded-tl-none igr:border igr:border-dashed igr:border-slate-300 igr:bg-white/60 igr:dark:border-white/20 igr:dark:bg-white/5" />
            )}
            <div className="igr:pointer-events-none igr:absolute igr:inset-x-0 igr:bottom-0 igr:h-8 igr:bg-gradient-to-t igr:from-black/5 igr:to-transparent" />
        </div>
    );
}

function EmailThumb({ tpl, height, className }: { tpl: TemplateSummary; height: number; className?: string | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const ref = useRef<HTMLDivElement>(null);
    const visible = useInView(ref);
    const preview = useTemplateThumbnail(workspace.id, tpl.id, tpl.updated_at, visible);
    const html = preview.data?.html ?? null;
    return (
        <div ref={ref} className={cn('igr:relative igr:overflow-hidden igr:bg-slate-100 igr:px-4 igr:pt-3', className)} style={{ height }} aria-hidden>
            {html ? (
                <ScaledEmail html={html} title={t('templates.preview.title')} height={height} width={600} className="igr:rounded-t-md igr:shadow-sm" />
            ) : (
                <EmailSheet subject={humanizeLiquid(tpl.subject ?? tpl.name, workspace.name)} />
            )}
        </div>
    );
}

/** El correo antes de verlo (o si no se pudo armar): una hoja quieta con su asunto. Un brillo aquí parecía que la pantalla seguía cargando. */
export function EmailSheet({ subject }: { subject: string }) {
    return (
        <div className="igr:flex igr:h-full igr:flex-col igr:gap-1.5 igr:rounded-t-md igr:bg-white igr:p-3">
            <p className="igr:line-clamp-2 igr:text-caption igr:font-semibold igr:text-slate-800">{subject}</p>
            <div className="igr:h-1.5 igr:w-full igr:shrink-0 igr:rounded-full igr:bg-slate-200" />
            <div className="igr:h-1.5 igr:w-4/5 igr:shrink-0 igr:rounded-full igr:bg-slate-200" />
        </div>
    );
}
