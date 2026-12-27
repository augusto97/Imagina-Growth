import { type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type Mailbox, useUpdateMailbox } from './api';
import { type MailboxDraft, MailboxFields, nameOf, useMailPlace } from './MailboxFields';
import { generalError } from './MailboxWizard';
import { parseTarget, targetValue } from './model';

/** Cambiar una dirección (0.96.0): el nombre, a quién le llega y el correo del que viene. La dirección para reenviar no cambia. */
export default function MailboxDialog({ box, autoAssign, onClose }: { box: Mailbox; autoAssign: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const form = useId();
    const save = useUpdateMailbox(workspace.id);
    const email = box.public_address ?? '';
    const [draft, setDraft] = useState<MailboxDraft>({ email, name: box.name, provider: null, to: targetValue(box.to) });
    const [bank, setBank] = useState(box.bank_notices);
    const place = useMailPlace(draft, { email, provider: box.provider });
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        const moved = draft.email.trim().toLowerCase() !== email;
        save.mutate(
            {
                id: box.id,
                name: nameOf(draft, t).trim(),
                provider: place.provider,
                ...(moved ? { public_address: draft.email.trim() } : {}),
                ...(draft.to !== targetValue(box.to) ? { to: parseTarget(draft.to) } : {}),
                ...(bank !== box.bank_notices ? { bank_notices: bank } : {}),
            },
            {
                onSuccess: () => {
                    toast.success(t('emailIn.edit.saved'), moved ? t('emailIn.edit.moved') : undefined);
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent aria-describedby={undefined} dirty={bank !== box.bank_notices || undefined}>
                <DialogHeader>
                    <DialogTitle>{t('emailIn.edit.title', { name: box.name })}</DialogTitle>
                </DialogHeader>
                <form id={form} onSubmit={submit} className="igr:space-y-4">
                    <MailboxFields draft={draft} onChange={(change) => setDraft((d) => ({ ...d, ...change }))} place={place} autoAssign={autoAssign} error={save.error} />
                    <Switch checked={bank} onCheckedChange={setBank} label={t('bankNotices.mailbox.label')} description={t('bankNotices.mailbox.hint')} />
                    <FieldError message={generalError(save.error, ['public_address', 'name', 'to'])} />
                </form>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={form} loading={save.isPending} disabled={draft.email.trim() === '' || nameOf(draft, t).trim() === ''}>
                        {t('common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
