import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useDecideSuggestion } from './api';
import type { SuggestionDecision } from './types';

/** Decidir sobre una mejora (0.89.0) y decir en qué quedó. `onDecided` va antes de que desaparezca de la pantalla. */
export function useDecide(onDecided?: (decision: SuggestionDecision, flowId: string) => void) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return useDecideSuggestion(workspace.id, {
        done: (status, { decision, flowId }) => {
            if (decision !== 'close') {
                // Al aplicarla puede quedar esperando a que Meta apruebe el mensaje.
                const result = status === 'waiting' ? 'waiting' : decision;
                toast.success(t(`flowSuggestion.done.${result}`), result === 'apply' || result === 'waiting' || result === 'draft' ? t(`flowSuggestion.done.${result}Help`) : undefined);
            }
            onDecided?.(decision, flowId);
        },
        failed: (e) => toast.error(t('flowSuggestion.failed'), isApiError(e) && e.message !== '' ? e.message : undefined),
    });
}
