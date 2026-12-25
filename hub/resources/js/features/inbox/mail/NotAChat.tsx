import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import type { ConversationDetail } from '../types';
import { useNotAChat } from './api';

/** «No es un chat» del menú de un chat que llegó por correo (0.96.0): pregunta antes y dice a dónde va lo que siga llegando. */
export function useNotAChatDialog(c: Pick<ConversationDetail, 'id'>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const not = useNotAChat(workspace.id, c.id);
    return {
        open: () => setOpen(true),
        dialog: (
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={t('otherMail.not.title')}
                description={t('otherMail.not.body')}
                confirmLabel={t('otherMail.not.confirm')}
                loading={not.isPending}
                onConfirm={() =>
                    not.mutate(undefined, {
                        onSuccess: ({ address }) => {
                            setOpen(false);
                            toast.success(t('otherMail.not.done', { address }));
                        },
                        onError: (e) => {
                            setOpen(false);
                            toast.error(errorMessage(e, t));
                        },
                    })
                }
            />
        ),
    };
}
