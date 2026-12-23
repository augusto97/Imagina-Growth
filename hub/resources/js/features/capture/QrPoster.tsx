import { Printer } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { useBrandKit } from '@/features/settings/brandKit';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { HINT_MAX, PAPER_ORDER, PAPERS, posterFrom, printPoster, TITLE_MAX, urlFits, type PaperSize, type Poster } from './poster';

/**
 * «Cartel para imprimir» (0.33.0, revisión de módulos K15): el QR en una hoja lista para el mostrador o un volante, con
 * el título, una línea de ayuda, el nombre del negocio y su logo y color del kit de marca. La vista previa es la misma
 * hoja a escala; «Imprimir» abre el diálogo del navegador (también sirve «Guardar como PDF» para la imprenta).
 */
export function QrPosterDialog({
    open,
    onOpenChange,
    url,
    qrSrc,
    name,
    defaultTitle,
    defaultHint,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    url: string;
    /** El QR en SVG (nítido a cualquier tamaño). */
    qrSrc: string;
    name: string;
    defaultTitle?: string;
    defaultHint?: string;
}) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{t('capture.poster.title')}</DialogTitle>
                    <DialogDescription>{t('capture.poster.description')}</DialogDescription>
                </DialogHeader>
                {open ? (
                    <PosterForm
                        url={url}
                        qrSrc={qrSrc}
                        name={name}
                        defaultTitle={defaultTitle ?? t('capture.poster.defaultTitle')}
                        defaultHint={defaultHint ?? t('capture.poster.defaultHint')}
                        onDone={() => onOpenChange(false)}
                    />
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

function PosterForm({
    url,
    qrSrc,
    name,
    defaultTitle,
    defaultHint,
    onDone,
}: {
    url: string;
    qrSrc: string;
    name: string;
    defaultTitle: string;
    defaultHint: string;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSeeKit = useCan('viewDashboards');
    const kit = useBrandKit(workspace.id, canSeeKit);
    const id = useId();
    const [title, setTitle] = useState(defaultTitle);
    const [hint, setHint] = useState(defaultHint);
    const [paper, setPaper] = useState<PaperSize>('letter');
    const [showUrl, setShowUrl] = useState(() => urlFits(url));
    const [withLogo, setWithLogo] = useState(true);
    const [printing, setPrinting] = useState(false);
    const logoUrl = kit.data?.logo_url || null;
    const poster = posterFrom(
        {
            title,
            hint,
            business: workspace.name,
            url,
            showUrl,
            paper,
            qrSrc,
            logoUrl: withLogo ? logoUrl : null,
            color: workspace.brand_kit?.color ?? null,
        },
        defaultTitle,
    );
    const qrAlt = t('capture.share.qrAlt', { name });

    const print = () => {
        setPrinting(true);
        printPoster(poster, { qrAlt })
            .then(onDone)
            .catch(() => toast.error(t('capture.poster.failed')))
            .finally(() => setPrinting(false));
    };

    return (
        <>
            <div className="igr:grid igr:gap-6 igr:md:grid-cols-[minmax(0,1fr)_260px]">
                <div className="igr:space-y-4">
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${id}-title`}>{t('capture.poster.titleLabel')}</Label>
                        <Input id={`${id}-title`} value={title} maxLength={TITLE_MAX} onChange={(e) => setTitle(e.target.value)} />
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${id}-hint`}>{t('capture.poster.hintLabel')}</Label>
                        <Input id={`${id}-hint`} value={hint} maxLength={HINT_MAX} onChange={(e) => setHint(e.target.value)} />
                    </div>
                    <div className="igr:space-y-1.5">
                        <p className="igr:text-support igr:font-medium">{t('capture.poster.paper')}</p>
                        <SegmentedControl
                            label={t('capture.poster.paper')}
                            value={paper}
                            onChange={setPaper}
                            options={PAPER_ORDER.map((p) => ({ value: p, label: t(`capture.poster.papers.${p}`) }))}
                        />
                    </div>
                    {urlFits(url) ? (
                        <Switch checked={showUrl} onCheckedChange={setShowUrl} label={t('capture.poster.showUrl')} description={t('capture.poster.showUrlHelp')} />
                    ) : (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('capture.poster.urlTooLong')}</p>
                    )}
                    {logoUrl ? <Switch checked={withLogo} onCheckedChange={setWithLogo} label={t('capture.poster.withLogo')} /> : null}
                    <p className="igr:text-caption igr:text-muted-foreground">{t('capture.poster.printHelp')}</p>
                </div>
                <PosterPreview poster={poster} qrAlt={qrAlt} label={t('capture.poster.preview')} />
            </div>
            <DialogFooter>
                <Button variant="ghost" onClick={onDone}>
                    {t('common.cancel')}
                </Button>
                <Button onClick={print} disabled={printing}>
                    <Printer aria-hidden />
                    {t('capture.poster.print')}
                </Button>
            </DialogFooter>
        </>
    );
}

/** La hoja a escala: las mismas proporciones que `posterCss`, en píxeles (240 de ancho, o `width`). */
export function PosterPreview({ poster, qrAlt, label, width = 240 }: { poster: Poster; qrAlt: string; label: string; width?: number }) {
    const paper = PAPERS[poster.paper];
    const k = width / paper.width;
    const big = (poster.paper === 'half' ? 15 : 22) * k;
    const accent = poster.color ?? '#0F172A';
    return (
        <figure aria-label={label} className="igr:mx-auto">
            <div
                data-testid="poster-preview"
                className="igr:flex igr:flex-col igr:items-center igr:justify-center igr:overflow-hidden igr:rounded-md igr:border igr:bg-white igr:text-center igr:text-slate-900 igr:shadow-sm"
                style={{
                    width,
                    height: paper.height * k,
                    padding: `${14 * k}px ${12 * k}px`,
                    gap: 7 * k,
                    borderTop: `${5 * k}px solid ${accent}`,
                }}
            >
                {poster.logoUrl ? <img src={poster.logoUrl} alt="" style={{ maxHeight: 18 * k, maxWidth: 60 * k }} className="igr:object-contain" /> : null}
                <p className="igr:font-bold igr:leading-tight igr:break-words" style={{ fontSize: big, maxWidth: '100%' }}>
                    {poster.title}
                </p>
                {poster.hint !== '' ? (
                    <p className="igr:text-slate-700" style={{ fontSize: big * 0.3, lineHeight: 1.35, maxWidth: '85%' }}>
                        {poster.hint}
                    </p>
                ) : null}
                <img src={poster.qrSrc} alt={qrAlt} style={{ width: poster.qrMm * k, height: poster.qrMm * k }} />
                {poster.url ? (
                    <p className="igr:font-semibold igr:text-slate-700" style={{ fontSize: Math.max(big * 0.24, 6) }}>
                        {poster.url}
                    </p>
                ) : null}
                {poster.business !== '' ? (
                    <p className="igr:font-semibold" style={{ fontSize: big * 0.3, color: accent }}>
                        {poster.business}
                    </p>
                ) : null}
            </div>
        </figure>
    );
}
