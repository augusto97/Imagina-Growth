import { Mail, MessageCircle, Smartphone, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import type { CampaignChannel, CampaignProgress, CampaignStatus } from './types';

export const CHANNEL_ICON: Record<CampaignChannel, LucideIcon> = { email: Mail, whatsapp: MessageCircle, sms: Smartphone };

const STATUS_VARIANT: Record<CampaignStatus, NonNullable<BadgeProps['variant']>> = {
    draft: 'outline',
    scheduled: 'default',
    preparing: 'warning',
    sending: 'warning',
    sent: 'success',
    paused: 'secondary',
    cancelled: 'outline',
    awaiting_meta: 'warning',
};

export function statusVariant(status: CampaignStatus): NonNullable<BadgeProps['variant']> {
    return STATUS_VARIANT[status];
}

/** Ya está aprobada y con su lista, pero todavía no es hora de enviar (de noche, un domingo o un festivo; 0.84.0). */
export function isWaiting(status: CampaignStatus, progress: Pick<CampaignProgress, 'sent' | 'next_at'> | null | undefined): boolean {
    return status === 'sending' && !!progress && progress.sent === 0 && progress.next_at !== null;
}

/** Estado con texto, nunca solo color. Con el avance, una que todavía no sale dice «Por salir», no «Enviando». */
export function StatusBadge({ status, progress }: { status: CampaignStatus; progress?: CampaignProgress | null }) {
    const { t } = useTranslation();
    const waiting = isWaiting(status, progress);
    return <Badge variant={statusVariant(waiting ? 'scheduled' : status)}>{t(waiting ? 'campaigns.status.waiting' : `campaigns.status.${status}`)}</Badge>;
}

export function ChannelLabel({ channel }: { channel: CampaignChannel }) {
    const { t } = useTranslation();
    const Icon = CHANNEL_ICON[channel];
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
            <Icon className="igr:size-3.5" aria-hidden="true" />
            {t(`campaigns.channel.${channel}`)}
        </span>
    );
}
