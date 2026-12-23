import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { affected, type SegmentChange } from './api';

/**
 * Antes de guardar un grupo que arranca una automatización (0.84.0, K27): cuántas personas entran (o salen) por el cambio y
 * si también arranca para ellas. Lo seguro es lo primero: de ahora en adelante.
 */
export function EnterNowDialog({
    change,
    group,
    busy,
    onClose,
    onSave,
}: {
    change: SegmentChange | null;
    group: string;
    busy: boolean;
    onClose: () => void;
    onSave: (enterNow: boolean) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (change === null) return null;
    const { entering, leaving } = affected(change);
    const n = (count: number) => ({ count, formatted: formatNumber(count, workspace.locale) });
    const names = change.flows.filter((f) => (f.on === 'exited' ? leaving : entering) > 0).map((f) => `«${f.name}»`);
    return (
        <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {entering > 0 && leaving > 0
                            ? t('segments.enterNow.both', { entering: formatNumber(entering, workspace.locale), leaving: formatNumber(leaving, workspace.locale), group })
                            : t(entering > 0 ? 'segments.enterNow.entering' : 'segments.enterNow.leaving', { ...n(entering > 0 ? entering : leaving), group })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('segments.enterNow.starts', { count: names.length, flows: new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(names) })}{' '}
                        {t('segments.enterNow.help', { count: entering + leaving })}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose} disabled={busy}>
                        {t('segments.enterNow.back')}
                    </Button>
                    <Button variant="outline" onClick={() => onSave(true)} disabled={busy}>
                        {t('segments.enterNow.now', { count: entering + leaving })}
                    </Button>
                    <Button onClick={() => onSave(false)} loading={busy}>
                        {t('segments.enterNow.later')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
