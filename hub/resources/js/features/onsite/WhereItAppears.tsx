import { useTranslation } from 'react-i18next';
import { Section } from './editors/fields';
import { useAudience } from './audience';
import { EmbedCode } from './EmbedCode';
import type { OnsiteOptions, WidgetDesign, WidgetKind } from './types';
import { embedPlace } from './where';

/** «Dónde aparece en tu tienda» (0.34.0, W12; «en tu web» sin tienda desde la 0.61.0): el código del formulario o del quiz con «Copiar» y el bloque que hace lo mismo. En una web sin el plugin (0.95.0), la etiqueta que llena la línea de código. */
export function WhereItAppears({
    kind,
    widgetId,
    design,
    sites = [],
    siteId = null,
}: {
    kind: WidgetKind;
    widgetId: string;
    design?: Pick<WidgetDesign, 'display'> | null;
    sites?: OnsiteOptions['sites'];
    siteId?: string | null;
}) {
    const { t } = useTranslation();
    const place = embedPlace(kind, widgetId, design);
    const { store } = useAudience();
    if (!place) return null;
    return (
        <Section title={store ? t('onsite.where.title') : t('onsite.where.titleWeb')} description={t(place.required ? 'onsite.where.required' : 'onsite.where.optional')}>
            <EmbedCode
                slot={place.block}
                id={widgetId}
                code={place.code}
                label={t(`onsite.where.code.${place.block}`)}
                help={t(`onsite.where.block.${place.block}`, { id: widgetId })}
                sites={sites}
                siteId={siteId}
            />
        </Section>
    );
}
