import { BookmarkPlus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast, useToasts } from '@/stores/toast';
import { useSaveAsTemplate } from './api';

/*
 * «Guardar como plantilla» (0.62.0): el mensaje de la campaña queda también en Plantillas, con un nombre, para usarlo
 * en otras campañas. Es una copia: lo que se cambie después en la campaña no la toca. Antes de copiar se guarda lo que
 * haya sin guardar en el editor (`beforeSave`).
 */
export function SaveAsTemplateDialog({
    open,
    onOpenChange,
    templateId,
    defaultName,
    beforeSave,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** El mensaje de la campaña (`tpl_…`). */
    templateId: string;
    defaultName: string;
    beforeSave?: () => Promise<unknown>;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-md">{open ? <SaveAsForm templateId={templateId} defaultName={defaultName} beforeSave={beforeSave} onDone={() => onOpenChange(false)} /> : null}</DialogContent>
        </Dialog>
    );
}

function SaveAsForm({ templateId, defaultName, beforeSave, onDone }: { templateId: string; defaultName: string; beforeSave?: (() => Promise<unknown>) | undefined; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const save = useSaveAsTemplate(workspace.id);
    const [name, setName] = useState(defaultName);
    const [saving, setSaving] = useState(false);
    const nameError = isApiError(save.error) ? save.error.fieldErrors.name : undefined;

    const submit = async () => {
        if (name.trim() === '') return;
        setSaving(true);
        try {
            await beforeSave?.();
            const tpl = await save.mutateAsync({ id: templateId, name: name.trim() });
            onDone();
            useToasts.getState().push({
                title: t('campaigns.saveAsTemplate.saved', { name: tpl.name }),
                tone: 'success',
                action: { label: t('campaigns.saveAsTemplate.open'), onClick: () => void navigate(`/w/${workspace.id}/plantillas/${tpl.id}`) },
            });
        } catch (error) {
            // Lo del nombre va debajo del campo; lo demás (guardar el editor, el servidor) en un aviso.
            if (!(isApiError(error) && error.fieldErrors.name !== undefined)) toast.error(errorMessage(error, t));
        } finally {
            setSaving(false);
        }
    };

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                void submit();
            }}
        >
            <DialogHeader>
                <DialogTitle className="igr:flex igr:items-center igr:gap-2">
                    <BookmarkPlus className="igr:size-5 igr:text-primary" aria-hidden />
                    {t('campaigns.saveAsTemplate.title')}
                </DialogTitle>
                <DialogDescription>{t('campaigns.saveAsTemplate.help')}</DialogDescription>
            </DialogHeader>
            <div className="igr:my-4">
                <Label htmlFor="save-as-name">{t('campaigns.saveAsTemplate.name')}</Label>
                <Input id="save-as-name" className="igr:mt-1" value={name} maxLength={160} autoFocus onChange={(e) => setName(e.target.value)} aria-invalid={nameError !== undefined} />
                <FieldError message={nameError} />
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onDone}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={saving} disabled={name.trim() === '' || saving}>
                    {t('campaigns.saveAsTemplate.confirm')}
                </Button>
            </DialogFooter>
        </form>
    );
}
