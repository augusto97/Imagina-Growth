import { ExternalLink, Megaphone } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { safeHref } from './bubble';
import type { ChatAd } from './types';

/**
 * El anuncio desde el que escribió (0.80.0), arriba del chat: quien atiende sabe de qué le hablan sin preguntarlo. La imagen es de
 * Meta y caduca: si ya no está, queda el ícono.
 */
export function ChatAdCard({ ad }: { ad: ChatAd }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [broken, setBroken] = useState(false);
    const href = safeHref(ad.url);
    return (
        <div className="igr:flex igr:items-center igr:gap-2.5 igr:border-b igr:bg-muted/30 igr:px-3 igr:py-1 igr:md:px-4 igr:md:py-2" role="group" aria-label={t('inbox.ad.label')}>
            {ad.image && !broken ? (
                <img src={ad.image} alt="" loading="lazy" referrerPolicy="no-referrer" onError={() => setBroken(true)} className="igr:size-10 igr:shrink-0 igr:rounded-md igr:bg-card igr:object-cover" />
            ) : (
                <span className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:bg-muted igr:text-muted-foreground" aria-hidden>
                    <Megaphone className="igr:size-4" />
                </span>
            )}
            <div className="igr:min-w-0 igr:flex-1 igr:text-caption">
                <p className="igr:text-muted-foreground">{t(ad.video ? 'inbox.ad.fromVideo' : 'inbox.ad.from', { date: formatDate(ad.at, workspace.locale, workspace.timezone) })}</p>
                {ad.title ? <p className="igr:truncate igr:text-support igr:font-medium">{ad.title}</p> : null}
                {ad.body ? <p className="igr:truncate igr:text-muted-foreground igr:max-md:hidden" title={ad.body}>{ad.body}</p> : null}
            </div>
            {href ? (
                <a
                    href={href}
                    target="_blank"
                    rel="noopener noreferrer nofollow"
                    className="igr:inline-flex igr:min-h-8 igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:text-caption igr:font-medium igr:text-primary igr:pointer-coarse:min-h-10 igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    {t('inbox.ad.open')}
                    <ExternalLink className="igr:size-3" aria-hidden />
                </a>
            ) : null}
        </div>
    );
}
