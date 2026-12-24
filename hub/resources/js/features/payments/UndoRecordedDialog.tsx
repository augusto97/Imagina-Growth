import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type PaymentLink, useUndoRecorded } from './api';

/** «Deshacer» un pago que se anotó en un lead (0.85.0), en su ficha, al lado del chat y en «Cobros»: corrige la anotación. */
export function UndoRecordedDialog({ open, link, onClose }: { open: boolean; link: Pick<PaymentLink, 'id' | 'amount' | 'paid_amount' | 'currency'>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const undo = useUndoRecorded(workspace.id);
    return (
        <ConfirmDialog
            open={open}
            onOpenChange={(o) => !o && onClose()}
            title={t('payments.undo.title', { amount: formatMoney(link.paid_amount ?? link.amount, link.currency, workspace.locale) })}
            description={t('payments.undo.help')}
            confirmLabel={t('payments.undo.confirm')}
            loading={undo.isPending}
            onConfirm={() =>
                undo.mutate(link.id, {
                    onSuccess: () => {
                        toast.success(t('payments.undo.done'));
                        onClose();
                    },
                    onError: (e) => toast.error(errorMessage(e, t)),
                })
            }
        />
    );
}
