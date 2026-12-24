import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Link2, Megaphone, MessageCircle, RotateCw, Settings2, ShieldCheck, ShieldOff, Trash2, UserPlus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { keys, useMembers, wsPath } from '@/api/queries';
import type { IssuedInvitation, PendingInvitation, WorkspaceRole } from '@/api/types';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { RolePicker } from '@/components/RolePicker';
import { StaleLine } from '@/components/StaleLine';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tooltip } from '@/components/ui/tooltip';
import { useStatusClock } from '@/features/inbox/statusClock';
import { statusText } from '@/features/inbox/teamStatus';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { firstError, InviteDialog, ROLES } from './InviteDialog';
import { busyInvitation, invitationStatus, seatsFull, seatsLabel, steppedOut, type TeamSummary, teamSummary } from './logic';

/** El enlace nuevo de «Copiar enlace» (el anterior ya no sirve). */
function LinkDialog({ issued, onClose }: { issued: IssuedInvitation | null; onClose: () => void }) {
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

/** Una invitación pendiente o vencida: «Copiar enlace», «Reenviar» y «Revocar». */
function InvitationRow({
    inv,
    copying,
    resending,
    onCopy,
    onResend,
    onRevoke,
}: {
    inv: PendingInvitation;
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
                    <span className="igr:truncate">{inv.email}</span>
                    {status === 'soon' ? <Badge variant="secondary">{t('teamPage.invite.soon')}</Badge> : null}
                </p>
                <p className={status === 'expired' ? 'igr:text-warning' : 'igr:text-muted-foreground'}>
                    {t(`roles.${inv.role}`)} · {status === 'expired' ? t('teamPage.invite.expiredOn', { date }) : t('invitation.expires', { date })}
                </p>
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

/** Qué puede hacer cada rol, para consultarlo: al invitar y al cambiar un rol ya sale debajo de cada opción (0.84.0). */
function RolesDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('teamPage.rolesTitle')}</DialogTitle>
                    <DialogDescription>{t('teamPage.rolesDescription')}</DialogDescription>
                </DialogHeader>
                <dl className="igr:space-y-3 igr:text-support">
                    {ROLES.map((r) => (
                        <div key={r}>
                            <dt className="igr:font-medium">{t(`roles.${r}`)}</dt>
                            <dd className="igr:text-muted-foreground">{t(`roleHelp.${r}`)}</dd>
                        </div>
                    ))}
                </dl>
            </DialogContent>
        </Dialog>
    );
}

