import { useTranslation } from 'react-i18next';
import { CopyField } from '@/components/ui/copy-field';
import { Section } from './editors/fields';
import type { WidgetDesign, WidgetKind } from './types';
import { embedPlace } from './where';

/** «Dónde aparece en tu tienda» (0.34.0, W12): el código del formulario o del quiz con «Copiar» y el bloque que hace lo mismo. */
export function WhereItAppears({ kind, widgetId, design }: { kind: WidgetKind; widgetId: string; design?: Pick<WidgetDesign, 'display'> | null }) {
    const { t } = useTranslation();
    const place = embedPlace(kind, widgetId, design);
    if (!place) return null;
    return (
        <Section title={t('onsite.where.title')} description={t(place.required ? 'onsite.where.required' : 'onsite.where.optional')}>
            <CopyField mono label={t(`onsite.where.code.${place.block}`)} value={place.code} />
            <p className="igr:text-xs igr:text-muted-foreground">{t(`onsite.where.block.${place.block}`, { id: widgetId })}</p>
        </Section>
    );
}
