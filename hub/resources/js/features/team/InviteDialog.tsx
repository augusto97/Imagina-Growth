import { useMutation, useQueryClient } from '@tanstack/react-query';
import { MailPlus, UserPlus } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { keys, wsPath } from '@/api/queries';
import type { IssuedInvitation, WorkspaceRole } from '@/api/types';
import { Button } from '@/components/ui/button';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { RolePicker } from '@/components/RolePicker';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';

/*
 * Invitar a una persona al equipo (`POST invitations`): el correo y el rol y, después, el enlace por si el correo no
 * llega (A9). Lo usan Equipo y el asistente de la primera vez (A11, 0.34.0), que invita con el rol «agente». Sin un rol
 * propuesto (`defaultRole`), lo elige quien invita: con uno ya puesto se invitaba a alguien con permisos que nadie miró (0.84.0).
 */

export const ROLES: WorkspaceRole[] = ['owner', 'admin', 'marketing', 'agent', 'viewer'];

export function firstError(error: unknown, fallback: string): string {
    if (isApiError(error)) {
        return Object.values(error.fieldErrors)[0] ?? (error.message !== '' ? error.message : fallback);
    }
    return fallback;
}

export function InviteDialog({ open, onOpenChange, defaultRole = '' }: { open: boolean; onOpenChange: (o: boolean) => void; defaultRole?: WorkspaceRole | '' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const [email, setEmail] = useState('');
    const [role, setRole] = useState<WorkspaceRole | ''>(defaultRole);
    const [errors, setErrors] = useState<{ email?: string | undefined; role?: string | undefined }>({});
    // A9: después de invitar se muestra el enlace, por si el correo no llega.
    const [issued, setIssued] = useState<IssuedInvitation | null>(null);
    const invite = useMutation({ mutationFn: () => api.post<IssuedInvitation>(`${wsPath(workspace.id)}/invitations`, { email: email.trim(), role }) });
    const roles = workspace.role === 'owner' ? ROLES : ROLES.filter((r) => r !== 'owner');
    const close = (o: boolean) => {
        if (!o) setIssued(null);
        onOpenChange(o);
    };

    const submit = (event: SyntheticEvent) => {
        event.preventDefault();
        const missing = { email: email.trim() === '' ? t('teamPage.invite.emailMissing') : undefined, role: role === '' ? t('teamPage.invite.roleMissing') : undefined };
        setErrors(missing);
        if (missing.email !== undefined || missing.role !== undefined) return;
        invite.mutate(undefined, {
            onSuccess: (r) => {
                toast.success(t('team.invited', { email: email.trim() }));
                void qc.invalidateQueries({ queryKey: keys.members(workspace.id) });
                setEmail('');
                setIssued(r);
            },
            onError: (e) => setErrors({ email: firstError(e, t('errors.generic')) }),
        });
    };

    if (issued !== null) {
        return (
            <Dialog open={open} onOpenChange={close}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('teamPage.invite.linkTitle')}</DialogTitle>
                        <DialogDescription>{t('teamPage.invite.linkSent', { email: issued.email })}</DialogDescription>
                    </DialogHeader>
                    <CopyField label={t('teamPage.invite.linkLabel')} value={issued.invite_url} />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setIssued(null)}>
                            <UserPlus />
                            {t('teamPage.invite.another')}
                        </Button>
                        <Button type="button" onClick={() => close(false)}>
                            {t('teamPage.invite.done')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    }

    return (
        <Dialog open={open} onOpenChange={close}>
            <DialogContent>
                <form onSubmit={submit} noValidate>
                    <DialogHeader>
                        <DialogTitle>{t('team.inviteTitle')}</DialogTitle>
                        <DialogDescription>{t('team.inviteDescription', { workspace: workspace.name })}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:space-y-4">
                        <Field id="invite-email" label={t('auth.email')} error={errors.email}>
                            {(field) => <Input {...field} type="email" autoFocus value={email} onChange={(e) => setEmail(e.target.value)} />}
                        </Field>
                        <Field id="invite-role" label={t('team.role')} error={errors.role} hint={role === '' ? null : t(`roleHelp.${role}`)}>
                            {({ 'aria-invalid': invalid = false, ...field }) => (
                                <RolePicker
                                    {...field}
                                    invalid={invalid}
                                    value={role}
                                    options={roles}
                                    onChange={(next) => {
                                        setRole(next);
                                        setErrors((e) => ({ ...e, role: undefined }));
                                    }}
                                />
                            )}
                        </Field>
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => close(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={invite.isPending}>
                            <MailPlus />
                            {t('team.sendInvite')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
