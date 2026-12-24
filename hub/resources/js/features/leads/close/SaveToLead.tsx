import { FolderDown } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useToasts } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useLeadFileActions } from './api';

/** Lo que se puede guardar de un mensaje: ya llegó al hub y no es un sticker. */
export function keepable(attachments: readonly { id?: string; kind: string; ready?: boolean }[]): string[] {
    return attachments.flatMap((a) => (a.id !== undefined && a.ready === true && a.kind !== 'sticker' ? [a.id] : []));
}

/** «Guardar en el negocio» en el menú de un mensaje (0.92.0, docs/diseno/venta-en-el-chat.md §7): copia el archivo a la venta abierta de esa persona. */
export function SaveToLead({ attachments }: { attachments: readonly string[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const { fromChat } = useLeadFileActions(workspace.id);
    const push = useToasts((s) => s.push);
    const save = async () => {
        try {
            let lead = '';
            let saved = false;
            for (const id of attachments) {
                const kept = await fromChat.mutateAsync(id);
                lead = kept.lead;
                saved ||= !kept.already;
            }
            push({
                title: t(saved ? 'leadClose.files.kept' : 'leadClose.files.keptBefore'),
                tone: saved ? 'success' : 'default',
                action: { label: t('leadClose.files.see'), onClick: () => void navigate(`/w/${workspace.id}/leads?lead=${lead}`) },
            });
        } catch (e) {
            push({ title: errorMessage(e, t), tone: 'error' });
        }
    };
    return (
        <DropdownMenuItem onSelect={() => void save()}>
            <FolderDown aria-hidden />
            {t('leadClose.files.keep')}
        </DropdownMenuItem>
    );
}
