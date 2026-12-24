import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { errorMessage } from '@/features/contacts/errors';
import { keptQuery, pushStateQuery, pushUrl } from '@/features/inbox/usePush';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { currentPush } from '@/lib/browserPush';
import { toast } from '@/stores/toast';

/**
 * Manda a este navegador, y a ninguno más, una notificación de prueba. Si el hub ya no lo tiene (el servicio de notificaciones dijo que
 * venció), vuelve a quedar apagado y se activa de nuevo.
 */
export function usePushTest() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async () => {
            const sub = await currentPush();
            if (sub === null) return { sent: false, active: false };
            return api.post<{ sent: boolean; active: boolean }>(`${pushUrl(workspace.id)}/test`, { endpoint: sub.endpoint });
        },
        onSuccess: ({ sent, active }) => {
            if (!active) {
                qc.setQueryData(pushStateQuery(workspace.id).queryKey, false);
                qc.setQueryData(keptQuery(workspace.id, me.user.id).queryKey, 'lost');
                toast.error(t('phone.push.testLost'));
            } else if (sent) toast.success(t('phone.push.testSent'));
            else toast.error(t('phone.push.testFailed'));
        },
        onError: (e) => toast.error(errorMessage(e, t)),
    });
}
