import { useMutation } from '@tanstack/react-query';
import { Link2, RotateCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { IssuedInvitation } from '@/api/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Tooltip } from '@/components/ui/tooltip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { firstError } from './InviteDialog';
import { busyInvitation, invitationStatus } from './logic';

type Issued = Pick<IssuedInvitation, 'email' | 'invite_url'>;

/** Una invitación pendiente o vencida, con las palabras de la pantalla que la muestra. */
export interface InvitationItem {
    id: string;
    email: string;
    expires_at: string;
    expired?: boolean;
    /** Con qué perfil entra. */
    role: string;
    /** Algo más que conviene saber de ella. */
    note?: string | undefined;
}

/** El enlace nuevo de «Copiar enlace» (el anterior ya no sirve). */
function LinkDialog({ issued, onClose }: { issued: Issued | null; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={issued !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('teamPage.invite.linkNewTitle', { email: issued?.email ?? '' })}</DialogTitle>
                    <DialogDescription>{t('teamPage.invite.linkNewHelp', { email: issued?.email ?? '' })}</DialogDescription>
                </DialogHeader>
                {issued !== null ? <CopyField label={t('teamPage.invite.linkLabel')} value={issued.invite_url} /> : null}
                <DialogFooter>
                    <Button type="button" onClick={onClose}>
                        {t('teamPage.invite.done')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function InvitationRow({
    inv,
    copying,
    resending,
    onCopy,
    onResend,
    onRevoke,
}: {
    inv: InvitationItem;
    copying: boolean;
    resending: boolean;
    onCopy: () => void;
    onResend: () => void;
    onRevoke: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const status = invitationStatus(inv);
    const date = formatDate(inv.expires_at, workspace.locale, workspace.timezone);
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-2 igr:font-medium">
                    <span className="igr:truncate" title={inv.email}>
                        {inv.email}
                    </span>
                    {status === 'soon' ? <Badge variant="secondary">{t('teamPage.invite.soon')}</Badge> : null}
                </p>
                <p className={status === 'expired' ? 'igr:text-warning' : 'igr:text-muted-foreground'}>
                    {inv.role} · {status === 'expired' ? t('teamPage.invite.expiredOn', { date }) : t('invitation.expires', { date })}
                </p>
                {inv.note ? <p className="igr:text-caption igr:text-muted-foreground">{inv.note}</p> : null}
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1">
                <Tooltip content={t('teamPage.invite.copyHelp')}>
                    <Button variant="ghost" size="sm" loading={copying} onClick={onCopy}>
                        <Link2 />
                        {t('teamPage.invite.copyLink')}
                    </Button>
                </Tooltip>
                <Tooltip content={t('teamPage.invite.resendHelp')}>
                    <Button variant="ghost" size="sm" loading={resending} onClick={onResend}>
                        <RotateCw />
                        {t('teamPage.invite.resend')}
                    </Button>
                </Tooltip>
                <Button variant="ghost" size="sm" onClick={onRevoke}>
                    {t('team.revoke')}
                </Button>
            </div>
        </li>
    );
}

/**
 * Las invitaciones que nadie ha aceptado, con «Copiar enlace» (uno nuevo, sin correo), «Reenviar» (otro correo) y «Revocar» (A9). Las usan
 * Equipo y Agencia → Equipo (0.87.0): `path` es de dónde cuelgan en la API (`{path}/{id}` y `{path}/{id}/resend`).
 */
export function InvitationsCard({ items, path, onChanged }: { items: InvitationItem[]; path: string; onChanged: () => void }) {
    const { t } = useTranslation();
    const [issued, setIssued] = useState<Issued | null>(null);
    const [revoking, setRevoking] = useState<InvitationItem | null>(null);
    const again = (id: string, sendEmail: boolean) => api.post<Issued>(`${path}/${id}/resend`, { send_email: sendEmail });
    const copyLink = useMutation({
        mutationFn: (v: { id: string }) => again(v.id, false),
        onSuccess: (r) => {
            setIssued(r);
            onChanged();
        },
        onError: (e) => toast.error(t('teamPage.invite.cannot'), firstError(e, t('errors.generic'))),
    });
    const resend = useMutation({
        mutationFn: (v: { id: string }) => again(v.id, true),
        onSuccess: (r) => {
            toast.success(t('teamPage.invite.resent', { email: r.email }));
            onChanged();
        },
        onError: (e) => toast.error(t('teamPage.invite.cannot'), firstError(e, t('errors.generic'))),
    });
    const revoke = useMutation({
        mutationFn: (id: string) => api.delete(`${path}/${id}`),
        onSuccess: onChanged,
        onError: (e) => toast.error(t('team.cannotChange'), firstError(e, t('errors.generic'))),
    });
    return (
        <>
            {items.length > 0 ? (
                <Card className="igr:overflow-hidden">
                    <CardHeading title={t('team.pending')} />
                    <ul className={CARD_ROWS}>
                        {items.map((inv) => (
                            <InvitationRow
                                key={inv.id}
                                inv={inv}
                                copying={busyInvitation(copyLink.isPending, copyLink.variables, inv.id)}
                                resending={busyInvitation(resend.isPending, resend.variables, inv.id)}
                                onCopy={() => copyLink.mutate({ id: inv.id })}
                                onResend={() => resend.mutate({ id: inv.id })}
                                onRevoke={() => setRevoking(inv)}
                            />
                        ))}
                    </ul>
                </Card>
            ) : null}
            <ConfirmDialog
                open={revoking !== null}
                onOpenChange={(o) => !o && setRevoking(null)}
                tone="danger"
                title={t('team.revokeTitle', { email: revoking?.email })}
                description={t('team.revokeHelp')}
                confirmLabel={t('team.revokeAction')}
                loading={revoke.isPending}
                onConfirm={() => revoking && revoke.mutate(revoking.id, { onSettled: () => setRevoking(null) })}
            />
            <LinkDialog issued={issued} onClose={() => setIssued(null)} />
        </>
    );
}
