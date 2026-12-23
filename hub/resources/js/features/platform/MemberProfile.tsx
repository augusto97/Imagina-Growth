import { KeyRound, LogIn, ScanFace, UserX } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { RolePicker } from '@/components/RolePicker';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { isProfile, PROFILES } from './accessProfiles';
import { type ClientMember, type ClientPerson, useMemberProfile, useReviewAccess, useRevokeClientInvitation } from './api';
import { canImpersonate, firstName } from './impersonation';

/** Lo que se hace con una persona desde la ficha y pide llenar algo antes: la ficha cambia a su formulario. */
export type PersonAction = 'impersonate' | 'reset' | 'review';

function useFail() {
    const { t } = useTranslation();
    return (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
}

/**
 * Una persona de un negocio del cliente: quién es, su perfil (se cambia aquí, 0.67.1) y lo demás en su menú. Sacarla se confirma;
 * entrar como ella, restablecer su verificación o dejarla como cuenta para revisor abren su formulario en la misma ficha.
 */
export function MemberRow({ account, workspace, member, onAct }: { account: string; workspace: string; member: ClientMember; onAct: (action: PersonAction) => void }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const change = useMemberProfile();
    const review = useReviewAccess();
    const fail = useFail();
    const [removing, setRemoving] = useState(false);
    const name = member.name || member.email;
    const save = (role: string | null) =>
        change.mutate(
            { account, workspace, user: member.id, role },
            {
                onSuccess: () => {
                    setRemoving(false);
                    toast.success(role === null ? t('platform.clients.profile.removed', { name }) : t('platform.clients.profile.changed', { name, role: t(`platform.clients.roles.${role}`) }));
                },
                onError: fail,
            },
        );
    const stopReview = () => review.mutate({ user: member.id, days: null }, { onSuccess: () => toast.success(t('platform.clients.review.removed', { name })), onError: fail });

    return (
        <li className="igr:flex igr:items-start igr:gap-3">
            <Avatar name={name} seed={member.id} size="sm" className="igr:mt-0.5" />
            <div className="igr:min-w-0 igr:flex-1 igr:sm:flex igr:sm:items-center igr:sm:gap-3">
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:truncate igr:font-medium">{name}</p>
                    {member.name ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{member.email}</p> : null}
                    {member.review_until ? (
                        <Badge variant="warning" className="igr:mt-1">
                            {t('platform.clients.review.badge', { date: formatDate(member.review_until, locale) })}
                        </Badge>
                    ) : null}
                </div>
                <RolePicker
                    aria-label={t('platform.clients.profile.changeFor', { name })}
                    size="sm"
                    value={isProfile(member.role) ? member.role : ''}
                    options={PROFILES}
                    disabled={change.isPending}
                    onChange={save}
                    className="igr:max-sm:mt-1.5"
                />
            </div>
            <MoreMenu size="sm" label={t('platform.clients.moreFor', { name })}>
                {canImpersonate(member) ? (
                    <DropdownMenuItem onSelect={() => onAct('impersonate')}>
                        <LogIn />
                        {t('platform.impersonate.button', { name: firstName(member.name, member.email) })}
                    </DropdownMenuItem>
                ) : null}
                {member.can_reset_two_factor ? (
                    <DropdownMenuItem onSelect={() => onAct('reset')}>
                        <KeyRound />
                        {t('platform.twoFactorReset.button')}
                    </DropdownMenuItem>
                ) : null}
                {member.can_review ? (
                    <DropdownMenuItem disabled={review.isPending} onSelect={() => (member.review_until ? stopReview() : onAct('review'))}>
                        <ScanFace />
                        {t(member.review_until ? 'platform.clients.review.remove' : 'platform.clients.review.open')}
                    </DropdownMenuItem>
                ) : null}
                <DropdownMenuItem onSelect={() => setRemoving(true)}>
                    <UserX />
                    {t('platform.clients.profile.confirmRemove')}
                </DropdownMenuItem>
            </MoreMenu>
            <ConfirmDialog
                open={removing}
                onOpenChange={setRemoving}
                tone="danger"
                title={t('platform.clients.profile.removeTitle', { name })}
                description={t('platform.clients.profile.removeHelp')}
                confirmLabel={t('platform.clients.profile.confirmRemove')}
                loading={change.isPending}
                onConfirm={() => save(null)}
            />
        </li>
    );
}

/** Una persona de la agencia (no de un negocio): solo se le puede restablecer la verificación. */
export function AgencyPersonRow({ person, onReset }: { person: ClientPerson; onReset: () => void }) {
    const { t } = useTranslation();
    const name = person.name || person.email;
    return (
        <li className="igr:flex igr:items-center igr:gap-3">
            <Avatar name={name} seed={person.id} size="sm" />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:font-medium">{name}</p>
                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">
                    {t(`platform.clients.accountRoles.${person.role}`)}
                    {person.name ? ` · ${person.email}` : ''}
                </p>
            </div>
            {person.can_reset_two_factor ? (
                <MoreMenu size="sm" label={t('platform.clients.moreFor', { name })}>
                    <DropdownMenuItem onSelect={onReset}>
                        <KeyRound />
                        {t('platform.twoFactorReset.button')}
                    </DropdownMenuItem>
                </MoreMenu>
            ) : null}
        </li>
    );
}

/** Alguien invitado que no ha entrado: con «Anular», el enlace que recibió deja de servir (0.67.1). */
export function InvitationRow({ account, invitation: i }: { account: string; invitation: { id: string; email: string; role: string } }) {
    const { t } = useTranslation();
    const revoke = useRevokeClientInvitation();
    const fail = useFail();
    const [asking, setAsking] = useState(false);
    return (
        <li className="igr:flex igr:items-center igr:gap-3">
            <Avatar name={i.email} size="sm" className="igr:opacity-70" />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate">{i.email}</p>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {t(`platform.clients.roles.${i.role}`)} · {t('platform.clients.pending')}
                </p>
            </div>
            <Button size="sm" variant="ghost" aria-label={t('platform.clients.profile.revokeFor', { email: i.email })} onClick={() => setAsking(true)}>
                {t('platform.clients.profile.revoke')}
            </Button>
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                tone="danger"
                title={t('platform.clients.profile.revokeTitle', { email: i.email })}
                description={t('platform.clients.profile.revokeHelp')}
                confirmLabel={t('platform.clients.profile.revokeAction')}
                loading={revoke.isPending}
                onConfirm={() =>
                    revoke.mutate(
                        { account, invitation: i.id },
                        { onSuccess: () => toast.success(t('platform.clients.profile.revoked', { email: i.email })), onError: fail, onSettled: () => setAsking(false) },
                    )
                }
            />
        </li>
    );
}
