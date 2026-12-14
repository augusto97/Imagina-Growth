import { BellRing } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { AutoReplyCard } from './AutoReply';
import { QuickRepliesCard } from './QuickReplies';
import { RoutingCard, TeamsCard } from './Routing';
import { OrdersCard } from './OrderActions';
import { ServiceLevelCard } from './ServiceLevel';
import { useInboxSettings, usePushSubscribe } from './api';
import { base64UrlToBytes, sellsOnline } from './lib';
import { subscribePush } from './pwa';

/**
 * Ajustes de la bandeja: el reparto con reglas y equipos (0.39.0), bienvenida y ausencia sin IA, la atención medible
 * (0.47.0), los pedidos desde el chat (0.48.0), respuestas rápidas y notificaciones push.
 */
export function SettingsTab() {
    const { workspace } = useWorkspace();
    return (
        <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
            <RoutingCard />
            <TeamsCard />
            <AutoReplyCard />
            <ServiceLevelCard />
            {sellsOnline(workspace) ? <OrdersCard /> : null}
            <QuickRepliesCard />
            <PushCard />
        </div>
    );
}

function PushCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    const subscribe = usePushSubscribe(workspace.id);
    const key = settings.data?.push_public_key ?? null;
    const enable = async () => {
        if (!key) return;
        try {
            const sub = await subscribePush(base64UrlToBytes(key));
            if (!sub?.endpoint || !sub.keys?.p256dh || !sub.keys.auth) {
                toast.error(t('inbox.settings.pushDenied'));
                return;
            }
            subscribe.mutate(
                {
                    endpoint: sub.endpoint,
                    keys: { p256dh: sub.keys.p256dh, auth: sub.keys.auth },
                },
                { onSuccess: () => toast.success(t('inbox.settings.pushOn')) },
            );
        } catch {
            toast.error(t('inbox.settings.pushDenied'));
        }
    };
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('inbox.settings.push')}</CardTitle>
                <CardDescription>{key ? t('inbox.settings.pushHelp') : t('inbox.settings.pushUnavailable')}</CardDescription>
            </CardHeader>
            <CardContent>
                <Button size="sm" variant="outline" disabled={!key} onClick={() => void enable()}>
                    <BellRing aria-hidden />
                    {t('inbox.settings.pushEnable')}
                </Button>
            </CardContent>
        </Card>
    );
}