/** Los equipos de la bandeja (Ventas, Soporte…) con cuántas personas tiene cada uno y el paso a armarlos o ajustarlos. */
function InboxTeamsCard({ teams, canManage }: { teams: { name: string; count: number }[]; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <CardHeading title={t('teamPage.inboxTeams.title')} description={teams.length > 0 ? t('teamPage.inboxTeams.description') : t('teamPage.inboxTeams.none')} />
            <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:empty:hidden igr:sm:px-5 igr:sm:pb-5">
                {teams.length > 0 ? (
                    <ul className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {teams.map((team) => (
                            <li key={team.name} className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-md igr:bg-muted igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-foreground">
                                {team.name}
                                <span className="igr:text-muted-foreground igr:tabular-nums">{team.count}</span>
                            </li>
                        ))}
                    </ul>
                ) : null}
                {canManage ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/bandeja?tab=ajustes`}>
                            {t(teams.length > 0 ? 'teamPage.inboxTeams.manage' : 'teamPage.inboxTeams.create')}
                        </Link>
                    </Button>
                ) : null}
            </div>
        </Card>
    );
}

/** Solo está el dueño: a quién conviene invitar, cada sugerencia con su rol y su botón (en lugar de un dibujo genérico). */
function InviteSuggestions({ onInvite }: { onInvite: (role: WorkspaceRole) => void }) {
    const { t } = useTranslation();
    const ideas: { role: WorkspaceRole; key: string; icon: typeof MessageCircle }[] = [
        { role: 'agent', key: 'agent', icon: MessageCircle },
        { role: 'marketing', key: 'marketing', icon: Megaphone },
        { role: 'admin', key: 'admin', icon: Settings2 },
    ];
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('teamPage.aloneTitle')} description={t('teamPage.aloneDescription')} />
            <ul className={CARD_ROWS}>
                {ideas.map((idea) => (
                    <li key={idea.key} className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:sm:px-5">
                        <span className="igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-muted-foreground">
                            <idea.icon className="igr:size-4" aria-hidden />
                        </span>
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:text-support igr:font-medium">{t(`teamPage.ideas.${idea.key}`)}</p>
                            <p className="igr:text-support igr:text-muted-foreground">
                                {t(`roles.${idea.role}`)} · {t(`roleHelp.${idea.role}`)}
                            </p>
                        </div>
                        <Button size="sm" variant="soft" className="igr:shrink-0" onClick={() => onInvite(idea.role)} aria-label={t('teamPage.ideas.inviteAs', { role: t(`roles.${idea.role}`) })}>
                            <UserPlus aria-hidden />
                            <span className="igr:max-sm:sr-only">{t('teamPage.ideas.invite')}</span>
                        </Button>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

/** Quién atiende ahora y a cuántos les falta la verificación en dos pasos; cuántas personas caben ya lo dice la etiqueta de arriba. */
function TeamLine({ summary }: { summary: TeamSummary }) {
    const { t } = useTranslation();
    const missing = summary.people - summary.twoFactor;
    return (
        <>
            {summary.online > 0 ? t('teamPage.stats.onlineCount', { count: summary.online }) : t('teamPage.stats.nobodyOnline')}
            {missing > 0 ? (
                <>
                    {' · '}
                    <span className="igr:text-warning">{t('teamPage.stats.twoFactorMissing', { count: missing })}</span>
                </>
            ) : null}
        </>
    );
}

export function TeamPage() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const clock = useStatusClock();
    const qc = useQueryClient();
    const members = useMembers(workspace.id);
    const canManage = useCan('manageMembers');
    const canBill = useCan('manageBilling');
    const [params, setParams] = useSearchParams();
    const seats = members.data?.seats;
    const full = seatsFull(seats);
    const seatsText = seatsLabel(seats);
    const inviteOpen = canManage && !full && params.get('invitar') === '1';
    const setInviteOpen = (open: boolean) => {
        const p = new URLSearchParams(params);
        if (open) {
            p.set('invitar', '1');
        } else {
            p.delete('invitar');
        }
        setParams(p, { replace: true });
    };
    const base = wsPath(workspace.id);
    const refresh = () => void qc.invalidateQueries({ queryKey: keys.members(workspace.id) });

    const changeRole = useMutation({
        mutationFn: (v: { id: string; role: WorkspaceRole }) => api.patch(`${base}/members/${v.id}`, { role: v.role }),
        onSuccess: () => {
            toast.success(t('team.roleChanged'));
            refresh();
        },
        onError: (e) => {
            toast.error(t('team.cannotChange'), firstError(e, t('errors.generic')));
            refresh();
        },
    });
    const remove = useMutation({
        mutationFn: (id: string) => api.delete(`${base}/members/${id}`),
        onSuccess: () => {
            toast.info(t('team.removed'));
            refresh();
        },
        onError: (e) => toast.error(t('team.cannotChange'), firstError(e, t('errors.generic'))),
    });
    const revoke = useMutation({
        mutationFn: (id: string) => api.delete(`${base}/invitations/${id}`),
        onSuccess: refresh,
        onError: (e) => toast.error(t('team.cannotChange'), firstError(e, t('errors.generic'))),
    });
    // A9: «Copiar enlace» emite un enlace nuevo sin correo; «Reenviar» también manda el correo.
    const [issued, setIssued] = useState<IssuedInvitation | null>(null);
    const copyLink = useMutation({
        mutationFn: (v: { id: string }) => api.post<IssuedInvitation>(`${base}/invitations/${v.id}/resend`, { send_email: false }),
        onSuccess: (r) => {
            setIssued(r);
            refresh();
        },
        onError: (e) => toast.error(t('teamPage.invite.cannot'), firstError(e, t('errors.generic'))),
    });
    const resend = useMutation({
        mutationFn: (v: { id: string }) => api.post<IssuedInvitation>(`${base}/invitations/${v.id}/resend`, { send_email: true }),
        onSuccess: (r) => {
            toast.success(t('teamPage.invite.resent', { email: r.email }));
            refresh();
        },
        onError: (e) => toast.error(t('teamPage.invite.cannot'), firstError(e, t('errors.generic'))),
    });
    const [removing, setRemoving] = useState<{ id: string; name: string } | null>(null);
    const [rolesOpen, setRolesOpen] = useState(false);
    const [revoking, setRevoking] = useState<PendingInvitation | null>(null);
    // «Invitar» no propone un rol: lo elige quien invita (las sugerencias de cuando el dueño está solo sí traen el suyo).
    const [inviteRole, setInviteRole] = useState<WorkspaceRole | ''>('');
    const summary = teamSummary(members.data?.members ?? []);

    return (
        <>
            <PageHeader
                title={t('team.title')}
                description={t('team.description')}
                meta={seatsText !== null ? <Badge variant={full ? 'warning' : 'secondary'}>{t('teamPage.seats', seatsText)}</Badge> : undefined}
                actions={
                    canManage ? (
                        <Button
                            onClick={() => {
                                setInviteRole('');
                                setInviteOpen(true);
                            }}
                            disabled={full}
                        >
                            <UserPlus />
                            {t('team.invite')}
                        </Button>
                    ) : undefined
                }
            />
            {canManage && full && seats?.limit != null ? (
                <Callout
                    tone="warning"
                    className="igr:mb-4"
                    title={t('teamPage.seatsFullTitle')}
                    action={
                        canBill ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/facturacion#planes`}>{t('teamPage.seatsUpgrade')}</Link>
                            </Button>
                        ) : undefined
                    }
                >
                    {t('teamPage.seatsFull', { count: seats.limit })} {canBill ? null : t('teamPage.seatsAskOwner')}
                </Callout>
            ) : null}
            <StaleLine query={members} />
            {blockedByError(members) ? (
                <ErrorState error={members.error} onRetry={() => void members.refetch()} />
            ) : members.isPending ? (
                <div aria-busy className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_20rem]">
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                    <Skeleton className="igr:h-40 igr:rounded-xl igr:max-xl:hidden" />
                </div>
            ) : (
                <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="igr:min-w-0 igr:space-y-4">
                        {/* Las columnas dependen del ancho de la tarjeta y no de la pantalla: con «Equipos de atención» al lado, el nombre quedaba en «Dueñ…» (0.84.0). */}
                        <Card className="igr:@container igr:overflow-hidden">
                            <CardHeading
                                title={t('teamPage.stats.people')}
                                description={<TeamLine summary={summary} />}
                                action={
                                    <Button variant="ghost" size="sm" onClick={() => setRolesOpen(true)}>
                                        {t('teamPage.rolesTitle')}
                                    </Button>
                                }
                            />
                            <div
                                aria-hidden
                                className="igr:grid igr:grid-cols-[minmax(0,1fr)_8.75rem_8.75rem_6.75rem_2rem] igr:gap-3 igr:border-t igr:bg-muted/50 igr:px-5 igr:py-2 igr:text-caption igr:font-medium igr:text-muted-foreground igr:@max-[44rem]:hidden"
                            >
                                <span>{t('team.person')}</span>
                                <span>{t('team.role')}</span>
                                <span>{t('team.twoFactor')}</span>
                                <span>{t('team.lastLogin')}</span>
                                <span />
                            </div>
                            <ul aria-label={t('teamPage.listLabel')} className={CARD_ROWS}>
                                {members.data.members.map((m) => {
                                    const isSelf = m.id === me.user.id;
                                    const editable = canManage && !isSelf && (m.role !== 'owner' || workspace.role === 'owner');
                                    return (
                                        <li
                                            key={m.id}
                                            className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-accent/30 igr:sm:px-5 igr:@[44rem]:grid-cols-[minmax(0,1fr)_8.75rem_8.75rem_6.75rem_2rem] igr:@[44rem]:gap-x-3"
                                        >
                                            <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                                                <span className="igr:relative igr:shrink-0">
                                                    <Avatar name={m.name} seed={m.id} />
                                                    {m.online ? (
                                                        <span className="igr:absolute igr:-right-0.5 igr:-bottom-0.5 igr:size-3 igr:rounded-full igr:bg-success-icon igr:ring-2 igr:ring-card" title={t('teamPage.online')} />
                                                    ) : null}
                                                </span>
                                                <div className="igr:min-w-0">
                                                    <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                                        <span className="igr:truncate" title={m.name}>
                                                            {m.name}
                                                        </span>
                                                        {isSelf ? <span className="igr:shrink-0 igr:text-caption igr:font-normal igr:text-muted-foreground">({t('team.you')})</span> : null}
                                                    </p>
                                                    <p className="igr:truncate igr:text-caption igr:text-muted-foreground" title={m.email}>
                                                        {m.email}
                                                    </p>
                                                    {(m.teams ?? []).length > 0 ? (
                                                        <p className="igr:mt-1 igr:flex igr:flex-wrap igr:gap-1">
                                                            {(m.teams ?? []).map((name) => (
                                                                <span key={name} className="igr:rounded-md igr:bg-muted igr:px-1.5 igr:py-px igr:text-caption igr:font-medium igr:text-muted-foreground">
                                                                    {name}
                                                                </span>
                                                            ))}
                                                        </p>
                                                    ) : null}
                                                </div>
                                            </div>
                                            <div className="igr:@max-[44rem]:justify-self-end">
                                                {editable ? (
                                                    <RolePicker
                                                        aria-label={t('teamPage.roleOf', { name: m.name })}
                                                        className="igr:h-8 igr:w-36 igr:sm:w-40 igr:@[44rem]:w-full"
                                                        value={m.role}
                                                        options={workspace.role === 'owner' ? ROLES : ROLES.filter((r) => r !== 'owner')}
                                                        onChange={(role) => changeRole.mutate({ id: m.id, role })}
                                                    />
                                                ) : (
                                                    <span className="igr:text-support">{t(`roles.${m.role}`)}</span>
                                                )}
                                            </div>
                                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:@max-[44rem]:col-span-2 igr:@max-[44rem]:pl-12 igr:@[44rem]:contents">
                                                <span>
                                                    {m.two_factor_enabled ? (
                                                        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                                                            <ShieldCheck className="igr:size-3.5 igr:text-success-icon" aria-hidden />
                                                            {t('security.on')}
                                                        </span>
                                                    ) : (
                                                        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-warning">
                                                            <ShieldOff className="igr:size-3.5" aria-hidden />
                                                            {t('security.off')}
                                                        </span>
                                                    )}
                                                </span>
                                                <span className={cn('igr:text-caption', m.online ? 'igr:font-medium igr:text-success' : 'igr:text-muted-foreground')}>
                                                    {m.online ? t('teamPage.online') : steppedOut(m) ? statusText({ status: m.status ?? null, back_at: m.back_at ?? null, online: false }, clock) : formatRelative(m.last_login_at, workspace.locale)}
                                                </span>
                                                <span className="igr:flex igr:justify-end igr:@max-[44rem]:ml-auto">
                                                    {editable ? (
                                                        <Tooltip content={t('team.remove')}>
                                                            <Button
                                                                variant="ghost"
                                                                size="icon"
                                                                className="igr:size-8 igr:text-muted-foreground igr:hover:text-destructive"
                                                                aria-label={t('team.remove')}
                                                                onClick={() => setRemoving({ id: m.id, name: m.name })}
                                                            >
                                                                <Trash2 />
                                                            </Button>
                                                        </Tooltip>
                                                    ) : null}
                                                </span>
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        </Card>

                        {canManage && members.data.invitations.length > 0 ? (
                            <Card className="igr:overflow-hidden">
                                <CardHeading title={t('team.pending')} />
                                <ul className={CARD_ROWS}>
                                    {members.data.invitations.map((inv) => (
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
                        {canManage && !full && members.data.members.length === 1 && members.data.invitations.length === 0 ? (
                            <InviteSuggestions
                                onInvite={(role) => {
                                    setInviteRole(role);
                                    setInviteOpen(true);
                                }}
                            />
                        ) : null}
                    </div>
                    <aside className="igr:min-w-0">
                        <InboxTeamsCard teams={summary.teams} canManage={canManage} />
                    </aside>
                </div>
            )}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(o) => !o && setRemoving(null)}
                tone="danger"
                title={t('team.removeConfirm', { name: removing?.name })}
                description={t('teamPage.removeHelp')}
                confirmLabel={t('team.remove')}
                loading={remove.isPending}
                onConfirm={() => removing && remove.mutate(removing.id, { onSettled: () => setRemoving(null) })}
            />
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
            {canManage ? <InviteDialog key={inviteRole} open={inviteOpen} onOpenChange={setInviteOpen} defaultRole={inviteRole} /> : null}
            <LinkDialog issued={issued} onClose={() => setIssued(null)} />
            <RolesDialog open={rolesOpen} onOpenChange={setRolesOpen} />
        </>
    );
}
