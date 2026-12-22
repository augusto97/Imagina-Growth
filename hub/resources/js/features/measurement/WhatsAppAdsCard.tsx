import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StatusDot } from '@/components/ui/badge';
import { Card, CardContent } from '@/components/ui/card';
import { Switch } from '@/components/ui/switch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useSaveWhatsAppAds, useWhatsAppAds } from './api';
import { PlatformMark } from './bits';
import { whatsAppAdsState, type WhatsAppAdsState } from './logic';

const TONE: Record<WhatsAppAdsState, 'success' | 'warning' | 'destructive' | 'muted' | 'info'> = {
    off: 'muted',
    permission: 'warning',
    error: 'destructive',
    unknown: 'muted',
    sending: 'success',
    waiting: 'info',
};

/**
 * Los avisos a Meta de los chats que llegan de anuncios de WhatsApp, como un destino más (0.75.0): el último envío, el
 * error si lo hay y su interruptor. Sin un número oficial conectado no aparece: esos anuncios no existen para el negocio.
 */
export function WhatsAppAdsCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const ads = useWhatsAppAds(workspace.id);
    const save = useSaveWhatsAppAds(workspace.id);
    if (!ads.data?.available) {
        return null;
    }
    const d = ads.data;
    const state = whatsAppAdsState(d);
    const event = d.last_event !== null ? t(`measurement.whatsappAds.events.${d.last_event}`, { defaultValue: d.last_event }) : '';

    return (
        <Card>
            <CardContent className="igr:space-y-4 igr:pt-5">
                <div className="igr:flex igr:items-start igr:gap-3">
                    <PlatformMark platform="meta" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <h3 className="igr:text-[15px] igr:font-semibold">{t('measurement.whatsappAds.title')}</h3>
                        <p className="igr:mt-1 igr:flex igr:items-start igr:gap-1.5 igr:text-support">
                            <span className="igr:mt-1.5 igr:inline-flex igr:shrink-0">
                                <StatusDot tone={TONE[state]} />
                            </span>
                            <span className="igr:min-w-0">
                                <span className="igr:font-medium">{t(`measurement.whatsappAds.state.${state}.title`)}</span>{' '}
                                <span className="igr:text-muted-foreground">
                                    {state === 'error'
                                        ? d.last_error
                                        : t(`measurement.whatsappAds.state.${state}.body`, {
                                              when: d.last_delivered_at !== null ? formatRelative(d.last_delivered_at, workspace.locale) : '',
                                              event,
                                          })}
                                </span>
                                {state === 'permission' && canManage ? (
                                    <>
                                        {' '}
                                        <Link className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline" to={`/w/${workspace.id}/conexiones?tarjeta=whatsapp`}>
                                            {t('measurement.whatsappAds.reconnect')}
                                        </Link>
                                    </>
                                ) : null}
                            </span>
                        </p>
                    </div>
                    <Switch
                        checked={d.enabled}
                        disabled={!canManage || save.isPending}
                        aria-label={t('measurement.whatsappAds.switch')}
                        onCheckedChange={(enabled) =>
                            save.mutate(enabled, {
                                onSuccess: () => toast.success(t(enabled ? 'measurement.whatsappAds.turnedOn' : 'measurement.whatsappAds.turnedOff')),
                                onError: (error) => toast.error(isApiError(error) ? error.message : t('errors.generic')),
                            })
                        }
                    />
                </div>
                <div className="igr:space-y-1 igr:text-support igr:text-muted-foreground">
                    <p>{t('measurement.whatsappAds.help')}</p>
                    <p>{t('measurement.whatsappAds.once')}</p>
                </div>
            </CardContent>
        </Card>
    );
}
