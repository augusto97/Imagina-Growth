import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import type { CampaignDetail } from './types';

/** Lo que ya salió cayó mal (0.93.0, `Pace\FirstBatch`): lo decide una persona, no hay nada que conectar. */
const FIRST_BATCH = 'first_batch';

/** Dónde se arregla lo que detiene la campaña. */
function fixPath(campaign: Pick<CampaignDetail, 'channel'>, reason: string): { path: string; label: 'goTemplates' | 'goBilling' | 'goChannel' } {
    if (reason === 'template') return { path: 'canales/plantillas-whatsapp', label: 'goTemplates' };
    if (reason === 'billing_suspended') return { path: 'facturacion', label: 'goBilling' };
    return { path: `conexiones?tarjeta=${campaign.channel}`, label: 'goChannel' };
}

/**
 * La campaña está en pausa porque el canal, la plantilla o el plan no la dejan salir (0.77.0): qué pasó, quién la reanuda y dónde
 * se arregla. Los que faltan siguen pendientes y nadie la recibe dos veces.
 */
export function CampaignHoldNotice({ campaign, workspaceId }: { campaign: CampaignDetail; workspaceId: string }) {
    const { t } = useTranslation();
    const hold = campaign.hold;
    if (campaign.status !== 'paused' || !hold) return null;
    if (hold.reason === FIRST_BATCH) {
        return (
            <Callout tone="warning" title={t('campaignPace.hold.title')}>
                {`${hold.message} ${t('campaignPace.hold.help')}`}
            </Callout>
        );
    }
    const fix = fixPath(campaign, hold.reason);
    return (
        <Callout
            tone="warning"
            title={t(hold.ready ? 'campaigns.hold.readyTitle' : 'campaigns.hold.title')}
            action={
                hold.ready ? undefined : (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspaceId}/${fix.path}`}>{t(`campaigns.hold.${fix.label}`)}</Link>
                    </Button>
                )
            }
        >
            {hold.ready ? t('campaigns.hold.ready') : `${hold.message} ${t(hold.auto ? 'campaigns.hold.auto' : 'campaigns.hold.manual')}`}
        </Callout>
    );
}
