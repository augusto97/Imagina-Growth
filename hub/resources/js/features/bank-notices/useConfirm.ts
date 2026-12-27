import { useTranslation } from 'react-i18next';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type ConfirmBody, useConfirmBankPayment } from './api';
import type { BankCandidate, BankPayment } from './types';

/** Confirmar de quién es un pago, desde la lista o desde el chat, y decir qué quedó y si se le avisó al cliente. */
export function useConfirm(onDone?: () => void) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const confirm = useConfirmBankPayment(workspace.id);
    return {
        pending: confirm.isPending,
        run: (payment: Pick<BankPayment, 'id'>, target: Pick<BankCandidate, 'kind' | 'id' | 'contact'>, more: Omit<ConfirmBody, 'kind' | 'id'> = {}) =>
            confirm.mutate(
                { payment: payment.id, kind: target.kind, id: target.id, ...more },
                {
                    onSuccess: ({ data, notice }) => {
                        const title = t(`bankNotices.done.${data?.outcome ?? 'paid'}`);
                        // El pago quedó, pero el aviso al cliente no salió o sale después: se dice con las dos cosas.
                        if (notice?.message) toast.info(title, notice.message);
                        else toast.success(title, notice ? t('bankNotices.done.told', { name: target.contact?.name ?? '' }) : undefined);
                        onDone?.();
                    },
                    onError: (e) => toast.error(errorMessage(e, t)),
                },
            ),
    };
}
