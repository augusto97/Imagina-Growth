import { BellRing, Check, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { ErrorState } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { websCan } from '@/lib/webs';
import { useInboxSettings } from './api';
import { AutoReplyCard } from './AutoReply';
import { ChatPrivacyCard } from './Blocking';
import { QuestionSetsCard } from './QuestionSets';
import { QuickRepliesCard } from './QuickReplies';
import { RoutingCard, TeamsCard } from './Routing';
import { OrdersCard } from './OrderActions';
import { IncidentsSettings } from './incidents/IncidentsSettings';
import { MailSendersCard } from './mail/MailSendersCard';
import { OutcomesCard } from './outcomes/OutcomesCard';
import { ServiceLevelCard } from './ServiceLevel';
import { sellsOnline } from './lib';
import { usePush } from './usePush';

/**
 * Ajustes de la bandeja: el reparto con reglas y equipos (0.39.0), bienvenida y ausencia sin IA, la atención medible
 * (0.47.0), los pedidos desde el chat (0.48.0), respuestas rápidas, las preguntas para pedir datos (0.79.0),
 * «Visto» y las personas bloqueadas (0.80.0), cómo terminan los chats al cerrarlos (0.88.0), los casos (0.91.0), el aviso cuando muchos escriben
 * por lo mismo (0.93.0), las direcciones de correo que se recuerdan (0.96.0) y notificaciones push.
 */
export function SettingsTab() {
    const { workspace } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    // Tres tarjetas salen de la misma respuesta: si no llegó, se dice una vez (0.84.0).
    if (blockedByError(settings)) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    return (
        <div className="igr:space-y-4">
            <StaleLine query={settings} />
            {/* Dos columnas sueltas (0.84.0): en filas, la tarjeta corta quedaba con un hueco del alto de su vecina. */}
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-2">
                <RoutingCard />
                <div className="igr:min-w-0 igr:space-y-4">
                    <TeamsCard />
                    <AutoReplyCard />
                    <ServiceLevelCard />
                    <IncidentsSettings />
                    <OutcomesCard />
                    <CasesCard />
                    <PushCard />
                </div>
                <div className="igr:min-w-0 igr:space-y-4">
                    <QuickRepliesCard />
                    <QuestionSetsCard />
                    {sellsOnline(workspace) && websCan(workspace, 'orders') ? <OrdersCard /> : null}
                    <ChatPrivacyCard />
                    <MailSendersCard />
                </div>
            </div>
        </div>
    );
}

/** Los casos tienen su propia pantalla de ajustes: aquí se encuentra antes de que «Casos» salga en el menú, que es con el primero (0.91.0). */
function CasesCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('inbox.settings.cases')}
                description={t('inbox.settings.casesHelp')}
                action={
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/casos/ajustes`}>
                            {t('inbox.settings.casesOpen')}
                            <ChevronRight aria-hidden />
                        </Link>
                    </Button>
                }
            />
        </Card>
    );
}

function PushCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const push = usePush();
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('inbox.settings.push')}
                description={
                    <>
                        {t(push.block === null ? 'inbox.settings.pushHelp' : `inbox.settings.pushBlock.${push.block}`)}{' '}
                        <Link to={`/w/${workspace.id}/celular`} className="igr:font-medium igr:text-primary igr:hover:underline">
                            {t('nav.phoneLink')}
                        </Link>
                    </>
                }
                action={
                    push.block !== null ? null : push.active ? (
                        <Button size="sm" variant="ghost" loading={push.pending} onClick={push.disable}>
                            {t('inbox.settings.pushDisable')}
                        </Button>
                    ) : (
                        <Button size="sm" variant="outline" disabled={!push.available} loading={push.pending} onClick={push.enable}>
                            <BellRing aria-hidden />
                            {t('inbox.settings.pushEnable')}
                        </Button>
                    )
                }
                help={
                    push.block === null && push.active ? (
                        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:whitespace-nowrap igr:text-success">
                            <Check className="igr:size-3.5" aria-hidden />
                            {t('inbox.prefs.pushActive')}
                        </span>
                    ) : null
                }
            />
        </Card>
    );
}
