import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { NewCaseDialog } from '@/features/cases/NewCaseDialog';
import { type ContactHit, ContactPicker } from '@/features/contacts/ContactPicker';
import NewPerson from '@/features/contacts/NewPerson';
import { chatWithContactPath } from '@/features/inbox/newChat';
import { NewChargeDialog } from '@/features/payments/NewChargeDialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { QuickDialog } from './model';

/** Lo que ⌘K abre encima de la pantalla: los mismos diálogos de siempre, preguntando antes por la persona si hace falta. */
export function QuickDialogs({ what, onClose }: { what: QuickDialog; onClose: () => void }) {
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    if (what === 'contact') {
        return <NewPerson onClose={onClose} />;
    }
    if (what === 'charge') {
        return <NewChargeDialog onClose={onClose} />;
    }
    if (what === 'case') {
        return <NewCaseDialog open onOpenChange={(open) => (open ? undefined : onClose())} onSee={(id) => void navigate(`/w/${workspace.id}/casos?caso=${id}`)} />;
    }
    return (
        <NewChat
            onPick={(contact) => {
                onClose();
                void navigate(chatWithContactPath(workspace.id, contact.id));
            }}
            onClose={onClose}
        />
    );
}

/** «Nuevo chat»: con quién. */
function NewChat({ onPick, onClose }: { onPick: (contact: ContactHit) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('quick.chat.title')}</DialogTitle>
                    <DialogDescription>{t('quick.chat.description')}</DialogDescription>
                </DialogHeader>
                <div>
                    <Label htmlFor={id}>{t('quick.person')}</Label>
                    <ContactPicker
                        id={id}
                        value={null}
                        onChange={(contact) => (contact === null ? undefined : onPick(contact))}
                        canAdd={workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads')}
                    />
                </div>
            </DialogContent>
        </Dialog>
    );
}
