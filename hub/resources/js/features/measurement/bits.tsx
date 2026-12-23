import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { BrandMark } from '@/components/ui/brand-mark';
import type { DeliveryStatus, DestinationMode, Platform } from './api';

export function PlatformName({ platform }: { platform: Platform }) {
    const { t } = useTranslation();
    return <>{t(`measurement.platform.${platform}`)}</>;
}

export function ModeBadge({ mode }: { mode: DestinationMode }) {
    const { t } = useTranslation();
    return <Badge variant={mode === 'full' ? 'default' : 'secondary'}>{t(`measurement.mode.${mode}.short`)}</Badge>;
}

export function DeliveryBadge({ status }: { status: DeliveryStatus }) {
    const { t } = useTranslation();
    const variant = status === 'delivered' ? 'success' : status === 'failed' ? 'destructive' : status === 'retrying' ? 'warning' : status === 'processing' ? 'secondary' : 'outline';
    return <Badge variant={variant}>{t(`measurement.status.${status}`)}</Badge>;
}

/** El logo de la plataforma, del tamaño que llevan las tarjetas y las tablas de anuncios. */
export function PlatformMark({ platform }: { platform: Platform }) {
    return <BrandMark brand={platform} className="igr:size-8" />;
}
