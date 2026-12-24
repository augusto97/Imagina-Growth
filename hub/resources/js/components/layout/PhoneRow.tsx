import { ChevronRight, Smartphone } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { IconTile } from '@/components/ui/icon-tile';
import { usePhoneMissing } from '@/features/phone/model';

/**
 * «App en el celular» en el menú del celular (0.85.0), encima de la cuenta y a la vista mientras falte instalarla o activar las
 * notificaciones. Con todo listo no estorba: sigue en el menú de la cuenta y en Configuración.
 */
export function PhoneRow({ base }: { base: string }) {
    const { t } = useTranslation();
    const missing = usePhoneMissing();
    if (missing === null) return null;
    return (
        <Link to={`${base}/celular`} className="igr:mb-1 igr:flex igr:items-center igr:gap-2.5 igr:rounded-lg igr:border igr:bg-card igr:px-2.5 igr:py-2 igr:shadow-xs igr:transition-colors igr:hover:bg-accent/60">
            <IconTile icon={Smartphone} tone="sky" size="sm" />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{t('nav.phone')}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`nav.phoneMissing.${missing}`)}</span>
            </span>
            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
        </Link>
    );
}
