import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import type { DataRequest } from './api';

/** Cómo va una solicitud: pendiente, borrándose (0.84.0: falta la actividad del sitio) o atendida. */
export function RequestStatus({ status }: { status: DataRequest['status'] }) {
    const { t } = useTranslation();
    if (status === 'completed') {
        return <Badge variant="success">{t('privacy.status.completed')}</Badge>;
    }
    return status === 'erasing' ? <Badge variant="info">{t('privacy.status.erasing')}</Badge> : <Badge variant="warning">{t('privacy.status.pending')}</Badge>;
}

/** Qué decir al borrar a alguien: que ya terminó, o que falta algo que termina solo. */
export function erasedMessage(request: Pick<DataRequest, 'status'>, t: TFunction): string {
    return request.status === 'erasing' ? t('privacy.requests.erasingToast') : t('privacy.requests.deletedToast');
}
