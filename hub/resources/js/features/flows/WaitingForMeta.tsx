import { CircleAlert, Clock } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import type { FlowSummary } from './types';

/**
 * Una automatización que se prendió desde una estrategia y espera que Meta apruebe sus mensajes de WhatsApp (0.28.0,
 * revisión M1): se activa sola cuando los aprueba. Si Meta rechazó uno, lo dice con el motivo en palabras.
 */
export function WaitingForMetaBadge({ waiting }: { waiting: FlowSummary['waiting'] }) {
    const { t } = useTranslation();
    if (!waiting) return null;
    const rejected = waiting.reason !== null && waiting.reason !== '';
    const hint = rejected ? (waiting.reason ?? '') : t('flows.library.waitingHint');
    const Icon = rejected ? CircleAlert : Clock;
    return (
        <Badge variant={rejected ? 'warning' : 'info'} title={hint}>
            <Icon className="igr:size-3" aria-hidden />
            {t(rejected ? 'flows.library.rejected' : 'flows.library.waiting')}
            <span className="igr:sr-only">{`: ${hint}`}</span>
        </Badge>
    );
}
