import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/input';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import type { AgencyReportRow } from './api';
import { useAgencyReportNote } from './api';
import { noteChanged, noteLeft, REPORT_NOTE_MAX } from './model';

/*
 * La nota de la agencia para el reporte de un cliente y mes (0.29.0): va en el PDF, antes del dinero por módulo. Se
 * cambia hasta que el reporte sale; después se ve, pero no se edita.
 */
export function ReportNoteDialog({ ws, month, row, onClose }: { ws: string; month: string; row: AgencyReportRow; onClose: () => void }) {
    const { t } = useTranslation();
    const [draft, setDraft] = useState(row.review.note ?? '');
    const save = useAgencyReportNote(ws, month);
    const editable = row.review.editable;
    const left = noteLeft(draft);

    const submit = () =>
        save.mutate(
            { client: row.workspace_id, note: draft },
            {
                onSuccess: () => {
                    toast.success(t(draft.trim() === '' ? 'agency.monthly.note.removed' : 'agency.monthly.note.saved'));
                    onClose();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('agency.monthly.note.title', { client: row.workspace })}</DialogTitle>
                    <DialogDescription>{t(editable ? 'agency.monthly.note.help' : 'agency.monthly.note.locked')}</DialogDescription>
                </DialogHeader>
                <Textarea
                    value={draft}
                    onChange={(e) => setDraft(e.target.value.slice(0, REPORT_NOTE_MAX))}
                    maxLength={REPORT_NOTE_MAX}
                    rows={6}
                    disabled={!editable}
                    aria-label={t('agency.monthly.note.title', { client: row.workspace })}
                    placeholder={t('agency.monthly.note.placeholder')}
                    aria-describedby="igr-report-note-left"
                />
                <p id="igr-report-note-left" className="igr:text-caption igr:text-muted-foreground">
                    {t('agency.monthly.note.left', { count: left })}
                </p>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t(editable ? 'common.cancel' : 'common.close')}
                    </Button>
                    {editable ? (
                        <Button onClick={submit} loading={save.isPending} disabled={!noteChanged(row.review.note, draft)}>
                            {t('agency.monthly.note.save')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
