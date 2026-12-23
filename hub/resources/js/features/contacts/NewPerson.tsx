import { useNavigate } from 'react-router';
import { navContext } from '@/components/layout/nav';
import { chatWithContactPath } from '@/features/inbox/newChat';
import { createOptions } from '@/features/quick/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import NewContactDialog from './NewContactDialog';

/** «Nueva persona» desde Personas y desde ⌘K: al guardar abre su ficha o, con «Guardar y escribirle», su chat (0.84.0). */
export default function NewPerson({ onClose }: { onClose: () => void }) {
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canWrite = createOptions(navContext(workspace)).includes('chat') && (workspace.connections?.channels ?? []).includes('whatsapp');
    return (
        <NewContactDialog
            open
            onOpenChange={(open) => (open ? undefined : onClose())}
            onSaved={(c) => void navigate(`/w/${workspace.id}/contactos/${c.id}`)}
            onWrite={canWrite ? (c) => void navigate(chatWithContactPath(workspace.id, c.id)) : undefined}
        />
    );
}
