import { useMutation, useQueryClient } from '@tanstack/react-query';
import { ArrowRight, Link2, Megaphone, MessageCircle, RotateCw, Settings2, ShieldCheck, ShieldOff, Trash2, UserPlus, UsersRound } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { keys, useMembers, wsPath } from '@/api/queries';
import type { IssuedInvitation, PendingInvitation, WorkspaceRole } from '@/api/types';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tooltip } from '@/components/ui/tooltip';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { firstError, InviteDialog, ROLES } from './InviteDialog';
import { busyInvitation, invitationStatus, isRevoking, seatsFull, seatsLabel, teamSummary } from './logic';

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
    revoking,
    onCopy,
    onResend,
    onRevoke,
}: {
    inv: PendingInvitation;
    copying: boolean;
    resending: boolean;
    revoking: boolean;
    onCopy: () => void;
    onResend: () => void;
    onRevoke: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const status = invitationStatus(inv);
    const date = formatDate(inv.expires_at, workspace.locale, workspace.timezone);
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:py-2.5 igr:text-[13px]">
            <span className="igr:min-w-0 igr:flex-1 igr:truncate">{inv.email}</span>
            <Badge variant="outline">{t(`roles.${inv.role}`)}</Badge>
            {status === 'expired' ? (
                <Badge variant="warning">{t('teamPage.invite.expired')}</Badge>
            ) : status === 'soon' ? (
                <Badge variant="secondary">{t('teamPage.invite.soon')}</Badge>
            ) : null}
            <span className="igr:text-xs igr:text-muted-foreground">
                {status === 'expired' ? t('teamPage.invite.expiredOn', { date }) : t('invitation.expires', { date })}
            </span>
            <div className="igr:flex igr:items-center igr:gap-1">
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
                <Button variant="ghost" size="sm" loading={revoking} onClick={onRevoke}>
                    {t('team.revoke')}
                </Button>
            </div>
        </li>
    );
}

/** Qué puede hacer cada rol, en palabras (para elegir bien antes de invitar): compacto, en la columna de la derecha. */
function RolesCard() {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeader className="igr:pb-3">
                <CardTitle className="igr:text-body">{t('teamPage.rolesTitle')}</CardTitle>
                <CardDescription>{t('teamPage.rolesDescription')}</CardDescription>
            </CardHeader>
            <CardContent>
                <dl className="igr:divide-y igr:divide-border/70 igr:rounded-lg igr:bg-muted/50">
                    {ROLES.map((r) => (
                        <div key={r} className="igr:px-3 igr:py-2.5">
                            <dt>
                                <Badge variant={r === 'owner' ? 'brand' : 'secondary'}>{t(`roles.${r}`)}</Badge>
                            </dt>
                            <dd className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t(`roleHelp.${r}`)}</dd>
                        </div>
                    ))}
                </dl>
            </CardContent>
        </Card>
    );
}

