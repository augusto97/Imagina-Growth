import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useLibraryPreview } from '@/features/templates/api';
import { PhoneMock, WaBubble } from '@/features/templates/editor/MessageMock';
import { PreviewView } from '@/features/templates/editor/PreviewPanel';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useWaGalleryPreview } from './api';
import type { GalleryEntry } from './types';

/*
 * La vista previa grande de un diseño de la galería (0.62.0: compartida entre Plantillas y el asistente de campañas):
 * el correo completo o el WhatsApp en un celular, con los datos de ejemplo. `footer` pone la acción de cada pantalla
 * («Instalar», «Usar este diseño»); sin ella el diálogo solo muestra.
 */
export function GalleryPreviewDialog({ entry, onClose, footer }: { entry: GalleryEntry | null; onClose: () => void; footer?: (entry: GalleryEntry) => ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const email = useLibraryPreview(workspace.id, entry?.channel === 'email' ? entry.key : null, null);
    const wa = useWaGalleryPreview(workspace.id, entry?.channel === 'whatsapp' ? entry.key : null);
    const actions = entry && footer ? footer(entry) : null;
    return (
        <Dialog open={entry !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className={entry?.channel === 'email' ? 'igr:max-w-4xl' : 'igr:max-w-lg'}>
                <DialogHeader>
                    <DialogTitle>{entry?.name}</DialogTitle>
                    <DialogDescription>{entry?.channel === 'whatsapp' ? t('templates.gallery.waPreviewHelp', { category: t(`templates.categories.${entry.category}`) }) : t('templates.preview.sampleHelp')}</DialogDescription>
                </DialogHeader>
                {entry?.channel === 'email' ? (
                    email.isPending ? (
                        <Skeleton className="igr:h-[420px]" />
                    ) : blockedByError(email) ? (
                        <ErrorState error={email.error} />
                    ) : (
                        <PreviewView result={email.data} channel="email" />
                    )
                ) : entry ? (
                    wa.isPending ? (
                        <Skeleton className="igr:mx-auto igr:h-80 igr:max-w-[320px] igr:rounded-[30px]" />
                    ) : blockedByError(wa) || !wa.data.ok ? (
                        <ErrorState error={wa.error} />
                    ) : (
                        <PhoneMock business={workspace.name}>
                            <WaBubble body={wa.data.text ?? ''} footer={wa.data.whatsapp?.footer ?? null} buttons={(wa.data.whatsapp?.buttons ?? []).map((b) => ({ text: b.text, url: b.type === 'URL' }))} />
                        </PhoneMock>
                    )
                ) : null}
                {actions ? <DialogFooter>{actions}</DialogFooter> : null}
            </DialogContent>
        </Dialog>
    );
}
