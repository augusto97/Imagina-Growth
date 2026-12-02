import { Pencil } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConversationActions } from './api';
import { splitName } from './lib';

/**
 * Ponerle nombre al contacto desde el chat (0.9.0): quien atiende la conversación lo cambia sin ir a «Personas» (el que
 * llega de WhatsApp suele ser un apodo, un emoji o el número).
 */
export function RenameContact({ conversationId, name, className }: { conversationId: string; name: string | null | undefined; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, conversationId);
    const [open, setOpen] = useState(false);
    const [first, setFirst] = useState('');
    const [last, setLast] = useState('');
    const start = () => {
        const parts = splitName(name);
        setFirst(parts.first);
        setLast(parts.last);
        setOpen(true);
    };
    const save = () => {
        if (first.trim() === '') return;
        actions.rename.mutate(
            { first_name: first.trim(), last_name: last.trim() === '' ? null : last.trim() },
            {
                onSuccess: () => {
                    setOpen(false);
                    toast.success(t('inbox.rename.saved'));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };
    return (
        <>
            <Button size="icon" variant="ghost" className={className ?? 'igr:size-7'} onClick={start} aria-label={t('inbox.rename.open')}>
                <Pencil aria-hidden />
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="igr:sm:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>{t('inbox.rename.title')}</DialogTitle>
                        <DialogDescription>{t('inbox.rename.help')}</DialogDescription>
                    </DialogHeader>
                    <form
                        className="igr:space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            save();
                        }}
                    >
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={`rename-first-${conversationId}`}>{t('inbox.rename.first')}</Label>
                            <Input id={`rename-first-${conversationId}`} value={first} onChange={(e) => setFirst(e.target.value)} maxLength={120} autoFocus required />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={`rename-last-${conversationId}`}>{t('inbox.rename.last')}</Label>
                            <Input id={`rename-last-${conversationId}`} value={last} onChange={(e) => setLast(e.target.value)} maxLength={120} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
                                {t('inbox.rename.cancel')}
                            </Button>
                            <Button type="submit" loading={actions.rename.isPending} disabled={first.trim() === ''}>
                                {t('inbox.rename.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
