import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type BusinessProfile, useBusinessProfile, useUpdateBusinessProfile } from './api';

/** Quién envía: lo que va al pie de los correos de marketing. */
export function BusinessProfileDialog({ open, onOpenChange, canManage }: { open: boolean; onOpenChange: (o: boolean) => void; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const profile = useBusinessProfile(workspace.id);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('templates.business.title')}</DialogTitle>
                    <DialogDescription>{t('templates.business.description')}</DialogDescription>
                </DialogHeader>
                <StaleLine query={profile} />
                {profile.isPending ? (
                    <Skeleton className="igr:h-60" />
                ) : blockedByError(profile) ? (
                    <ErrorState error={profile.error} onRetry={() => void profile.refetch()} />
                ) : (
                    // Se monta de nuevo al abrir: el formulario arranca con los datos guardados.
                    open && <BusinessProfileForm initial={profile.data} canManage={canManage} onDone={() => onOpenChange(false)} />
                )}
            </DialogContent>
        </Dialog>
    );
}

const PROFILE_FIELDS = ['name', 'address', 'contact', 'whatsapp', 'logo_url'] as const;

function BusinessProfileForm({ initial, canManage, onDone }: { initial: BusinessProfile; canManage: boolean; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateBusinessProfile(workspace.id);
    const [form, setForm] = useState<BusinessProfile>(initial);
    const errors = isApiError(update.error) ? update.error.fieldErrors : {};

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                update.mutate(form, {
                    onSuccess: () => {
                        toast.success(t('templates.business.saved'));
                        onDone();
                    },
                    onError: (e) => {
                        if (!isApiError(e) || Object.keys(e.fieldErrors).length === 0) toast.error(errorMessage(e, t));
                    },
                });
            }}
        >
            <div className="igr:space-y-4">
                {PROFILE_FIELDS.map((f) => (
                    <Field key={f} label={t(`templates.business.fields.${f}`)} error={errors[f]}>
                        {(field) => <Input {...field} value={form[f]} onChange={(e) => setForm({ ...form, [f]: e.target.value })} disabled={!canManage} placeholder={t(`templates.business.placeholders.${f}`)} />}
                    </Field>
                ))}
                {!canManage && <p className="igr:text-support igr:text-muted-foreground">{t('templates.business.readOnly')}</p>}
            </div>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onDone}>
                    {canManage ? t('common.cancel') : t('common.close')}
                </Button>
                {canManage && (
                    <Button type="submit" loading={update.isPending}>
                        {t('common.save')}
                    </Button>
                )}
            </DialogFooter>
        </form>
    );
}
