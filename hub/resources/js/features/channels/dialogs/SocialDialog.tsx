import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useConnectSocial } from '../api';
import { ManualSteps } from '../ManualSteps';
import { fieldError } from '../shared';

const STEPS = ['ids', 'user', 'token'] as const;

/**
 * Messenger o Instagram Direct a mano (M11, Fase 5), cuando la conexión con un clic no sirve: el ID de la página y el token de
 * un usuario del sistema, con los pasos para sacarlos. La cuenta de Instagram sale de la página si no se escribe (0.84.0).
 */
export function SocialDialog({ kind, open, onClose }: { kind: 'messenger' | 'instagram'; open: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectSocial(workspace.id, kind);
    const [form, setForm] = useState({ page_id: '', ig_user_id: '', page_access_token: '' });
    const fields = kind === 'instagram' ? (['page_id', 'ig_user_id', 'page_access_token'] as const) : (['page_id', 'page_access_token'] as const);

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        connect.mutate(
            { page_id: form.page_id, page_access_token: form.page_access_token, ig_user_id: kind === 'instagram' && form.ig_user_id !== '' ? form.ig_user_id : undefined },
            {
                onSuccess: (r) => {
                    toast.success(t('channels.toast.connected'));
                    if (r.data.last_error) toast.info(r.data.last_error);
                    setForm({ page_id: '', ig_user_id: '', page_access_token: '' });
                    onClose();
                },
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t(`channels.social.${kind}.title`)}</DialogTitle>
                    <DialogDescription>{t(`channels.social.${kind}.description`)}</DialogDescription>
                </DialogHeader>
                <form id={`igr-${kind}-form`} onSubmit={submit} className="igr:grid igr:gap-4">
                    <ManualSteps title={t('channels.wa.manualStepsTitle')} steps={STEPS.map((step) => t(`channels.social.${kind}.steps.${step}`))} />
                    {fields.map((field) => (
                        <div key={field} className="igr:space-y-1.5">
                            <Label htmlFor={`${kind}-${field}`}>{t(`channels.social.fields.${field}`)}</Label>
                            <Input
                                id={`${kind}-${field}`}
                                type={field === 'page_access_token' ? 'password' : 'text'}
                                inputMode={field === 'page_access_token' ? undefined : 'numeric'}
                                autoComplete="off"
                                required={field !== 'ig_user_id'}
                                aria-describedby={field === 'page_id' ? undefined : `${kind}-${field}-help`}
                                value={form[field]}
                                onChange={(e) => setForm({ ...form, [field]: e.target.value.trim() })}
                            />
                            <FieldError message={fieldError(connect.error, field)} />
                            {field === 'page_id' ? null : (
                                <p id={`${kind}-${field}-help`} className="igr:text-caption igr:text-muted-foreground">
                                    {t(field === 'ig_user_id' ? 'channels.social.optional' : 'channels.social.tokenHelp')}
                                </p>
                            )}
                        </div>
                    ))}
                    <p className="igr:text-caption igr:text-pretty igr:text-muted-foreground">{t(`channels.social.${kind}.rules`)}</p>
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={`igr-${kind}-form`} loading={connect.isPending}>
                        {t('channels.wa.connect')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
