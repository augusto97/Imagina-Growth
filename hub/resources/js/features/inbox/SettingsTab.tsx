import { BellRing, Check } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { useWorkspace } from '@/hooks/useWorkspace';
import { AutoReplyCard } from './AutoReply';
import { ChatPrivacyCard } from './Blocking';
import { QuestionSetsCard } from './QuestionSets';
import { QuickRepliesCard } from './QuickReplies';
import { RoutingCard, TeamsCard } from './Routing';
import { OrdersCard } from './OrderActions';
import { ServiceLevelCard } from './ServiceLevel';
import { sellsOnline } from './lib';
import { usePush } from './usePush';

/**
 * Ajustes de la bandeja: el reparto con reglas y equipos (0.39.0), bienvenida y ausencia sin IA, la atención medible
 * (0.47.0), los pedidos desde el chat (0.48.0), respuestas rápidas, las preguntas para pedir datos (0.79.0),
 * «Visto» y las personas bloqueadas (0.80.0) y notificaciones push.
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
            <QuestionSetsCard />
            <ChatPrivacyCard />
            <PushCard />
        </div>
    );
}

function PushCard() {
    const { t } = useTranslation();
    const push = usePush();
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('inbox.settings.push')}</CardTitle>
                <CardDescription>{push.available ? t('inbox.settings.pushHelp') : t('inbox.settings.pushUnavailable')}</CardDescription>
            </CardHeader>
            <CardContent>
                {push.active ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-support igr:font-medium igr:text-success">
                            <Check className="igr:size-3.5" aria-hidden />
                            {t('inbox.prefs.pushActive')}
                        </span>
                        <Button size="sm" variant="outline" loading={push.pending} onClick={push.disable}>
                            {t('inbox.settings.pushDisable')}
                        </Button>
                    </div>
                ) : (
                    <Button size="sm" variant="outline" disabled={!push.available} loading={push.pending} onClick={() => void push.enable()}>
                        <BellRing aria-hidden />
                        {t('inbox.settings.pushEnable')}
                    </Button>
                )}
            </CardContent>
        </Card>
    );
}
