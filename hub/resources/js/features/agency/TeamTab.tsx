import { ShieldCheck, ShieldOff, TriangleAlert, UserPlus } from 'lucide-react';
import { type ReactNode, useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { AgencyRole } from '@/api/types';
import { ProfilePicker } from '@/components/RolePicker';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { InvitationsCard } from '@/features/team/Invitations';
import { firstError } from '@/features/team/InviteDialog';
import { anyOf, listOf } from '@/features/team/logic';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { AddAgencyPersonDialog } from './AddAgencyPersonDialog';
import { type AgencyTeamAccount, type AgencyTeamPerson, agencyTeamPath, useAgencyTeam, useAgencyTeamChanged, useChangeAgencyRole, useKeepAgencyPerson } from './api';
import { RemoveAccessDialog } from './RemoveAccessDialog';
import { AGENCY_ROLES, teamGroups } from './team';

/*
 * Agencia → Equipo (M22, 0.87.0): quién entra a los negocios de todos los clientes. Es aparte del equipo de cada negocio: antes no había
 * dónde verlo ni quitarlo, y a quien se quitaba de un equipo le quedaban abiertos todos los clientes.
 */
export function TeamTab() {
    const { workspace } = useWorkspace();
    const team = useAgencyTeam(workspace.id);
    if (blockedByError(team)) {
        return <ErrorState error={team.error} onRetry={() => void team.refetch()} />;
    }
    if (team.isPending) {
        return <Skeleton className="igr:h-72 igr:rounded-xl" />;
    }
    return (
        <div className="igr:space-y-6">
            <StaleLine query={team} />
            {team.data.accounts.map((account) => (
                <AccountTeam key={account.id} account={account} named={team.data.accounts.length > 1} />
            ))}
        </div>
    );
}

function AccountTeam({ account, named }: { account: AgencyTeamAccount; named: boolean }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const changed = useAgencyTeamChanged(workspace.id);
    const [adding, setAdding] = useState(false);
    const [removing, setRemoving] = useState<AgencyTeamPerson | null>(null);
    /** A quién se le acaba de cambiar algo: su fila pasa a otro grupo y el foco va con ella. */
    const [moved, setMoved] = useState<string | null>(null);
    const { gone, ...byRole } = teamGroups(account.people);
    const row = (person: AgencyTeamPerson) => (
        <PersonRow key={person.id} account={account} person={person} moved={moved === person.id} onMove={() => setMoved(person.id)} onRemove={() => setRemoving(person)} />
    );
    return (
        <div className="igr:space-y-4">
            <Card className="igr:overflow-hidden">
                <CardHeading
                    title={named ? t('agency.team.titleOf', { agency: account.name }) : t('agency.team.title')}
                    description={
                        <>
                            <p>{t('agency.team.help')}</p>
                            {account.can_manage ? null : (
                                <p className="igr:mt-1 igr:text-foreground">
                                    {account.owners.length > 0 ? t('agency.team.readOnly', { owners: anyOf(account.owners, workspace.locale) }) : t('agency.team.noOwner', { agency: account.name })}
                                </p>
                            )}
                        </>
                    }
                    action={
                        account.can_manage ? (
                            <Button size="sm" onClick={() => setAdding(true)}>
                                <UserPlus aria-hidden />
                                {t('agency.team.add')}
                            </Button>
                        ) : undefined
                    }
                />
                {gone.length > 0 ? (
                    <Group tone="warning" title={t('agency.team.gone.title', { count: gone.length })} help={t(account.can_manage ? 'agency.team.gone.help' : 'agency.team.gone.helpReadOnly', { count: gone.length })}>
                        {gone.map(row)}
                    </Group>
                ) : null}
                {AGENCY_ROLES.map((role) => (
                    <Group key={role} title={t(`agency.team.roles.${role}`)} help={t(`agency.team.roleHelp.${role}`)}>
                        {byRole[role].length > 0 ? byRole[role].map(row) : <li className="igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('agency.team.nobody')}</li>}
                    </Group>
                ))}
            </Card>
            <InvitationsCard
                items={account.invitations.map((inv) => ({ ...inv, role: t(`agency.team.roles.${inv.role}`), note: t('agency.team.invitedTo', { business: inv.business }) }))}
                path={`${agencyTeamPath(workspace.id)}/invitations`}
                onChanged={() => void changed()}
            />
            {adding ? <AddAgencyPersonDialog account={account} onClose={() => setAdding(false)} /> : null}
            {removing !== null ? <RemoveAccessDialog account={account} person={removing} self={removing.id === me.user.id} onClose={() => setRemoving(null)} /> : null}
        </div>
    );
}

/** Las personas de un perfil, con lo que puede hacer; o las que hay que decidir, en ámbar. */
function Group({ title, help, tone, children }: { title: string; help: string; tone?: 'warning'; children: ReactNode }) {
    const id = useId();
    return (
        <section aria-labelledby={id}>
            <div className={cn('igr:border-t igr:px-4 igr:py-2.5 igr:sm:px-5', tone === 'warning' ? 'igr:border-warning-line igr:bg-warning-soft' : 'igr:bg-muted/50')}>
                <h3 id={id} className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-semibold">
                    {tone === 'warning' ? <TriangleAlert className="igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden /> : null}
                    {title}
                </h3>
                <p className="igr:text-caption igr:text-muted-foreground">{help}</p>
            </div>
            <ul className="igr:divide-y igr:border-t">{children}</ul>
        </section>
    );
}

function PersonRow({
    account,
    person,
    moved,
    onMove,
    onRemove,
}: {
    account: AgencyTeamAccount;
    person: AgencyTeamPerson;
    /** Es a quien se le acaba de cambiar algo. */
    moved: boolean;
    onMove: () => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const self = person.id === me.user.id;
    const changeRole = useChangeAgencyRole(workspace.id);
    const keep = useKeepAgencyPerson(workspace.id);
    const changed = useAgencyTeamChanged(workspace.id);
    const controls = useRef<HTMLDivElement>(null);
    // La fila se dibuja otra vez en su nuevo grupo: sin esto el teclado volvía al comienzo de la página. Si algo más ya tomó el foco, se deja.
    useEffect(() => {
        if (moved && (document.activeElement === null || document.activeElement === document.body)) controls.current?.querySelector('button')?.focus({ preventScroll: true });
    }, [moved]);
    const done = (title: string) => {
        toast.success(title);
        onMove();
        void changed();
    };
    const failed = (e: unknown) => {
        toast.error(t('team.cannotChange'), firstError(e, t('errors.generic')));
        void changed();
    };
    const pick = (role: AgencyRole) =>
        changeRole.mutate(
            { account: account.id, person: person.id, role },
            { onSuccess: () => done(t('agency.team.roleChanged', { name: person.name, role: t(`agency.team.roles.${role}`) })), onError: failed },
        );
    const letIn = () =>
        keep.mutate(
            { account: account.id, person: person.id },
            { onSuccess: () => done(self ? t('agency.team.gone.keptSelf') : t('agency.team.gone.kept', { name: person.name })), onError: failed },
        );
    const Shield = person.two_factor_enabled ? ShieldCheck : ShieldOff;
    const picks = !self && person.removed === null;
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2.5 igr:px-4 igr:py-3 igr:sm:px-5">
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-72 igr:items-start igr:gap-3">
                <Avatar name={person.name} seed={person.id} />
                <div className="igr:min-w-0 igr:text-support">
                    <p className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-1 igr:font-medium">
                        <span className="igr:min-w-0 igr:break-words">{person.name}</span>
                        {self ? <span className="igr:text-caption igr:font-normal igr:text-muted-foreground">({t('team.you')})</span> : null}
                        {person.removed !== null ? <Badge variant="secondary">{t(`agency.team.roles.${person.role}`)}</Badge> : null}
                    </p>
                    <p className="igr:truncate igr:text-caption igr:text-muted-foreground" title={person.email}>
                        {person.email}
                    </p>
                    {person.removed !== null ? (
                        <p className="igr:mt-1">
                            {t(self ? 'agency.team.gone.self' : person.removed.by_you ? 'agency.team.gone.byYou' : 'agency.team.gone.byOther', {
                                business: person.removed.business,
                                date: formatDate(person.removed.at, workspace.locale, workspace.timezone),
                            })}
                        </p>
                    ) : null}
                    <p className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-0.5 igr:text-caption igr:text-muted-foreground">
                        <span className={cn('igr:inline-flex igr:items-center igr:gap-1', !person.two_factor_enabled && 'igr:text-warning')}>
                            <Shield className={cn('igr:size-3.5', person.two_factor_enabled && 'igr:text-success-icon')} aria-hidden />
                            {t(person.two_factor_enabled ? 'agency.team.twoFactorOn' : 'agency.team.twoFactorOff')}
                        </span>
                        <span>{person.last_login_at === null ? t('agency.team.neverIn') : t('agency.team.lastIn', { when: formatRelative(person.last_login_at, workspace.locale) })}</span>
                        {person.teams.length > 0 ? <span>{t('agency.team.inTeams', { places: listOf(person.teams.map((team) => team.name), workspace.locale) })}</span> : null}
                    </p>
                    {self && person.only_owner && account.can_manage ? <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('agency.team.onlyOwner')}</p> : null}
                </div>
            </div>
            {account.can_manage && (!person.only_owner || person.removed !== null) ? (
                // En el celular el perfil y «Quitar acceso» van en un renglón, a todo el ancho; los demás botones, debajo del nombre.
                <div ref={controls} className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:max-sm:w-full', !picks && 'igr:max-sm:pl-12')}>
                    {picks ? (
                        <ProfilePicker
                            aria-label={t('agency.team.roleOf', { name: person.name })}
                            className="igr:h-8 igr:w-48 igr:max-sm:w-auto igr:max-sm:flex-1"
                            value={person.role}
                            options={AGENCY_ROLES.map((role) => ({ value: role, label: t(`agency.team.roles.${role}`), help: t(`agency.team.roleHelp.${role}`) }))}
                            onChange={pick}
                        />
                    ) : null}
                    {person.only_owner ? null : self ? (
                        <Button size="sm" variant="ghost" onClick={onRemove}>
                            {t('agency.team.remove.self.action')}
                        </Button>
                    ) : (
                        <Button size="sm" variant={person.removed !== null ? 'outline' : 'ghost'} aria-label={t('agency.team.remove.other.actionOf', { name: person.name })} onClick={onRemove}>
                            {t('agency.team.remove.other.action')}
                        </Button>
                    )}
                    {person.removed !== null ? (
                        <Button size="sm" variant="ghost" loading={keep.isPending} onClick={letIn}>
                            {t(self ? 'agency.team.gone.keepSelf' : 'agency.team.gone.keep')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
        </li>
    );
}
