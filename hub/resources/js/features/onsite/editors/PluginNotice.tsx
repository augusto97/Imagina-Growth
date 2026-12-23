import { useTranslation } from 'react-i18next';
import { Callout, type CalloutTone } from '@/components/ui/callout';
import { InlineFold } from '@/components/ui/fold';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';

interface Site {
    id: string;
    name: string;
    plugin_version: string | null;
}

/**
 * Aviso de plugin anterior en el editor (0.59.0): el título, los sitios en una línea y, si hay, «Qué cambia» plegado.
 * Antes era un párrafo largo y una lista en cada editor; ahora ocupa dos líneas con la descarga a la derecha.
 */
export function PluginNotice({
    tone = 'info',
    title,
    lead,
    detail,
    sites,
    className,
}: {
    tone?: CalloutTone;
    title: string;
    /** Lo que pasa en esos sitios, antes de sus nombres (cuando no puede ir plegado). */
    lead?: string;
    /** Qué cambia con el plugin nuevo: plegado detrás de «Qué cambia». */
    detail?: string;
    sites: Site[];
    className?: string;
}) {
    const { t } = useTranslation();
    const names = sites
        .map((s) => (s.plugin_version ? t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version }) : t('onsite.webChat.outdated.siteUnknown', { name: s.name })))
        .join(' · ');
    return (
        <Callout tone={tone} className={className} title={title} action={<PluginDownloadButton size="sm" />}>
            {detail ? (
                <InlineFold
                    label={
                        <span>
                            {names} · <span className="igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline">{t('onsite.pluginNotice.what')}</span>
                        </span>
                    }
                >
                    <p className="igr:mt-1">{detail}</p>
                </InlineFold>
            ) : (
                <p>{lead ? `${lead} ${names}` : names}</p>
            )}
        </Callout>
    );
}
