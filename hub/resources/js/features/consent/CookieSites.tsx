import { ExternalLink, TriangleAlert } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { CONSENT_API_PLUGIN } from '@/features/sites/PluginDownload';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatPercent } from '@/lib/format';
import { type CookieSite, useCookieBanners } from './api';

/**
 * Qué aviso de cookies tiene cada sitio, si se puede leer lo que responden y cuánto se mide (0.84.0, auditoría S20). Va debajo
 * del modo, que es lo que cambia estas frases. Sin sitios, o si no carga, no ocupa lugar.
 */
export function CookieSites() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const { data } = useCookieBanners(workspace.id);
    if (!data || data.sites.length === 0) {
        return null;
    }
    return (
        <div className="igr:border-t igr:pt-3">
            <h4 id={id} className="igr:text-support igr:font-medium">
                {t('consent.cookies.title')}
            </h4>
            <ul aria-labelledby={id} className="igr:mt-1 igr:divide-y">
                {data.sites.map((site) => (
                    <Row key={site.id} site={site} days={data.days} />
                ))}
            </ul>
        </div>
    );
}

function Row({ site, days }: { site: CookieSite; days: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (site.reads === 'no') {
        return (
            <li className="igr:flex igr:gap-2.5 igr:py-2.5 igr:text-support">
                <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                <div className="igr:min-w-0">
                    <p className="igr:truncate igr:font-medium">{site.host}</p>
                    <p>{t('consent.cookies.unreadable', { banner: site.banner })}</p>
                    <p className="igr:text-muted-foreground">
                        {t('consent.cookies.unreadableHelp')}{' '}
                        <a href={CONSENT_API_PLUGIN} target="_blank" rel="noopener noreferrer" className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:hover:underline">
                            {t('consent.cookies.seePlugin')}
                            <ExternalLink className="igr:size-3" aria-hidden />
                        </a>
                    </p>
                </div>
            </li>
        );
    }
    const share = site.reads !== 'none' && site.measured !== null ? ` ${t('consent.cookies.share', { days, pct: formatPercent(site.measured, workspace.locale) })}` : '';
    return (
        <li className="igr:py-2.5 igr:text-support">
            <p className="igr:truncate igr:font-medium">{site.host}</p>
            <p className="igr:text-muted-foreground">
                {site.reads === 'none' ? t('consent.cookies.none') : `${t(`consent.cookies.${site.reads}`, { banner: site.banner })} ${t(`consent.cookies.${site.mode}`)}`}
                {share}
                {site.old_plugin ? ` ${t('consent.cookies.oldPlugin')}` : ''}
            </p>
        </li>
    );
}
