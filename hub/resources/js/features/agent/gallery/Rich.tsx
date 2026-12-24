import { ExternalLink } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { GalleryApp } from './types';

/** Un texto de la lista con los nombres de los botones en negrita (van entre `**`). */
export function Rich({ text }: { text: string }) {
    return text.split('**').map((part, i) =>
        i % 2 === 1 ? (
            <strong key={i} className="igr:font-semibold igr:text-foreground">
                {part}
            </strong>
        ) : (
            part
        ),
    );
}

/** Los pasos en la otra app, numerados y con el botón que lleva a la página de cada uno. */
export function Steps({ steps, app }: { steps: GalleryApp['steps']; app: string }) {
    const { t } = useTranslation();
    return (
        <ol className="igr:space-y-3">
            {steps.map((s, i) => (
                <li key={i} className="igr:flex igr:gap-3">
                    <span className="igr:mt-px igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-muted igr:text-caption igr:font-semibold igr:text-muted-foreground igr:tabular-nums" aria-hidden>
                        {i + 1}
                    </span>
                    <div className="igr:min-w-0 igr:flex-1 igr:space-y-2">
                        <p className="igr:text-support igr:break-words igr:text-muted-foreground">
                            <Rich text={s.text} />
                        </p>
                        {s.url !== null ? (
                            <Button asChild size="sm" variant="outline">
                                <a href={s.url} target="_blank" rel="noopener noreferrer">
                                    <ExternalLink aria-hidden />
                                    {t('actionGallery.connect.open', { app })}{' '}
                                    <span className="igr:sr-only">{t('guides.ui.opensNewTab')}</span>
                                </a>
                            </Button>
                        ) : null}
                    </div>
                </li>
            ))}
        </ol>
    );
}