/** Los equipos de la bandeja (Ventas, Soporte…) con cuántas personas tiene cada uno y el paso a armarlos o ajustarlos. */
function InboxTeamsCard({ teams, canManage }: { teams: { name: string; count: number }[]; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <CardHeader className="igr:pb-3">
                <CardTitle className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                    <UsersRound className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                    {t('teamPage.inboxTeams.title')}
                </CardTitle>
                <CardDescription>{teams.length > 0 ? t('teamPage.inboxTeams.description') : t('teamPage.inboxTeams.none')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {teams.length > 0 ? (
                    <ul className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {teams.map((team) => (
                            <li key={team.name} className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-full igr:bg-muted igr:px-2.5 igr:py-1 igr:text-caption igr:font-medium igr:text-foreground">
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
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                ) : null}
            </CardContent>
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
            <div className="igr:px-4 igr:pt-4 igr:pb-3 igr:sm:px-5">
                <h2 className="igr:text-body igr:font-semibold">{t('teamPage.aloneTitle')}</h2>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('teamPage.aloneDescription')}</p>
            </div>
            <ul className="igr:divide-y igr:divide-border/70 igr:border-t">
                {ideas.map((idea) => (
                    <li key={idea.key} className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:sm:px-5">
                        <span className="igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-muted-foreground">
                            <idea.icon className="igr:size-4" aria-hidden />
                        </span>
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:text-support igr:font-medium">{t(`teamPage.ideas.${idea.key}`)}</p>
                            <p className="igr:text-caption igr:text-muted-foreground">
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

export function TeamPage() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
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
    // El rol que propone «Invitar» (las sugerencias de cuando el dueño está solo eligen el suyo).
    const [inviteRole, setInviteRole] = useState<WorkspaceRole>('marketing');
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
                                setInviteRole('marketing');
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
            {members.isError ? (
                <ErrorState error={members.error} onRetry={() => void members.refetch()} />
            ) : members.isPending ? (
                <div aria-busy className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="igr:space-y-4">
                        <Skeleton className="igr:h-[74px] igr:rounded-xl" />
                        <Skeleton className="igr:h-56 igr:rounded-xl" />
                    </div>
                    <Skeleton className="igr:h-72 igr:rounded-xl igr:max-xl:hidden" />
                </div>
            ) : (
                <div className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="igr:min-w-0 igr:space-y-4">
                        {/* Las cifras del equipo en una franja: cuántas personas, quién atiende ahora y la verificación en dos pasos. */}
                        <dl className="igr:grid igr:grid-cols-3 igr:divide-x igr:divide-border/70 igr:rounded-xl igr:border igr:bg-card igr:py-3 igr:shadow-xs">
                            <div className="igr:min-w-0 igr:px-4">
                                <dt className="igr:text-caption igr:leading-tight igr:text-muted-foreground">{t('teamPage.stats.people')}</dt>
                                <dd className="igr:mt-0.5 igr:text-section igr:font-semibold igr:tabular-nums">
                                    {summary.people}
                                    {seatsText !== null ? <span className="igr:ml-1 igr:text-caption igr:font-normal igr:text-muted-foreground">/ {seatsText.limit}</span> : null}
                                </dd>
                            </div>
                            <div className="igr:min-w-0 igr:px-4">
                                <dt className="igr:text-caption igr:leading-tight igr:text-muted-foreground">{t('teamPage.stats.online')}</dt>
                                <dd className="igr:mt-0.5 igr:flex igr:items-center igr:gap-1.5 igr:text-section igr:font-semibold igr:tabular-nums">
                                    <span aria-hidden className={cn('igr:size-2 igr:rounded-full', summary.online > 0 ? 'igr:bg-success' : 'igr:bg-muted-foreground/40')} />
                                    {summary.online}
                                </dd>
                            </div>
                            <div className="igr:min-w-0 igr:px-4">
                                <dt className="igr:text-caption igr:leading-tight igr:text-muted-foreground">{t('teamPage.stats.twoFactor')}</dt>
                                <dd className={cn('igr:mt-0.5 igr:text-section igr:font-semibold igr:tabular-nums', summary.twoFactor < summary.people && 'igr:text-warning')}>
                                    {summary.twoFactor}
                                    <span className="igr:ml-1 igr:text-caption igr:font-normal igr:text-muted-foreground">/ {summary.people}</span>
                                </dd>
                            </div>
                        </dl>

                        <Card className="igr:overflow-hidden">
                            <div
                                aria-hidden
                                className="igr:grid igr:grid-cols-[minmax(0,1fr)_10rem_9rem_8rem_2.25rem] igr:gap-4 igr:border-b igr:bg-muted/50 igr:px-5 igr:py-2 igr:text-caption igr:font-medium igr:text-muted-foreground igr:max-lg:hidden"
                            >
                                <span>{t('team.person')}</span>
                                <span>{t('team.role')}</span>
                                <span>{t('team.twoFactor')}</span>
                                <span>{t('team.lastLogin')}</span>
                                <span />
                            </div>
                            <ul aria-label={t('teamPage.listLabel')} className="igr:divide-y igr:divide-border/70">
                                {members.data.members.map((m) => {
                                    const isSelf = m.id === me.user.id;
                                    const editable = canManage && !isSelf && (m.role !== 'owner' || workspace.role === 'owner');
                                    return (
                                        <li
                                            key={m.id}
                                            className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-accent/30 igr:sm:px-5 igr:lg:grid-cols-[minmax(0,1fr)_10rem_9rem_8rem_2.25rem]"
                                        >
                                            <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                                                <span className="igr:relative igr:shrink-0">
                                                    <Avatar name={m.name} seed={m.id} />
                                                    {m.online ? (
                                                        <span className="igr:absolute igr:-right-0.5 igr:-bottom-0.5 igr:size-3 igr:rounded-full igr:bg-success igr:ring-2 igr:ring-card" title={t('teamPage.online')} />
                                                    ) : null}
                                                </span>
                                                <div className="igr:min-w-0">
                                                    <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                                        <span className="igr:truncate">{m.name}</span>
                                                        {isSelf ? <span className="igr:shrink-0 igr:text-caption igr:font-normal igr:text-muted-foreground">({t('team.you')})</span> : null}
                                                    </p>
                                                    <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{m.email}</p>
                                                    {(m.teams ?? []).length > 0 ? (
                                                        <p className="igr:mt-1 igr:flex igr:flex-wrap igr:gap-1">
                                                            {(m.teams ?? []).map((name) => (
                                                                <span key={name} className="igr:rounded-md igr:bg-muted igr:px-1.5 igr:py-px igr:text-[11px] igr:font-medium igr:text-muted-foreground">
                                                                    {name}
                                                                </span>
                                                            ))}
                                                        </p>
                                                    ) : null}
                                                </div>
                                            </div>
                                            <div className="igr:max-lg:justify-self-end">
                                                {editable ? (
                                                    <Select
                                                        aria-label={t('teamPage.roleOf', { name: m.name })}
                                                        className="igr:h-8 igr:w-32 igr:sm:w-40 igr:lg:w-full"
                                                        value={m.role}
                                                        onChange={(e) => changeRole.mutate({ id: m.id, role: e.target.value as WorkspaceRole })}
                                                    >
                                                        {(workspace.role === 'owner' ? ROLES : ROLES.filter((r) => r !== 'owner')).map((r) => (
                                                            <option key={r} value={r}>
                                                                {t(`roles.${r}`)}
                                                            </option>
                                                        ))}
                                                    </Select>
                                                ) : (
                                                    <Badge variant={m.role === 'owner' ? 'brand' : 'secondary'}>{t(`roles.${m.role}`)}</Badge>
                                                )}
                                            </div>
                                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:max-lg:col-span-2 igr:max-lg:pl-12 igr:lg:contents">
                                                <span>
                                                    {m.two_factor_enabled ? (
                                                        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-success">
                                                            <ShieldCheck className="igr:size-3.5" aria-hidden />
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
                                                    {m.online ? t('teamPage.online') : formatRelative(m.last_login_at, workspace.locale)}
                                                </span>
                                                <span className="igr:flex igr:justify-end igr:max-lg:ml-auto">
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
                            <Card>
                                <CardHeader className="igr:pb-1">
                                    <CardTitle className="igr:text-body">
                                        {t('team.pending')}
                                        <span className="igr:ml-2 igr:text-caption igr:font-normal igr:text-muted-foreground igr:tabular-nums">{members.data.invitations.length}</span>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <ul className="igr:divide-y igr:divide-border/70">
                                        {members.data.invitations.map((inv) => (
                                            <InvitationRow
                                                key={inv.id}
                                                inv={inv}
                                                copying={busyInvitation(copyLink.isPending, copyLink.variables, inv.id)}
                                                resending={busyInvitation(resend.isPending, resend.variables, inv.id)}
                                                revoking={isRevoking(revoke.isPending, revoke.variables, inv.id)}
                                                onCopy={() => copyLink.mutate({ id: inv.id })}
                                                onResend={() => resend.mutate({ id: inv.id })}
                                                onRevoke={() => revoke.mutate(inv.id)}
                                            />
                                        ))}
                                    </ul>
                                </CardContent>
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
                    <aside className="igr:min-w-0 igr:space-y-4">
                        <InboxTeamsCard teams={summary.teams} canManage={canManage} />
                        <RolesCard />
                    </aside>
                </div>
            )}
            <Dialog open={removing !== null} onOpenChange={(o) => !o && setRemoving(null)}>
                <DialogContent className="igr:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('team.removeConfirm', { name: removing?.name ?? '' })}</DialogTitle>
                        <DialogDescription>{t('teamPage.removeHelp')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRemoving(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            variant="destructive"
                            loading={remove.isPending}
                            onClick={() => removing && remove.mutate(removing.id, { onSettled: () => setRemoving(null) })}
                        >
                            {t('team.remove')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {canManage ? <InviteDialog key={inviteRole} open={inviteOpen} onOpenChange={setInviteOpen} defaultRole={inviteRole} /> : null}
            <LinkDialog issued={issued} onClose={() => setIssued(null)} />
        </>
    );
}
