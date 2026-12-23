import { LogIn, ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import type { ClientMember } from './api';
import { firstName, IMPERSONATION_IDLE_MINUTES, IMPERSONATION_MAX_HOURS, useImpersonate } from './impersonation';
import { SheetForm, WIDE } from './SheetForm';
import { reasonProblem, SUPPORT_REASON_MAX } from './supportAccess';

/**
 * «Entrar como esta persona» en la ficha del cliente (0.68.0, modulos.md M22): qué pasa al entrar, lo que no se puede hacer adentro,
 * cuánto dura y el motivo (lo ve el dueño en su registro de actividad). Al entrar, la página se carga completa como la persona.
 */
export function ImpersonateForm({ member, workspace, onCancel }: { member: ClientMember; workspace: { id: string; name: string }; onCancel: () => void }) {
    const { t } = useTranslation();
    const enter = useImpersonate();
    const [reason, setReason] = useState('');
    const [problem, setProblem] = useState<string | undefined>();
    const name = member.name || member.email;
    const submit = () => {
        const local = reasonProblem(reason);
        if (local !== null) {
            setProblem(t(`platform.support.${local}`));
            return;
        }
        setProblem(undefined);
        enter.mutate(
            { user: member.id, reason, workspace: workspace.id },
            {
                onError: (err) => {
                    const field = isApiError(err) ? err.fieldErrors.reason : undefined;
                    if (field) setProblem(field);
                    else toast.error(t('platform.impersonate.failed'), isApiError(err) ? err.message : undefined);
                },
            },
        );
    };
    return (
        <SheetForm
            title={t('platform.impersonate.title', { name })}
            hint={t('platform.impersonate.hint', { name, workspace: workspace.name })}
            action={t('platform.impersonate.go', { name: firstName(member.name, member.email) })}
            icon={<LogIn aria-hidden />}
            busy={enter.isPending || enter.isSuccess}
            onSubmit={submit}
            onCancel={onCancel}
        >
            <Callout tone="warning" icon={ShieldAlert} title={t('platform.impersonate.limitsTitle')} className={WIDE}>
                <p>{t('platform.impersonate.limits')}</p>
                <p className="igr:mt-1">{t('platform.impersonate.duration', { minutes: IMPERSONATION_IDLE_MINUTES, hours: IMPERSONATION_MAX_HOURS })}</p>
            </Callout>
            <Field className={WIDE} label={t('platform.support.reason')} hint={t('platform.support.reasonHelp')} error={problem}>
                {(field) => <Textarea {...field} rows={2} value={reason} maxLength={SUPPORT_REASON_MAX} placeholder={t('platform.impersonate.reasonPlaceholder')} onChange={(e) => setReason(e.target.value)} />}
            </Field>
        </SheetForm>
    );
}
