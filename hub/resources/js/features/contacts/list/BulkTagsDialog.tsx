import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ContactSelection, useBulkTags } from '../api';
import { errorMessage } from '../errors';
import { splitTags } from '../labels';

/** Pone o quita etiquetas a las personas elegidas (0.78.0). `known` son las que se ven en la página, para elegirlas al escribir. */
export function BulkTagsDialog({
    open,
    onOpenChange,
    selection,
    count,
    known,
    onDone,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    selection: ContactSelection;
    count: number;
    known: string[];
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useBulkTags(workspace.id);
    const [mode, setMode] = useState<'add' | 'remove'>('add');
    const [text, setText] = useState('');
    const id = useId();
    const tags = splitTags(text);
    const formatted = formatNumber(count, workspace.locale);

    const submit = () =>
        save.mutate(
            { selection, [mode]: tags },
            {
                onSuccess: (r) => {
                    toast.success(
                        t('contacts.bulkTags.done', { count: r.changed, formatted: formatNumber(r.changed, workspace.locale) }),
                        r.full > 0 ? t('contacts.bulkTags.full', { count: r.full, formatted: formatNumber(r.full, workspace.locale) }) : undefined,
                    );
                    onDone();
                    onOpenChange(false);
                },
            },
        );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('contacts.bulkTags.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.bulkTags.description', { count, formatted })}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (tags.length > 0 && !save.isPending) {
                            submit();
                        }
                    }}
                >
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:sr-only">{t('contacts.bulkTags.what')}</legend>
                        {(['add', 'remove'] as const).map((m) => (
                            <label key={m} className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                                <input type="radio" name={`${id}-mode`} className="igr:accent-primary" checked={mode === m} onChange={() => setMode(m)} />
                                {t(`contacts.bulkTags.${m}`)}
                            </label>
                        ))}
                    </fieldset>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${id}-tags`}>{t('contacts.bulkTags.tags')}</Label>
                        <Input
                            id={`${id}-tags`}
                            autoFocus
                            autoComplete="off"
                            list={`${id}-known`}
                            value={text}
                            maxLength={400}
                            placeholder={t('contacts.bulkTags.placeholder')}
                            onChange={(e) => setText(e.target.value)}
                        />
                        <datalist id={`${id}-known`}>
                            {known.map((tag) => (
                                <option key={tag} value={tag} />
                            ))}
                        </datalist>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.bulkTags.help')}</p>
                    </div>
                    <FieldError message={save.isError ? errorMessage(save.error, t) : undefined} />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending} disabled={tags.length === 0}>
                            {t(mode === 'add' ? 'contacts.bulkTags.submitAdd' : 'contacts.bulkTags.submitRemove')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
