import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { AgencyRole } from '@/api/types';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { firstError } from '@/features/team/InviteDialog';
import { listOf } from '@/features/team/logic';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type AddAgencyResult, type AgencyTeamAccount, useAddAgencyPerson, useAgencyTeamChanged } from './api';
import { AGENCY_ROLES } from './team';

/** Lo que respondió el hub y se muestra en lugar del formulario; quien ya entra solo cierra el diálogo. */
type Answer = Extract<AddAgencyResult, { status: 'invited' | 'confirm' }>;

/**
 * «Agregar a alguien» a la agencia (0.87.0): su correo y su perfil. Nunca una lista de donde escoger: ahí saldrían los dueños de los clientes, y
 * un toque equivocado les abriría los negocios de los demás. Por lo mismo, a quien solo es del equipo de un cliente se le pregunta antes.
 */
export function AddAgencyPersonDialog({ account, onClose }: { account: AgencyTeamAccount; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddAgencyPerson(workspace.id);
    const changed = useAgencyTeamChanged(workspace.id);
    const [email, setEmail] = useState('');
    const [role, setRole] = useState<AgencyRole | ''>('');
    const [errors, setErrors] = useState<{ email?: string | undefined; role?: string | undefined }>({});
    const [answer, setAnswer] = useState<Answer | null>(null);

    const send = (confirm: boolean) => {
        if (role === '') return;
        add.mutate(
            { account_id: account.id, email: email.trim(), role, ...(confirm ? { confirm: true } : {}) },
            {
                onSuccess: (r) => {
                    if (r.status !== 'confirm') void changed();
                    if (r.status === 'added') {
                        toast.success(t('agency.team.added', { name: r.name }));
                        onClose();
                    } else {
                        setAnswer(r);
                    }
                },
                onError: (e) => {
                    setAnswer(null);
                    setErrors({ email: firstError(e, t('errors.generic')) });
                },
            },
        );
    };
    const submit = (event: SyntheticEvent) => {
        event.preventDefault();
        const missing = { email: email.trim() === '' ? t('teamPage.invite.emailMissing') : undefined, role: role === '' ? t('teamPage.invite.roleMissing') : undefined };
        setErrors(missing);
        if (missing.email === undefined && missing.role === undefined) send(false);
    };

    if (answer?.status === 'invited') {
        return (
            <Dialog open onOpenChange={(open) => !open && onClose()}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('teamPage.invite.linkTitle')}</DialogTitle>
                        <DialogDescription>{t('agency.team.invited', { email: email.trim(), business: answer.business })}</DialogDescription>
                    </DialogHeader>
                    <CopyField label={t('teamPage.invite.linkLabel')} value={answer.invite_url} />
                    <DialogFooter>
                        <Button type="button" onClick={onClose}>
                            {t('teamPage.invite.done')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    }
    if (answer?.status === 'confirm') {
        return (
            <Dialog open onOpenChange={(open) => !open && onClose()}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('agency.team.confirm.title', { name: answer.name })}</DialogTitle>
                        <DialogDescription>{t('agency.team.confirm.body', { places: listOf(answer.teams, workspace.locale) })}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="ghost" autoFocus onClick={() => setAnswer(null)}>
                            {t('common.back')}
                        </Button>
                        <Button type="button" loading={add.isPending} onClick={() => send(true)}>
                            {t('agency.team.confirm.yes')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} noValidate>
                    <DialogHeader>
                        <DialogTitle>{t('agency.team.add')}</DialogTitle>
                        <DialogDescription>{t('agency.team.addHelp')}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:space-y-4">
                        <Field
                            id="agency-person-email"
                            label={t('auth.email')}
                            error={errors.email}
                            hint={account.invite_to !== null ? t('agency.team.addTo', { business: account.invite_to }) : t('agency.team.addNowhere')}
                        >
                            {(field) => <Input {...field} type="email" autoFocus value={email} onChange={(e) => setEmail(e.target.value)} />}
                        </Field>
                        <div className="igr:space-y-2">
                            <p id="agency-person-role-label" className="igr:text-support igr:font-medium">
                                {t('agency.team.profile')}
                            </p>
                            <div id="agency-person-role" role="radiogroup" tabIndex={-1} aria-labelledby="agency-person-role-label" className="igr:grid igr:gap-2 igr:rounded-xl">
                                {AGENCY_ROLES.map((r) => (
                                    <ChoiceCard
                                        key={r}
                                        name="agency-person-role"
                                        size="sm"
                                        value={r}
                                        checked={role === r}
                                        onChange={() => {
                                            setRole(r);
                                            setErrors((e) => ({ ...e, role: undefined }));
                                        }}
                                        title={t(`agency.team.roles.${r}`)}
                                        description={t(`agency.team.roleHelp.${r}`)}
                                    />
                                ))}
                            </div>
                            <FieldError htmlFor="agency-person-role" message={errors.role} />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={add.isPending}>
                            {t('agency.team.addAction')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
