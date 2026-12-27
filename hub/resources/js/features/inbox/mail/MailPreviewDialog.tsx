import { useQuery } from '@tanstack/react-query';
import { Paperclip } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { inboxKeys } from '../api';
import type { ComposerFile } from '../ComposerFiles';
import type { ConversationDetail, MailAddress, MailReplyInfo } from '../types';
import { MailFrame } from './MailFrame';
import { PeopleRow } from './MailParts';

/**
 * «Ver cómo llega» (0.96.0): el mismo correo que arma el hub al enviar, con su asunto, la firma y lo que respondía, sin mandarlo.
 */
export default function MailPreviewDialog({
    c,
    info,
    text,
    cc,
    files,
    quoteId,
    onClose,
}: {
    c: ConversationDetail;
    info: MailReplyInfo;
    text: string;
    cc: MailAddress[];
    files: ComposerFile[];
    quoteId: string | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const draft = useQuery({
        queryKey: inboxKeys.mailPreview(workspace.id, c.id, text, quoteId),
        queryFn: ({ signal }) =>
            api
                .post<{ data: { subject: string; html: string } }>(`${wsPath(workspace.id)}/inbox/conversations/${c.id}/mail-preview`, { text, ...(quoteId === null ? {} : { reply_to: quoteId }) }, { signal })
                .then((r) => r.data),
        gcTime: 0,
    });
    const subject = draft.data?.subject ?? info.subject;
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-3xl igr:sm:top-[5vh]" dirty={false}>
                <DialogHeader>
                    <DialogTitle className="igr:break-words">{subject}</DialogTitle>
                    <DialogDescription asChild>
                        <dl className="igr:space-y-0.5">
                            <PeopleRow label={t('inboxEmail.people.from')} people={info.from ? [{ email: info.from }] : []} />
                            <PeopleRow label={t('inboxEmail.people.to')} people={info.to ? [{ email: info.to }] : []} />
                            <PeopleRow label={t('inboxEmail.people.cc')} people={cc} />
                        </dl>
                    </DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3">
                    {blockedByError(draft) ? <Callout tone="danger">{errorMessage(draft.error, t)}</Callout> : null}
                    {draft.isPending ? <Skeleton className="igr:h-[52dvh] igr:w-full igr:rounded-xl" /> : null}
                    {draft.data ? <MailFrame title={t('inboxEmail.preview.frame', { subject })} html={draft.data.html} /> : null}
                    {files.length > 0 ? (
                        <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-support">
                            <Paperclip className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span className="igr:min-w-0 igr:break-words">{files.map((f) => f.name).join(', ')}</span>
                        </p>
                    ) : null}
                    <p className="igr:text-caption igr:text-muted-foreground">{t('inboxEmail.preview.help')}</p>
                </div>
            </DialogContent>
        </Dialog>
    );
}
