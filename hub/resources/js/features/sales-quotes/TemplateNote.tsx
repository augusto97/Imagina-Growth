import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { InlineFold } from '@/components/ui/fold';
import { errorMessage } from '@/features/contacts/errors';
import { WaProposalPreview } from '@/features/templates/WaStatus';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useRequestQuoteTemplate } from './api';
import type { TemplateStatus } from './types';

/** La de la biblioteca (`QuoteTemplate::KEY` del hub). */
const TEMPLATE = 'wa_quote_ready';

/**
 * Cómo va «Tu cotización está lista», la plantilla con la que sale por WhatsApp cuando el chat está cerrado (0.92.0), con el botón para lo que
 * falte. Pedirle a Meta que la apruebe lo decide una persona, que antes puede leerla.
 */
export function TemplateNote({ template }: { template: TemplateStatus }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canAsk = useCan('manageServices');
    const ask = useRequestQuoteTemplate(workspace.id);
    const asks = template.status === 'missing' || template.status === 'other_number';
    const request = () =>
        ask.mutate(undefined, {
            onSuccess: (state) => toast.success(t(state.template.status === 'approved' ? 'salesQuotes.waTemplate.ready' : 'salesQuotes.waTemplate.asked')),
        });
    return (
        <div className="igr:space-y-2 igr:text-support">
            <p>{t(`salesQuotes.waTemplate.${template.status}`, { number: template.number ?? '', name: template.template?.name ?? '', reason: template.reason ?? '' })}</p>
            {template.advice ? <p className="igr:text-muted-foreground">{template.advice}</p> : null}
            {ask.isError ? (
                <p role="alert" className="igr:text-destructive">
                    {errorMessage(ask.error, t)}
                </p>
            ) : null}
            {template.status === 'missing' ? (
                <InlineFold label={<span className="igr:font-medium igr:text-muted-foreground igr:hover:text-foreground">{t('salesQuotes.waTemplate.see')}</span>}>
                    <div className="igr:mt-2">
                        <WaProposalPreview libraryKey={TEMPLATE} help={t('salesQuotes.waTemplate.sample')} />
                    </div>
                </InlineFold>
            ) : null}
            {asks ? (
                canAsk ? (
                    <Button type="button" size="sm" variant="outline" loading={ask.isPending} onClick={request}>
                        {t(template.status === 'missing' ? 'salesQuotes.waTemplate.ask' : 'salesQuotes.waTemplate.askAgain')}
                    </Button>
                ) : (
                    <p className="igr:text-muted-foreground">{t('salesQuotes.waTemplate.askAdmin')}</p>
                )
            ) : template.status === 'none' ? (
                <Button size="sm" variant="outline" asChild>
                    <Link to={`/w/${workspace.id}/conexiones?tarjeta=whatsapp`}>{t('salesQuotes.waTemplate.connect')}</Link>
                </Button>
            ) : template.template !== null && !['approved', 'unofficial', 'pending'].includes(template.status) ? (
                <Button size="sm" variant="outline" asChild>
                    <Link to={`/w/${workspace.id}/plantillas/${template.template.id}`}>{t(template.status === 'rejected' ? 'salesQuotes.waTemplate.fix' : 'salesQuotes.waTemplate.open')}</Link>
                </Button>
            ) : null}
        </div>
    );
}
