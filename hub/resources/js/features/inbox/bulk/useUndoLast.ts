import { useTranslation } from 'react-i18next';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useUndoBulk } from './api';
import { undoText } from './results';

/** «Deshacer» lo último que se hizo con uno o con varios chats (0.88.0), y decir cuántos volvieron a como estaban. */
export function useUndoLast(): (token: string) => void {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const undo = useUndoBulk(workspace.id);
    return (token) =>
        void undo.mutateAsync(token).then(
            (result) => {
                const { title, detail } = undoText(result, { t });
                toast.info(title, detail);
            },
            (e: unknown) => toast.error(t('inboxBulk.result.undoFailed'), errorMessage(e, t)),
        );
}
