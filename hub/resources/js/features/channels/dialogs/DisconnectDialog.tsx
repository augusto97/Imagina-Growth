import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type ChannelAccount, useDisconnectChannel } from '../api';

interface Usage {
    flows: { id: string; name: string }[];
    campaigns: { id: string; name: string }[];
}

/** Cuántos nombres se listan antes de «y N más». */
const NAMES = 5;

/** Desconectar un canal, viendo antes qué automatizaciones y campañas dejan de enviar (0.78.0). */
export default function DisconnectDialog({ account, comesBack, onClose }: { account: Pick<ChannelAccount, 'id' | 'display_name'>; comesBack: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const disconnect = useDisconnectChannel(workspace.id);
    const usage = useQuery({
        queryKey: ['ws', workspace.id, 'channels', 'usage', account.id],
        queryFn: ({ signal }) => api.get<Usage>(`${wsPath(workspace.id)}/channels/${account.id}/usage`, signal),
        staleTime: 0,
    });
    const flows = usage.data?.flows ?? [];
    const campaigns = usage.data?.campaigns ?? [];

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('channels.disconnect.title', { name: account.display_name })}</DialogTitle>
                    <DialogDescription>
                        {t('channels.disconnect.description')}
                        {comesBack ? ` ${t('channels.disconnect.comesBack')}` : ''}
                    </DialogDescription>
                </DialogHeader>
                {usage.isPending ? <Skeleton className="igr:h-16 igr:rounded-lg" /> : null}
                {blockedByError(usage) ? <Callout tone="warning">{t('channels.disconnect.usageFailed')}</Callout> : null}
                {flows.length + campaigns.length > 0 ? (
                    <Callout tone="warning" title={t('channels.disconnect.stops')}>
                        <Names label={t('channels.disconnect.flows', { count: flows.length })} items={flows} />
                        <Names label={t('channels.disconnect.campaigns', { count: campaigns.length })} items={campaigns} />
                    </Callout>
                ) : null}
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        variant="destructive"
                        loading={disconnect.isPending}
                        disabled={usage.isPending}
                        onClick={() =>
                            disconnect.mutate(account.id, {
                                onSuccess: () => {
                                    toast.success(t('channels.toast.disconnected'));
                                    onClose();
                                },
                                onError: (e) => toast.error(t('channels.toast.failed'), isApiError(e) ? e.message : undefined),
                            })
                        }
                    >
                        {t('channels.disconnect.confirm')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Names({ label, items }: { label: string; items: { id: string; name: string }[] }) {
    const { t } = useTranslation();
    if (items.length === 0) return null;
    return (
        <div className="igr:mt-1">
            <p>{label}</p>
            <ul className="igr:list-disc igr:pl-5">
                {items.slice(0, NAMES).map((i) => (
                    <li key={i.id} className="igr:break-words igr:text-foreground">
                        {i.name}
                    </li>
                ))}
                {items.length > NAMES ? <li>{t('channels.disconnect.more', { count: items.length - NAMES })}</li> : null}
            </ul>
        </div>
    );
}
