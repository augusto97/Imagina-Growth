import { useTranslation } from 'react-i18next';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { SkeletonText } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useScore } from './api';
import { ScoreItem } from './ScoreItem';

/** La nota de un chat, abierta sobre él: por qué, la frase que la explica y lo que se puede hacer con ella. */
export function ScoreDialog({ id, open, onOpenChange, onGo }: { id: string | null; open: boolean; onOpenChange: (open: boolean) => void; onGo: (message: string) => void }) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>{id !== null ? <Score id={id} onGo={onGo} /> : null}</DialogContent>
        </Dialog>
    );
}

function Score({ id, onGo }: { id: string; onGo: (message: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useScore(workspace.id, id);
    const row = query.data;
    // A quien le dejaron un comentario sin poder ver su nota, la ventana solo le habla del comentario.
    const hidden = row?.score === null;
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t(hidden ? 'inboxQuality.dialog.comment' : 'inboxQuality.dialog.title')}</DialogTitle>
                <DialogDescription>{t(hidden ? 'inboxQuality.note.who' : 'inboxQuality.dialog.about')}</DialogDescription>
            </DialogHeader>
            {blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : row === undefined ? (
                <SkeletonText lines={4} className="igr:py-2" />
            ) : (
                <ScoreItem row={row} named={row.person !== null} onGo={onGo} />
            )}
        </>
    );
}
