import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { sheetMessage } from './api';
import { type SheetExport, useExportActions, useExportPreview } from './exports';
import { SheetTable } from './SheetTable';

/** «Cambiar columnas» de una hoja que ya se llena (0.90.0). El orden no se cambia aquí: se mueve en la hoja, y la app lo sigue. */
export function ColumnsDialog({ sheet, open, onClose }: { sheet: SheetExport; open: boolean; onClose: () => void }) {
    const [dirty, setDirty] = useState(false);
    return (
        <Dialog open={open} onOpenChange={(next) => (next ? undefined : onClose())}>
            <DialogContent className="igr:max-w-3xl" dirty={dirty}>
                <Columns sheet={sheet} onDirty={setDirty} onClose={onClose} />
            </DialogContent>
        </Dialog>
    );
}

function Columns({ sheet, onDirty, onClose }: { sheet: SheetExport; onDirty: (dirty: boolean) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const preview = useExportPreview(workspace.id, sheet);
    const { change } = useExportActions(workspace.id);
    const now = sheet.columns.map((c) => c.key);
    const [columns, setColumns] = useState(now);
    const [missing, setMissing] = useState(false);
    const changed = columns.join() !== now.join();
    const save = () => {
        if (columns.length === 0) return setMissing(true);
        if (!changed) return onClose();
        change.mutate(
            { id: sheet.id, columns },
            {
                onSuccess: () => {
                    onDirty(false);
                    toast.success(t('sheets.panel.columns.saved'));
                    onClose();
                },
            },
        );
    };
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('sheets.panel.columns.title', { what: sheet.what })}</DialogTitle>
                <DialogDescription>{t('sheets.panel.columns.description')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                {blockedByError(preview) ? (
                    <ErrorState error={preview.error} onRetry={() => void preview.refetch()} />
                ) : preview.data ? (
                    <div>
                        <SheetTable
                            preview={preview.data}
                            columns={columns}
                            fixedOrder
                            onChange={(next) => {
                                setColumns(next);
                                setMissing(false);
                                onDirty(next.join() !== now.join());
                            }}
                        />
                        {missing ? <FieldError message={t('sheets.save.how.none')} /> : null}
                    </div>
                ) : (
                    <Skeleton className="igr:h-64 igr:w-full" />
                )}
                {change.isError ? (
                    <Callout tone="danger" title={t('sheets.panel.failed')}>
                        {sheetMessage(change.error) ?? t('errors.generic')}
                    </Callout>
                ) : null}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="button" onClick={save} loading={change.isPending} disabled={!preview.data}>
                    {t('common.save')}
                </Button>
            </DialogFooter>
        </>
    );
}
