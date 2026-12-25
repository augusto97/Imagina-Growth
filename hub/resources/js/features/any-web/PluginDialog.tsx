import { useTranslation } from 'react-i18next';
import type { SiteDetail } from '@/api/types';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ConnectCodePanel } from '@/features/connect/ConnectCodePanel';
import { useWorkspace } from '@/hooks/useWorkspace';
import { WatchPlugin } from './WatchPlugin';

/** De la línea de código al plugin de WordPress (0.95.0): es la misma web, con su historial, y desde ahí puede todo. */
export function PluginDialog({ site, open, onOpenChange }: { site: SiteDetail; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('anyWeb.plugin.switch')}</DialogTitle>
                    <DialogDescription>{t('anyWeb.plugin.switchBody')}</DialogDescription>
                </DialogHeader>
                <ConnectCodePanel workspaceId={workspace.id} waiting store={site.platform === 'woocommerce'} siteUrl={site.url} />
                <WatchPlugin workspaceId={workspace.id} onConnected={() => onOpenChange(false)} />
            </DialogContent>
        </Dialog>
    );
}
