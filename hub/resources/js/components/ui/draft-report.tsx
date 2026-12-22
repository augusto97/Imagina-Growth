import { useTranslation } from 'react-i18next';
import { Badge } from './badge';
import { ConfirmDialog } from './confirm-dialog';
import { spendDay } from './spend-note';

/*
 * Reporte mensual de un mes sin terminar (0.76.0): es un borrador con datos hasta un día. Lo dice donde salga (panel de
 * la agencia e Informes) y mandarlo pide confirmar, para que nadie le envíe a un cliente un reporte a medias sin querer.
 */

export function DraftReportBadge({ until, locale }: { until: string; locale: string }) {
    const { t } = useTranslation();
    return <Badge variant="warning">{t('ui.draftReport.badge', { date: spendDay(until, locale) })}</Badge>;
}

export function SendDraftDialog({ month, loading, onCancel, onConfirm }: { month: string; loading: boolean; onCancel: () => void; onConfirm: () => void }) {
    const { t } = useTranslation();
    return (
        <ConfirmDialog
            open
            onOpenChange={(open) => (open ? undefined : onCancel())}
            title={t('ui.draftReport.title', { month })}
            description={t('ui.draftReport.body')}
            confirmLabel={t('ui.draftReport.confirm')}
            loading={loading}
            onConfirm={onConfirm}
        />
    );
}
