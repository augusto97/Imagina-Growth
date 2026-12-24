import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';

/** Lo mismo que admite el servidor. */
const MAX = 1000;

/** «Pedir un cambio» (0.94.0): qué quiere cambiar, con sus palabras. Sin decir cuál no se manda: nadie sabría qué hacer. */
export function AskChangeDialog({ name, who, loading, error, onSend, onClose }: { name: string | null; who: string | null; loading: boolean; error?: string | undefined; onSend: (comment: string) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const [text, setText] = useState('');
    const [tried, setTried] = useState(false);
    const missing = text.trim().length < 2;
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        setTried(true);
        if (!missing) onSend(text.trim());
    };
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <form onSubmit={submit} noValidate>
                    <DialogHeader>
                        <DialogTitle>{t('approvals.page.change')}</DialogTitle>
                        <DialogDescription>
                            {name ? `«${name}». ` : null}
                            {who ? t('approvals.page.changeHelp', { name: who }) : t('approvals.page.changeHelpAnyone')}
                        </DialogDescription>
                    </DialogHeader>
                    <Field label={t('approvals.page.changeLabel')} error={tried && missing ? t('approvals.page.changeMissing') : error}>
                        {(field) => <Textarea {...field} autoFocus rows={4} maxLength={MAX} value={text} placeholder={t('approvals.page.changeExample')} onChange={(e) => setText(e.target.value)} />}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={loading}>
                            {t('approvals.page.changeSend')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
