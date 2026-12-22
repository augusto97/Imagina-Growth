import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { QuoteCaptureSettings, QuoteCopyChannels } from './types';

/**
 * La copia que recibe la persona con su precio y su enlace (0.78.0): por dónde le llega con lo que hay conectado, y con
 * WhatsApp oficial, la plantilla aprobada con la que sale (Meta no deja escribir primero sin una).
 */
export function QuoteCopy({ id, copy, capture, disabled = false, onTemplate }: { id: string; copy: QuoteCopyChannels; capture: QuoteCaptureSettings; disabled?: boolean; onTemplate: (id: string | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const asksPhone = capture.fields.includes('phone');
    const template = capture.whatsapp_template ?? null;
    const whatsapp = asksPhone && (copy.whatsapp === 'text' || (copy.whatsapp === 'template' && template !== null));
    const email = copy.email && capture.fields.includes('email');
    const way = whatsapp ? (email ? 'both' : 'whatsapp') : email ? 'email' : 'none';
    // Una plantilla que dejó de estar aprobada se sigue viendo para poder cambiarla.
    const missing = template !== null && !copy.templates.some((x) => x.id === template);

    return (
        <div className="igr:space-y-2 igr:rounded-lg igr:bg-muted/40 igr:px-3 igr:py-2.5 igr:text-support">
            <p className="igr:font-medium">{t('quotes.copy.title')}</p>
            <p className={way === 'none' ? 'igr:text-warning' : 'igr:text-muted-foreground'}>
                {t(`quotes.copy.way.${way}`)}{' '}
                {way === 'none' && copy.whatsapp === 'none' ? (
                    <Link to={`/w/${workspace.id}/conexiones`} className="igr:font-medium igr:underline">
                        {t('quotes.copy.connect')}
                    </Link>
                ) : null}
            </p>
            {copy.whatsapp === 'template' && asksPhone ? (
                <div>
                    <Label htmlFor={id}>{t('quotes.copy.template')}</Label>
                    <Select id={id} className="igr:mt-1" value={template ?? ''} disabled={disabled} onChange={(e) => onTemplate(e.target.value || null)}>
                        <option value="">{t('quotes.copy.noTemplate')}</option>
                        {missing ? <option value={template}>{t('quotes.copy.missingTemplate')}</option> : null}
                        {copy.templates.map((x) => (
                            <option key={x.id} value={x.id}>
                                {x.name}
                            </option>
                        ))}
                    </Select>
                    <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('quotes.copy.templateHelp', { open: '{{ ', close: ' }}' })}</p>
                </div>
            ) : null}
        </div>
    );
}
