import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Select } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { PickedFile } from './picker';
import { usePickSheet } from './usePickSheet';

/** «Elegir otra hoja» para seguir guardando (0.90.0): una de las que ya se usan aquí u otra de su Google. */
export function OtherFileDialog({ open, files, picker, saving, onClose, onChoose }: { open: boolean; files: PickedFile[]; picker: boolean; saving: boolean; onClose: () => void; onChoose: (fileId: string) => void }) {
    return (
        <Dialog open={open} onOpenChange={(next) => (next ? undefined : onClose())}>
            <DialogContent className="igr:max-w-md" dirty={false}>
                <Choose files={files} picker={picker} saving={saving} onClose={onClose} onChoose={onChoose} />
            </DialogContent>
        </Dialog>
    );
}

function Choose({ files, picker, saving, onClose, onChoose }: { files: PickedFile[]; picker: boolean; saving: boolean; onClose: () => void; onChoose: (fileId: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pick, picking } = usePickSheet(workspace.id);
    const [found, setFound] = useState<PickedFile | null>(null);
    const all = found && !files.some((f) => f.id === found.id) ? [found, ...files] : files;
    const [chosen, setChosen] = useState<string | null>(null);
    const id = chosen ?? all[0]?.id ?? null;
    const search = async () => {
        const file = await pick();
        if (!file) return;
        setFound(file);
        setChosen(file.id);
    };
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('sheets.panel.other.title')}</DialogTitle>
                <DialogDescription>{t('sheets.panel.other.description')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-3">
                {all.length > 0 ? (
                    <Field label={t('sheets.file')}>
                        {(field) => (
                            <Select {...field} value={id ?? ''} onChange={(e) => setChosen(e.target.value)}>
                                {all.map((f) => (
                                    <option key={f.id} value={f.id}>
                                        {f.name}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                ) : null}
                {picker ? (
                    <Button type="button" variant="outline" onClick={() => void search()} loading={picking}>
                        {t(found ? 'sheets.picker.again' : 'sheets.picker.open')}
                    </Button>
                ) : null}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="button" onClick={() => (id ? onChoose(id) : undefined)} disabled={id === null} loading={saving}>
                    {t('sheets.panel.other.action')}
                </Button>
            </DialogFooter>
        </>
    );
}
