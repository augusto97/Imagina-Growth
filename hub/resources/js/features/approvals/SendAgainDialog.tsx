import { useTranslation } from 'react-i18next';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useApproval } from './api';
import { AskedView } from './AskedView';

/** Volver a mandar el mismo enlace (0.94.0): por WhatsApp, por correo o en la app, según cómo se pidió. */
export function SendAgainDialog({ request, who, onClose }: { request: string; who: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const approval = useApproval(workspace.id, request);
    const title = t('approvals.sent.titleAgain', { who });
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent dirty={false} className="igr:max-w-lg" aria-describedby={undefined}>
                {approval.data ? (
                    <AskedView request={approval.data} title={title} again onClose={onClose} />
                ) : (
                    <>
                        <DialogHeader>
                            <DialogTitle>{title}</DialogTitle>
                        </DialogHeader>
                        {blockedByError(approval) ? <ErrorState error={approval.error} onRetry={() => void approval.refetch()} /> : <Skeleton className="igr:h-28 igr:rounded-xl" />}
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
