import { LogIn, ShieldAlert } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DialogFooter } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import type { ClientMember } from './api';
import { firstName, IMPERSONATION_IDLE_MINUTES, IMPERSONATION_MAX_HOURS, useImpersonate } from './impersonation';
import { reasonProblem, SUPPORT_REASON_MAX } from './supportAccess';

/*
 * «Entrar como esta persona» en la ficha del cliente (0.68.0, modulos.md M22): qué pasa al entrar, lo que no se puede
 * hacer adentro, cuánto dura y el motivo (lo ve el dueño en su registro de actividad). Al entrar, la página se carga
 * completa como la persona.
 */

/** El botón de cada persona en la ficha: «Entrar como Mayerli». */
export function ImpersonateButton({ member, onClick }: { member: ClientMember; onClick: () => void }) {
    const { t } = useTranslation();
    return (
        <Button size="sm" variant="outline" onClick={onClick} aria-label={t('platform.impersonate.buttonLabel', { name: member.name || member.email })}>
            <LogIn aria-hidden />
            {t('platform.impersonate.button', { name: firstName(member.name, member.email) })}
        </Button>
    );
}

export function ImpersonateForm({
    member,
    workspace,
    onCancel,
}: {
    member: ClientMember;
    workspace: { id: string; name: string };
    onCancel: () => void;
}) {
    const { t } = useTranslation();
    const enter = useImpersonate();
    const [reason, setReason] = useState('');
    const [problem, setProblem] = useState<string | null>(null);
    const name = member.name || member.email;
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        const local = reasonProblem(reason);
        if (local !== null) {
            setProblem(t(`platform.support.${local}`));
            return;
        }
        setProblem(null);
        enter.mutate(
            { user: member.id, reason, workspace: workspace.id },
            {
                onError: (err) => {
                    const field = isApiError(err) ? err.fieldErrors.reason : undefined;
                    if (field) {
                        setProblem(field);
                    } else {
                        toast.error(t('platform.impersonate.failed'), isApiError(err) ? err.message : undefined);
                    }
                },
            },
        );
    };
    return (
        <form onSubmit={submit} className="igr:space-y-3 igr:py-2" noValidate>
            <div className="igr:space-y-1">
                <p className="igr:text-sm igr:font-medium">{t('platform.impersonate.title', { name })}</p>
                <p className="igr:text-sm igr:text-muted-foreground">{t('platform.impersonate.hint', { name, workspace: workspace.name })}</p>
            </div>
            <Callout tone="warning" icon={ShieldAlert} title={t('platform.impersonate.limitsTitle')}>
                <p>{t('platform.impersonate.limits')}</p>
                <p className="igr:mt-1 igr:text-muted-foreground">
                    {t('platform.impersonate.duration', { minutes: IMPERSONATION_IDLE_MINUTES, hours: IMPERSONATION_MAX_HOURS })}
                </p>
            </Callout>
            <div className="igr:space-y-1.5">
                <Label htmlFor="impersonate-reason">{t('platform.support.reason')}</Label>
                <Textarea
                    id="impersonate-reason"
                    rows={2}
                    value={reason}
                    maxLength={SUPPORT_REASON_MAX}
                    placeholder={t('platform.impersonate.reasonPlaceholder')}
                    aria-invalid={problem !== null}
                    aria-describedby="impersonate-reason-help"
                    onChange={(e) => setReason(e.target.value)}
                />
                <p id="impersonate-reason-help" className="igr:text-xs igr:text-muted-foreground">
                    {t('platform.support.reasonHelp')}
                </p>
                {problem && <p className="igr:text-xs igr:text-destructive">{problem}</p>}
            </div>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={enter.isPending || enter.isSuccess}>
                    <LogIn aria-hidden />
                    {t('platform.impersonate.go', { name: firstName(member.name, member.email) })}
                </Button>
            </DialogFooter>
        </form>
    );
}
