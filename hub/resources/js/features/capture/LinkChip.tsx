import { ExternalLink, Eye, Globe, Lock } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CopyButton } from '@/components/ui/copy-field';
import { cn } from '@/lib/cn';
import { displayUrl } from './model';

/**
 * El enlace público de la cabecera de un editor (0.61.0): la dirección como se ve en el navegador, con «Copiar» y
 * «Abrir» al lado. Sin publicar, la dirección se ve apagada con un candado, no se copia (llevaría a «no disponible») y
 * el botón abre la vista previa como la vería un visitante, si hay una. Es todo `span` y botones: cabe en la línea de
 * descripción de `PageHeader`, que es un párrafo. Lo usan las páginas de captura y el cotizador.
 */
export function LinkChip({ url, live, previewUrl, className }: { url: string; live: boolean; previewUrl?: string | null; className?: string }) {
    const { t } = useTranslation();
    const open = live ? url : previewUrl;
    const Icon = live ? Globe : Lock;
    return (
        <span
            className={cn(
                'igr:inline-flex igr:h-8 igr:max-w-full igr:items-center igr:gap-0.5 igr:rounded-lg igr:border igr:bg-card igr:py-0.5 igr:ps-2.5 igr:pe-0.5 igr:align-middle igr:shadow-xs',
                className,
            )}
        >
            <Icon className={cn('igr:size-3.5 igr:shrink-0', live ? 'igr:text-success-icon' : 'igr:text-muted-foreground')} aria-hidden />
            <span
                className={cn('igr:min-w-0 igr:truncate igr:px-1.5 igr:font-mono igr:text-caption', live ? 'igr:text-foreground' : 'igr:text-muted-foreground')}
                title={live ? url : t('capture.link.draft')}
            >
                {displayUrl(url)}
            </span>
            <span className="igr:sr-only">{live ? t('capture.link.live') : t('capture.link.draft')}</span>
            {live ? <CopyButton value={url} variant="ghost" size="icon" className="igr:size-7 igr:shrink-0" label={t('capture.link.copy')} /> : null}
            {open ? (
                <Button asChild variant="ghost" size="icon" className="igr:size-7 igr:shrink-0">
                    <a href={open} target="_blank" rel="noopener noreferrer" aria-label={live ? t('capture.link.open') : t('capture.link.preview')} title={live ? t('capture.link.open') : t('capture.link.preview')}>
                        {live ? <ExternalLink aria-hidden /> : <Eye aria-hidden />}
                    </a>
                </Button>
            ) : null}
        </span>
    );
}
