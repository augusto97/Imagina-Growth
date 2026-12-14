import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { errorMessage } from '@/features/contacts/errors';
import { useAddCard } from './api';
import type { BoardDetail } from './types';

/** «Agregar persona» (0.43.0): buscarla (o agregarla si no existe) y elegir la columna; queda arriba de la columna. */
export function AddPersonDialog({ board, column, onClose }: { board: BoardDetail; column: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddCard(workspace.id, board.id);
    const [contact, setContact] = useState<ContactHit | null>(null);
    const [target, setTarget] = useState(column ?? board.columns[0]?.key ?? '');
    const canAdd = workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads');
    const label = board.columns.find((c) => c.key === target)?.label ?? '';

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:top-[6dvh] igr:max-h-[88dvh] igr:max-w-md igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('boards.add.title', { board: board.name })}</DialogTitle>
                    <DialogDescription>{t('boards.add.description')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3">
                    <div>
                        <Label htmlFor="board-add-contact">{t('boards.add.person')}</Label>
                        <ContactPicker id="board-add-contact" value={contact} onChange={setContact} canAdd={canAdd} />
                    </div>
                    <div>
                        <Label htmlFor="board-add-column">{t('boards.add.column')}</Label>
                        <Select id="board-add-column" className="igr:mt-1" value={target} onChange={(e) => setTarget(e.target.value)}>
                            {board.columns.map((c) => (
                                <option key={c.key} value={c.key}>
                                    {c.label}
                                </option>
                            ))}
                        </Select>
                    </div>
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        disabled={contact === null || target === ''}
                        loading={add.isPending}
                        onClick={() => {
                            if (contact === null) return;
                            add.mutate(
                                { contact_id: contact.id, column: target },
                                {
                                    onSuccess: () => {
                                        toast.success(t('boards.add.done', { name: contact.name || contact.phone || contact.email, column: label }));
                                        onClose();
                                    },
                                    onError: (e) => toast.error(errorMessage(e, t)),
                                },
                            );
                        }}
                    >
                        {t('boards.add.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
