import { useTranslation } from 'react-i18next';
import { CopyField } from '@/components/ui/copy-field';
import type { OnsiteOptions } from './types';
import { embedWays } from './webs';
import { slotHtml } from './where';

/**
 * Cómo se pone algo dentro de una página en cada web del negocio: en un WordPress con el plugin, su código corto (y el bloque que hace lo mismo); en las demás
 * (0.95.0), la etiqueta que llena la línea de código. Con las dos clases de web salen las dos, cada una con su nombre.
 */
export function EmbedCode({ slot, id, code, label, help, sites = [], siteId = null }: {
    slot: 'form' | 'quiz' | 'quote';
    id: string;
    code: string;
    label: string;
    help?: string;
    sites?: readonly Pick<OnsiteOptions['sites'][number], 'id' | 'can'>[];
    siteId?: string | null;
}) {
    const { t } = useTranslation();
    const ways = embedWays(sites, siteId);
    return (
        <>
            {ways.wordpress ? (
                <div className="igr:space-y-1.5">
                    <CopyField mono label={ways.html ? t('onsite.where.inWordpress') : label} value={code} />
                    {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
                </div>
            ) : null}
            {ways.html ? (
                <div className="igr:space-y-1.5">
                    <CopyField mono label={ways.wordpress ? t('onsite.where.inOther') : label} value={slotHtml(slot, id)} />
                    <p className="igr:text-caption igr:text-muted-foreground">{t(slot === 'quote' ? 'onsite.where.htmlQuote' : 'onsite.where.html')}</p>
                </div>
            ) : null}
        </>
    );
}
