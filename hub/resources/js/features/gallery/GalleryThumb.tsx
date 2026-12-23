import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useLibraryPreview, useVariableExamples } from '@/features/templates/api';
import { humanizeLiquid, readableExcerpt } from '@/features/templates/content';
import { ScaledEmail, WaBubble } from '@/features/templates/editor/MessageMock';
import { EmailSheet, useInView } from '@/features/templates/Thumbs';
import { WA_FADE, WA_WALLPAPER } from '@/features/templates/waColors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { GalleryEntry } from './types';

/*
 * La miniatura de un diseño de la galería (0.62.0: compartida entre Plantillas y el asistente de campañas): la burbuja
 * de WhatsApp sobre el fondo del chat, con los datos de ejemplo, o el correo de verdad a escala.
 */

export function GalleryThumb({ entry, height = 176, className }: { entry: GalleryEntry; height?: number; className?: string }) {
    const { workspace } = useWorkspace();
    const examples = useVariableExamples(workspace.id);
    if (entry.channel === 'email') return <GalleryEmailThumb entry={entry} height={height} className={className} />;
    const body = readableExcerpt(entry.text ?? '', { business: workspace.name, examples });
    return (
        <div className={cn('igr:relative igr:overflow-hidden igr:p-3', WA_WALLPAPER, className)} style={{ height }}>
            {/* Un poco más chico que en el celular: caben el texto y el primer botón. */}
            <div className="igr:flex igr:flex-col igr:[zoom:0.86]">
                <WaBubble body={body} buttons={(entry.whatsapp?.buttons ?? []).slice(0, 2).map((b) => ({ text: b.text, url: b.type === 'URL' }))} />
            </div>
            {/* El texto largo se desvanece abajo: el mensaje completo está en «Ver». */}
            <div aria-hidden className={cn('igr:pointer-events-none igr:absolute igr:inset-x-0 igr:bottom-0 igr:h-10 igr:bg-gradient-to-t', WA_FADE)} />
        </div>
    );
}

/** El correo de la galería a escala (se pide al hub solo cuando la tarjeta se ve en pantalla), con su asunto encima. */
function GalleryEmailThumb({ entry, height, className }: { entry: GalleryEntry; height: number; className?: string | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const ref = useRef<HTMLDivElement>(null);
    const visible = useInView(ref);
    const preview = useLibraryPreview(workspace.id, visible ? entry.key : null, null);
    const html = preview.data?.html ?? null;
    return (
        <div ref={ref} className={cn('igr:overflow-hidden igr:bg-slate-100 igr:px-4 igr:pt-3', className)} style={{ height }}>
            {html ? (
                <ScaledEmail html={html} title={t('templates.preview.title')} height={height} width={600} className="igr:rounded-t-md igr:shadow-sm" />
            ) : (
                <EmailSheet subject={humanizeLiquid(entry.subject ?? entry.name, workspace.name)} />
            )}
        </div>
    );
}
