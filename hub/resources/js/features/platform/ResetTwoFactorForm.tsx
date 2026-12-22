import { KeyRound, ShieldAlert } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DialogFooter } from '@/components/ui/dialog';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { type ClientPerson, useResetTwoFactor } from './api';
import { reasonProblem, SUPPORT_REASON_MAX } from './supportAccess';

/*
 * «Restablecer verificación» en la ficha del cliente (0.81.0, modulos.md M22): para quien perdió el celular y los códigos
 * de recuperación. Le quita la verificación anterior y cierra sus sesiones, así que pide el motivo, la contraseña y un
 * código de quien lo hace.
 */

type Person = Pick<ClientPerson, 'id' | 'name' | 'email'>;

export function ResetTwoFactorButton({ person, onClick }: { person: Person; onClick: () => void }) {
    const { t } = useTranslation();
    return (
        <Button size="sm" variant="ghost" onClick={onClick} aria-label={t('platform.twoFactorReset.buttonLabel', { name: person.name || person.email })}>
            <KeyRound aria-hidden />
            {t('platform.twoFactorReset.button')}
        </Button>
    );
}

export function ResetTwoFactorForm({ person, onClose }: { person: Person; onClose: () => void }) {
    const { t } = useTranslation();
    const reset = useResetTwoFactor();
    const [reason, setReason] = useState('');
    const [password, setPassword] = useState('');
    const [code, setCode] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const name = person.name || person.email;
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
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
        <form onSubmit={submit} className="igr:space-y-3 igr:py-2" noValidate>
            <div className="igr:space-y-1">
                <p className="igr:text-sm igr:font-medium">{t('platform.twoFactorReset.title', { name })}</p>
                <p className="igr:text-sm igr:text-muted-foreground">{t('platform.twoFactorReset.hint')}</p>
            </div>
            <Callout tone="warning" icon={ShieldAlert} title={t('platform.twoFactorReset.checkTitle')}>
                {t('platform.twoFactorReset.check')}
            </Callout>
            <div className="igr:space-y-1.5">
                <Label htmlFor="reset-2fa-reason">{t('platform.support.reason')}</Label>
                <Textarea
                    id="reset-2fa-reason"
                    rows={2}
                    value={reason}
                    maxLength={SUPPORT_REASON_MAX}
                    placeholder={t('platform.twoFactorReset.reasonPlaceholder')}
                    aria-invalid={errors.reason ? true : undefined}
                    aria-describedby="reset-2fa-reason-help"
                    onChange={(e) => setReason(e.target.value)}
                />
                <p id="reset-2fa-reason-help" className="igr:text-xs igr:text-muted-foreground">
                    {t('platform.support.reasonHelp')}
                </p>
                <FieldError message={errors.reason} />
            </div>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <div className="igr:space-y-1.5">
                    <Label htmlFor="reset-2fa-password">{t('platform.twoFactorReset.password')}</Label>
                    <Input
                        id="reset-2fa-password"
                        type="password"
                        autoComplete="current-password"
                        value={password}
                        aria-invalid={errors.password ? true : undefined}
                        onChange={(e) => setPassword(e.target.value)}
                    />
                    <FieldError message={errors.password} />
                </div>
                <div className="igr:space-y-1.5">
                    <Label htmlFor="reset-2fa-code">{t('platform.twoFactorReset.code')}</Label>
                    <Input
                        id="reset-2fa-code"
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        maxLength={7}
                        value={code}
                        aria-invalid={errors.code ? true : undefined}
                        onChange={(e) => setCode(e.target.value)}
                    />
                    <FieldError message={errors.code} />
                </div>
            </div>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" variant="destructive" loading={reset.isPending} disabled={password === '' || code.trim() === ''}>
                    {t('platform.twoFactorReset.go')}
                </Button>
            </DialogFooter>
        </form>
    );
}
