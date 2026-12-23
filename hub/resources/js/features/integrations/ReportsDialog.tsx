import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { type IntegrationsOverview, useConnectPreset } from './api';
import { reportsMapping, reportsUrl } from './ecosystem';
import { SecretReveal } from './SecretReveal';

/**
 * Las cifras de Growth en Imagina Reports (0.80.0): los pasos con su fuente «Endpoint», con la dirección, la clave y las
 * cifras listas para copiar. Es lo que Reports ya sabe leer; no necesita nada nuevo de su lado.
 */
export function ReportsDialog({ ws, overview, onClose }: { ws: string; overview: IntegrationsOverview; onClose: () => void }) {
    const { t } = useTranslation();
    const connect = useConnectPreset(ws);
    const mapping = reportsMapping((key) => t(`integrations.reports.metric.${key}`), (name) => t('integrations.reports.perDay', { name }));
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('integrations.reports.title')}</DialogTitle>
                    <DialogDescription>{t('integrations.reports.intro')}</DialogDescription>
                </DialogHeader>
                <ol className="igr:list-decimal igr:space-y-4 igr:pl-5 igr:text-support">
                    <li className="igr:space-y-2">
                        <p>{t('integrations.reports.step1')}</p>
                        <CopyField label={t('integrations.reports.url')} value={reportsUrl(overview.base_url)} mono />
                    </li>
                    <li className="igr:space-y-2">
                        <p>{t('integrations.reports.step2')}</p>
                        {connect.data ? (
                            <SecretReveal label={t('integrations.reports.token')} value={connect.data.token} />
                        ) : (
                            <Button size="sm" variant="outline" loading={connect.isPending} onClick={() => connect.mutate({ preset: 'reports', webhook_url: null })}>
                                {t('integrations.reports.createToken')}
                            </Button>
                        )}
                        <FieldError message={connect.error ? errorMessage(connect.error, t) : undefined} />
                    </li>
                    <li className="igr:space-y-2">
                        <p>{t('integrations.reports.step3')}</p>
                        <CopyField label={t('integrations.reports.metrics')} value={mapping} mono />
                    </li>
                </ol>
                <p className="igr:mt-2 igr:rounded-md igr:bg-warning-soft igr:px-2.5 igr:py-2 igr:text-caption igr:text-foreground">{t('integrations.reports.oneSource')}</p>
                <DialogFooter>
                    <Button onClick={onClose}>{t('integrations.done')}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
