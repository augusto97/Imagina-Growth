import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type ContactFilters, useSaveAsGroup } from '../api';
import { errorMessage } from '../errors';
import { groupFromFilters } from '../filters';

/**
 * «Guardar como grupo» (K13): los filtros de la lista se vuelven un grupo que se actualiza solo, con las mismas personas
 * que se ven. La búsqueda por nombre, correo o teléfono no se guarda (se dice antes de guardar).
 */
export function SaveAsGroupDialog({
    open,
    onOpenChange,
    filters,
    filterNames,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    filters: ContactFilters;
    /** Los filtros activos en palabras (los mismos chips de la lista). */
    filterNames: string[];
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const save = useSaveAsGroup(workspace.id);
    const [name, setName] = useState('');
    const check = groupFromFilters(filters);
    const valid = check.ok && name.trim().length >= 2;

    const submit = () =>
        save.mutate(
            { filters, name: name.trim() },
            {
                onSuccess: (r) => {
                    toast.success(t('contacts.saveGroup.done', { name: r.segment.name }));
                    onOpenChange(false);
                    void navigate(`/w/${workspace.id}/segmentos/${r.segment.id}`);
                },
            },
        );

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) save.reset();
                onOpenChange(next);
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('contacts.saveGroup.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.saveGroup.description')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (valid && !save.isPending) submit();
                    }}
                >
                    {filterNames.length > 0 ? (
                        <div className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2">
                            <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.saveGroup.conditions')}</p>
                            <ul className="igr:mt-1 igr:list-disc igr:space-y-0.5 igr:pl-5 igr:text-support">
                                {filterNames.map((n) => (
                                    <li key={n}>{n}</li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="save-group-name">{t('contacts.saveGroup.name')}</Label>
                        <Input
                            id="save-group-name"
                            autoFocus
                            value={name}
                            maxLength={160}
                            placeholder={t('contacts.saveGroup.namePlaceholder')}
                            onChange={(e) => setName(e.target.value)}
                        />
                    </div>
                    {check.search ? <p className="igr:text-caption igr:text-warning">{t('contacts.saveGroup.searchIgnored')}</p> : null}
                    <FieldError message={save.isError ? errorMessage(save.error, t) : undefined} />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending} disabled={!valid}>
                            {t('contacts.saveGroup.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
