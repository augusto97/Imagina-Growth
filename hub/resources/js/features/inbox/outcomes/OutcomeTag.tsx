import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { OutcomeDot } from './OutcomeDot';
import type { Outcome } from './types';

/** En la fila de un chat cerrado, cómo terminó en lugar de «Cerrada» (0.88.0): dice lo mismo y algo más. */
export function OutcomeTag({ outcome }: { outcome: Outcome }) {
    const { t } = useTranslation();
    return (
        <Badge variant="secondary" className="igr:max-w-40 igr:gap-1.5">
            <OutcomeDot color={outcome.color} />
            <span className="igr:sr-only">{t('inbox.list.rowStatus.closed')}:</span>
            <span className="igr:truncate">{outcome.name}</span>
        </Badge>
    );
}
