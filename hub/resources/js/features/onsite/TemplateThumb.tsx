import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { LucideIcon } from 'lucide-react';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useTemplatePreview } from './api';
import { LIVE_PREVIEW_SANDBOX } from './LivePreview';

/** Alto de la miniatura en la tarjeta de la galería. */
export const THUMB_HEIGHT = 132;

/**
 * La miniatura real de una plantilla (0.34.0, revisión de módulos W11): el widget que crearía «Usar», pintado por el hub
 * con los mismos paquetes del plugin y escalado a la tarjeta. Se pide solo cuando la tarjeta se ve (la galería puede
 * tener una docena) y no se puede tocar: es una imagen, la vista previa que se usa está en el editor. Sin los paquetes
 * en el servidor, o en el chat de la web, queda el ícono de siempre.
 */
export function TemplateThumb({ templateKey, name, icon: Icon }: { templateKey: string; name: string; icon: LucideIcon }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const box = useRef<HTMLDivElement>(null);
    const [seen, setSeen] = useState(typeof IntersectionObserver === 'undefined');
    useEffect(() => {
        const el = box.current;
        if (seen || !el) return;
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((e) => e.isIntersecting)) {
                setSeen(true);
                observer.disconnect();
            }
        });
        observer.observe(el);
        return () => observer.disconnect();
    }, [seen]);
    const preview = useTemplatePreview(workspace.id, templateKey, seen);
    const html = preview.data?.html ?? null;
    return (
        <div ref={box} className="igr:relative igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted/40" style={{ height: THUMB_HEIGHT }}>
            {html ? (
                <div role="img" aria-label={t('onsite.gallery.thumbAria', { name })} className="igr:pointer-events-none igr:select-none" inert>
                    <PagePreviewFrame device="desktop" virtualWidth={1024} height={THUMB_HEIGHT} srcDoc={html} sandbox={LIVE_PREVIEW_SANDBOX} title={t('onsite.gallery.thumbAria', { name })} />
                </div>
            ) : preview.isPending && seen ? (
                <Skeleton className="igr:size-full" />
            ) : (
                <div className="igr:flex igr:size-full igr:items-center igr:justify-center igr:text-brand-soft-foreground" data-thumb="icon">
                    <span className="igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-xl igr:bg-brand-soft">
                        <Icon className="igr:size-5" aria-hidden />
                    </span>
                </div>
            )}
        </div>
    );
}
