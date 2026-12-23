import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { isMissingThumbnail, parseVideoLink, youtubeThumbnails } from './video';

/*
 * El enlace del video del correo (modulos.md M08, 0.63.0). Se abre al soltar el bloque «Video»: de YouTube trae la
 * miniatura más grande que exista; de otro sitio queda la imagen de muestra para cambiarla por una captura. Se monta
 * al abrirse.
 */

export interface PlacedVideo {
    href: string;
    thumbnail: string | null;
    title: string | null;
}

/** La primera miniatura que carga de verdad (YouTube devuelve una gris de 120 px si no existe). */
function useFirstThumbnail(candidates: string[]): { url: string | null; loading: boolean } {
    const key = candidates.join('|');
    const [found, setFound] = useState<{ key: string; url: string | null } | null>(null);
    useEffect(() => {
        const list = key === '' ? [] : key.split('|');
        if (list.length === 0) return;
        let cancelled = false;
        const tryAt = (index: number) => {
            const src = list[index];
            if (src === undefined) {
                if (!cancelled) setFound({ key, url: null });
                return;
            }
            const image = new Image();
            image.onload = () => {
                if (cancelled) return;
                if (isMissingThumbnail(image.naturalWidth)) tryAt(index + 1);
                else setFound({ key, url: src });
            };
            image.onerror = () => {
                if (!cancelled) tryAt(index + 1);
            };
            image.src = src;
        };
        tryAt(0);
        return () => {
            cancelled = true;
        };
    }, [key]);
    if (candidates.length === 0) return { url: null, loading: false };
    return found?.key === key ? { url: found.url, loading: false } : { url: null, loading: true };
}

export function VideoLinkDialog({ open, onOpenChange, onPick }: { open: boolean; onOpenChange: (open: boolean) => void; onPick: (video: PlacedVideo) => void }) {
    const { t } = useTranslation();
    const [raw, setRaw] = useState('');
    const [title, setTitle] = useState('');
    const link = parseVideoLink(raw);
    const thumb = useFirstThumbnail(link?.provider === 'youtube' && link.id ? youtubeThumbnails(link.id) : []);
    const typed = raw.trim() !== '';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('templates.video.title')}</DialogTitle>
                    <DialogDescription>{t('templates.video.description')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!link) return;
                        onPick({ href: link.href, thumbnail: thumb.url, title: title.trim() || null });
                        onOpenChange(false);
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="igr-video-link">{t('templates.video.link')}</Label>
                        <Input
                            id="igr-video-link"
                            type="url"
                            inputMode="url"
                            autoFocus
                            placeholder="https://www.youtube.com/watch?v=…"
                            value={raw}
                            onChange={(e) => setRaw(e.target.value)}
                            aria-invalid={typed && !link}
                        />
                        <FieldError message={typed && !link ? t('templates.video.invalid') : undefined} />
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="igr-video-title">{t('templates.video.heading')}</Label>
                        <Input id="igr-video-title" maxLength={90} placeholder={t('templates.video.headingPlaceholder')} value={title} onChange={(e) => setTitle(e.target.value)} />
                    </div>
                    {link?.provider === 'youtube' ? (
                        <figure className="igr:space-y-1.5">
                            <div className="igr:relative igr:aspect-video igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted">
                                {thumb.url ? <img src={thumb.url} alt="" className="igr:size-full igr:object-cover" /> : null}
                                <span
                                    aria-hidden
                                    className="igr:absolute igr:inset-0 igr:m-auto igr:flex igr:size-12 igr:items-center igr:justify-center igr:rounded-full igr:bg-black/60 igr:text-lg igr:text-white"
                                >
                                    ▶
                                </span>
                            </div>
                            <figcaption className="igr:text-caption igr:text-muted-foreground">
                                {thumb.loading ? t('templates.video.loadingThumb') : thumb.url ? t('templates.video.youtubeThumb') : t('templates.video.noThumb')}
                            </figcaption>
                        </figure>
                    ) : link ? (
                        <Callout tone="info" title={t('templates.video.otherTitle')}>
                            {t('templates.video.other')}
                        </Callout>
                    ) : null}
                    <p className="igr:text-caption igr:text-muted-foreground">{t('templates.video.why')}</p>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                            {t('templates.video.later')}
                        </Button>
                        <Button type="submit" disabled={!link || thumb.loading}>
                            {t('templates.video.place')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
