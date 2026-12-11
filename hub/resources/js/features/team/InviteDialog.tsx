import { useMutation, useQueryClient } from '@tanstack/react-query';
import { MailPlus, UserPlus } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { keys, wsPath } from '@/api/queries';
import type { IssuedInvitation, WorkspaceRole } from '@/api/types';
import { Button } from '@/components/ui/button';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';

/*
 * Invitar a una persona al equipo (`POST invitations`): el correo y el rol y, después, el enlace por si el correo no
 * llega (A9). Lo usan Equipo y el asistente de la primera vez (A11, 0.34.0), que invita con el rol «agente».
 */

export const ROLES: WorkspaceRole[] = ['owner', 'admin', 'marketing', 'agent', 'viewer'];

export function firstError(error: unknown, fallback: string): string {
    if (isApiError(error)) {
        return Object.values(error.fieldErrors)[0] ?? (error.message !== '' ? error.message : fallback);
    }
    return fallback;
}

export function InviteDialog({ open, onOpenChange, defaultRole = 'marketing' }: { open: boolean; onOpenChange: (o: boolean) => void; defaultRole?: WorkspaceRole }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const [email, setEmail] = useState('');
    const [role, setRole] = useState<WorkspaceRole>(defaultRole);
    const [error, setError] = useState<string | undefined>();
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
        setError(undefined);
        invite.mutate(undefined, {
            onSuccess: (r) => {
                toast.success(t('team.invited', { email: email.trim() }));
                void qc.invalidateQueries({ queryKey: keys.members(workspace.id) });
                setEmail('');
                setIssued(r);
            },
            onError: (e) => setError(firstError(e, t('errors.generic'))),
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
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>{t('team.inviteTitle')}</DialogTitle>
                        <DialogDescription>{t('team.inviteDescription', { workspace: workspace.name })}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:space-y-4">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="invite-email">{t('auth.email')}</Label>
                            <Input id="invite-email" type="email" autoFocus value={email} onChange={(e) => setEmail(e.target.value)} aria-invalid={error ? true : undefined} />
                            <FieldError message={error} />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="invite-role">{t('team.role')}</Label>
                            <Select id="invite-role" value={role} onChange={(e) => setRole(e.target.value as WorkspaceRole)}>
                                {roles.map((r) => (
                                    <option key={r} value={r}>
                                        {t(`roles.${r}`)}
                                    </option>
                                ))}
                            </Select>
                            <p className="igr:text-xs igr:text-muted-foreground">{t(`roleHelp.${role}`)}</p>
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => close(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={invite.isPending} disabled={email.trim() === ''}>
                            <MailPlus />
                            {t('team.sendInvite')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
