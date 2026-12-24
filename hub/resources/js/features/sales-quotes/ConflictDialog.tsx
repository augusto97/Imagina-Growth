import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { Conflict } from './useQuoteDraft';

/** Otra persona la cambió mientras tanto: se ve qué cambiaría y se elige. Nada se guarda encima en silencio. */
export function ConflictDialog({ conflict, onMine, onTheirs }: { conflict: Conflict | null; onMine: () => void; onTheirs: () => void }) {
    const { t } = useTranslation();
    if (conflict === null) return null;
    const locked = !conflict.quote.can.edit;
    return (
        <Dialog open>
            <DialogContent role="alertdialog" className="igr:max-w-md" onEscapeKeyDown={(e) => e.preventDefault()}>
                <DialogHeader>
                    <DialogTitle>{t(locked ? 'salesQuotes.conflict.locked' : 'salesQuotes.conflict.title')}</DialogTitle>
                    <DialogDescription>{t(locked ? 'salesQuotes.conflict.lockedHelp' : conflict.changes.length > 0 ? 'salesQuotes.conflict.help' : 'salesQuotes.conflict.same')}</DialogDescription>
                </DialogHeader>
                {locked ? null : <ChangeList changes={conflict.changes} />}
                <DialogFooter>
                    <Button type="button" variant={locked ? 'default' : 'outline'} onClick={onTheirs}>
                        {t('salesQuotes.conflict.theirs')}
                    </Button>
                    {locked ? null : (
                        <Button type="button" onClick={onMine}>
                            {t('salesQuotes.conflict.mine')}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Lo que cambia, en palabras: las escribe el hub, las mismas que ve el cliente en su página. */
export function ChangeList({ changes }: { changes: string[] }) {
    if (changes.length === 0) return null;
    return (
        <ul className="igr:max-h-64 igr:list-disc igr:space-y-1 igr:overflow-y-auto igr:rounded-xl igr:bg-muted/60 igr:py-3 igr:pr-4 igr:pl-8 igr:text-support">
            {changes.map((change, i) => (
                <li key={i} className="igr:break-words">
                    {change}
                </li>
            ))}
        </ul>
    );
}
