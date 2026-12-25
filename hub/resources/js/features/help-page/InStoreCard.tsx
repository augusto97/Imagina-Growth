import { ExternalLink } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { sellsOnline } from '@/features/inbox/lib';
import { pluginUrl } from '@/features/sites/SiteHealth';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { HelpPage } from './types';

/**
 * Cómo ponerla en la web (0.91.0): el bloque, el widget de Elementor o el código, y dónde se prende el botón de los pedidos. En una web sin nuestro plugin
 * (0.95.0), un enlace en su menú.
 */
export function InStoreCard({ page }: { page: HelpPage }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { site } = page;
    if (site === null) return null;
    if (site.plugin_site === false) {
        return (
            <Card className="igr:min-w-0">
                <CardHeading as="h3" title={t('helpPage.store.title')} description={t('helpPage.store.linkHelp')} />
                <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    <CopyField label={t('helpPage.store.link')} value={page.url} hint={page.settings.on ? undefined : t('helpPage.store.linkWait')} />
                </div>
            </Card>
        );
    }
    const plugin = (
        <Button variant="outline" size="sm" asChild>
            <a href={`${pluginUrl(site)}&tab=onsite`} target="_blank" rel="noopener noreferrer">
                {t('helpPage.store.plugin')}
                <ExternalLink aria-hidden />
            </a>
        </Button>
    );
    return (
        <Card className="igr:min-w-0">
            <CardHeading as="h3" title={t('helpPage.store.title')} description={t('helpPage.store.help')} action={plugin} />
            <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:text-support igr:text-muted-foreground igr:sm:px-5 igr:sm:pb-5">
                {site.ready ? (
                    <>
                        <p>{t('helpPage.store.block')}</p>
                        <CopyField mono label={t('helpPage.store.code')} value="[igr_ayuda]" hint={t(page.settings.on ? 'helpPage.store.cache' : 'helpPage.store.wait')} />
                        {sellsOnline(workspace) ? <p>{t('helpPage.store.orders')}</p> : null}
                    </>
                ) : (
                    <p>
                        {t('helpPage.store.update', { version: site.needs })} {site.plugin ? t('helpPage.store.updateNow', { current: site.plugin }) : null}
                    </p>
                )}
            </div>
        </Card>
    );
}
