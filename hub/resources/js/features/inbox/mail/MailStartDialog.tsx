import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useStartChat } from '../api';

/** «Escribir un correo» desde la ficha de una persona (0.96.0): el asunto y, en la bandeja, el editor de siempre. Aquí no se manda nada. */
export default function MailStartDialog({ contact, onClose }: { contact: { id: string; name: string; email: string }; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const start = useStartChat(workspace.id);
    const [subject, setSubject] = useState('');
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('inboxEmail.start.title', { name: contact.name })}</DialogTitle>
                    <DialogDescription>{t('inboxEmail.start.help', { email: contact.email })}</DialogDescription>
                </DialogHeader>
                <form
                    noValidate
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (subject.trim() === '') return;
                        start.mutate(
                            { contact_id: contact.id, subject: subject.trim() },
                            {
                                onSuccess: (r) => {
                                    onClose();
                                    void navigate(`/w/${workspace.id}/bandeja/${r.conversation_id}`);
                                },
                            },
                        );
                    }}
                >
                    <Field label={t('inboxEmail.start.subject')} error={start.isError ? errorMessage(start.error, t) : undefined}>
                        {(field) => <Input {...field} autoFocus maxLength={200} value={subject} onChange={(e) => setSubject(e.target.value)} placeholder={t('inboxEmail.start.subjectPlaceholder')} />}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={start.isPending} disabled={subject.trim() === ''}>
                            {t('inboxEmail.start.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
