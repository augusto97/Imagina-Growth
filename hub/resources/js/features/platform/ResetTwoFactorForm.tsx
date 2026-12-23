import { ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input, Textarea } from '@/components/ui/input';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { type ClientPerson, useResetTwoFactor } from './api';
import { SheetForm, WIDE } from './SheetForm';
import { reasonProblem, SUPPORT_REASON_MAX } from './supportAccess';

/**
 * «Restablecer verificación» en la ficha del cliente (0.81.0, modulos.md M22): para quien perdió el celular y los códigos de
 * recuperación. Le quita la verificación anterior y cierra sus sesiones, así que pide el motivo, la contraseña y un código de quien lo
 * hace.
 */
export function ResetTwoFactorForm({ person, onClose }: { person: Pick<ClientPerson, 'id' | 'name' | 'email'>; onClose: () => void }) {
    const { t } = useTranslation();
    const reset = useResetTwoFactor();
    const [reason, setReason] = useState('');
    const [password, setPassword] = useState('');
    const [code, setCode] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const name = person.name || person.email;
    const submit = () => {
        const local = reasonProblem(reason);
        if (local !== null) {
            setErrors({ reason: t(`platform.support.${local}`) });
            return;
        }
        setErrors({});
        reset.mutate(
            { user: person.id, reason: reason.trim(), password, code: code.trim() },
            {
                onSuccess: () => {
                    toast.success(t('platform.twoFactorReset.done', { name }), t('platform.twoFactorReset.doneBody'));
                    onClose();
                },
                onError: (err) => {
                    setCode('');
                    if (isApiError(err) && Object.keys(err.fieldErrors).length > 0) {
                        setErrors(err.fieldErrors);
                    } else {
                        toast.error(t('platform.twoFactorReset.failed'), isApiError(err) ? err.message : undefined);
                    }
                },
            },
        );
    };
    return (
        <SheetForm
            title={t('platform.twoFactorReset.title', { name })}
            hint={t('platform.twoFactorReset.hint')}
            action={t('platform.twoFactorReset.go')}
            tone="destructive"
            busy={reset.isPending}
            disabled={password === '' || code.trim() === ''}
            onSubmit={submit}
            onCancel={onClose}
        >
            <Callout tone="warning" icon={ShieldAlert} title={t('platform.twoFactorReset.checkTitle')} className={WIDE}>
                {t('platform.twoFactorReset.check')}
            </Callout>
            <Field className={WIDE} label={t('platform.support.reason')} hint={t('platform.support.reasonHelp')} error={errors.reason}>
                {(field) => <Textarea {...field} rows={2} value={reason} maxLength={SUPPORT_REASON_MAX} placeholder={t('platform.twoFactorReset.reasonPlaceholder')} onChange={(e) => setReason(e.target.value)} />}
            </Field>
            <Field label={t('platform.twoFactorReset.password')} error={errors.password}>
                {(field) => <Input {...field} type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />}
            </Field>
            <Field label={t('platform.twoFactorReset.code')} error={errors.code}>
                {(field) => <Input {...field} inputMode="numeric" autoComplete="one-time-code" maxLength={7} value={code} onChange={(e) => setCode(e.target.value)} />}
            </Field>
        </SheetForm>
    );
}
