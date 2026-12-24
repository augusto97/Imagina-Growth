import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { focusInPlace } from '@/lib/focus';
import { formatNumber } from '@/lib/format';
import type { BulkResult } from '../api';
import { listOf } from './asks';

/** Al mover varios, cuáles no pasaron y qué le falta a cada uno (0.92.0). Los completos ya se movieron. */
export function BulkLeft({ result, stage, busy, error, onAnyway, onClose }: { result: BulkResult; stage: string; busy: boolean; error?: string; onAnyway: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const left = result.left ?? [];
    const count = result.left_count ?? left.length;
    const n = (value: number) => ({ count: value, formatted: formatNumber(value, workspace.locale) });
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('leadClose.bulk.title', n(count))}</DialogTitle>
                <DialogDescription>{result.changed > 0 ? t('leadClose.bulk.help', { ...n(result.changed), stage }) : t('leadClose.bulk.helpNone', { stage })}</DialogDescription>
            </DialogHeader>
            <ul aria-label={t('leadClose.bulk.list')} className="igr:divide-y">
                {left.map((l) => (
                    <li key={l.id} className="igr:py-2 igr:text-support">
                        <span className="igr:block igr:font-medium">{l.name ?? t('leads.noName')}</span>
                        <span className="igr:block igr:text-warning">{t('leadClose.missing.line', { list: listOf(l.missing, workspace.locale) })}</span>
                    </li>
                ))}
            </ul>
            {count > left.length ? <p className="igr:text-caption igr:text-muted-foreground">{t('leadClose.bulk.more', n(count - left.length))}</p> : null}
            <FieldError message={error} />
            <DialogFooter>
                <Button type="button" variant="outline" loading={busy} onClick={onAnyway}>
                    {t('leadClose.bulk.anyway', { count })}
                </Button>
                <Button ref={focusInPlace} type="button" onClick={onClose}>
                    {t('leadClose.bulk.leave')}
                </Button>
            </DialogFooter>
        </>
    );
}
