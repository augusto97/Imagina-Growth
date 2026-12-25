import { ExternalLink, TriangleAlert } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { FieldError } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { CONSENT_API_PLUGIN } from '@/features/sites/PluginDownload';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatPercent } from '@/lib/format';
import { type CookieSite, useCookieBanners, useOwnBanner } from './api';

/**
 * Qué aviso de cookies tiene cada sitio, si se puede leer lo que responden y cuánto se mide (0.84.0, auditoría S20). Va debajo
 * del modo, que es lo que cambia estas frases. Sin sitios, o si no carga, no ocupa lugar. En una web con la línea de código (0.95.0)
 * también enciende nuestro aviso: con el plugin eso está en su WordPress.
 */
export function CookieSites({ canManage }: { canManage: boolean }) {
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
                    <Row key={site.id} site={site} days={data.days} canManage={canManage} />
                ))}
            </ul>
        </div>
    );
}

function Row({ site, days, canManage }: { site: CookieSite; days: number; canManage: boolean }) {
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
    const about =
        site.reads === 'none'
            ? t('consent.cookies.none')
            : site.reads === 'asks'
              ? t(site.banner !== null ? 'consent.cookies.asksPlatform' : 'consent.cookies.asksSite', { banner: site.banner })
              : `${t(`consent.cookies.${site.reads}`, { banner: site.banner })} ${t(`consent.cookies.${site.mode}`)}`;
    return (
        <li className="igr:py-2.5 igr:text-support">
            <p className="igr:truncate igr:font-medium">{site.host}</p>
            <p className="igr:text-muted-foreground">
                {about}
                {share}
                {site.old_plugin ? ` ${t('consent.cookies.oldPlugin')}` : ''}
            </p>
            {site.can_own ? <OwnBanner site={site} canManage={canManage} /> : null}
        </li>
    );
}

/** Con «Estricto» sale aunque esté apagado: sin un aviso, nadie podría aceptar. */
function OwnBanner({ site, canManage }: { site: CookieSite; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useOwnBanner(workspace.id);
    const always = site.reads === 'own' && !site.own;
    return (
        <>
            <Switch
                size="sm"
                className="igr:mt-2"
                checked={save.isPending ? save.variables.own : site.own || always}
                disabled={!canManage || always || save.isPending}
                onCheckedChange={(own) => save.mutate({ site: site.id, own })}
                label={
                    <>
                        {t('consent.cookies.show')} <span className="igr:sr-only">{t('consent.cookies.showIn', { host: site.host })}</span>
                    </>
                }
                description={t(always ? 'consent.cookies.showAlways' : 'consent.cookies.showHelp')}
            />
            <FieldError message={save.isError ? errorMessage(save.error, t) : undefined} />
        </>
    );
}
