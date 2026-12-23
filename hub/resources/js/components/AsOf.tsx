import { TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { parseApiDate } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';

/** Los grupos, las recomendaciones y las predicciones se calculan cada noche: pasado día y medio, una noche se saltó. */
export const LATE_HOURS = 36;

/**
 * «Cifras al 22 de dic, 9:30 p. m.» (0.84.0, auditoría 84 M2): de cuándo es lo que se ve, en el reloj del negocio. Con
 * `nightly`, lo que se calcula de noche pasa a ámbar si lleva más de 36 horas y dice que se repite solo; así una falla de la
 * noche se nota en lugar de mostrar cifras viejas como si fueran de hoy. Va suelto o dentro de una frase.
 */
export function AsOf({ at, of = 'figures', nightly = false, className }: { at: string | null | undefined; of?: 'figures' | 'review'; nightly?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    const date = at ? parseApiDate(at) : null;
    if (date === null || Number.isNaN(date.getTime())) {
        return null;
    }
    const late = nightly && now.getTime() - date.getTime() > LATE_HOURS * 3_600_000;
    const when = dateTimeFormat(workspace.locale, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZone: workspace.timezone }).format(date);
    return (
        <span className={cn('igr:tabular-nums', late && 'igr:text-warning', className)} data-late={late ? '' : undefined}>
            {late ? <TriangleAlert className="igr:mr-1 igr:inline igr:size-3.5 igr:align-[-2px] igr:text-warning-icon" aria-hidden /> : null}
            {t(`common.asOf.${of}`, { when })}
            {late ? `. ${t('common.asOf.late')}` : null}
        </span>
    );
}
