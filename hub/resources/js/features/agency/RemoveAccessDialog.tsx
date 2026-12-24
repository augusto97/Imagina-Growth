import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CheckLine } from '@/features/team/CheckLine';
import { firstError } from '@/features/team/InviteDialog';
import { listOf } from '@/features/team/logic';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type AgencyTeamAccount, type AgencyTeamPerson, useAgencyTeamChanged, useRemoveAgencyPerson } from './api';

/**
 * «Quitar acceso» (0.87.0): dice cuántos negocios deja de ver, en cuáles sigue por ser de su equipo (con la opción de que salga también de
 * esos, menos de donde es la única persona dueña) y lo que no se apaga solo: las claves de la API que creó.
 */
export function RemoveAccessDialog({ account, person, self, onClose }: { account: AgencyTeamAccount; person: AgencyTeamPerson; self: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const remove = useRemoveAgencyPerson(workspace.id);
    const changed = useAgencyTeamChanged(workspace.id);
    const [teams, setTeams] = useState(false);
    const names = (list: readonly string[]) => listOf(list, workspace.locale);
    const canLeave = person.teams.filter((team) => !team.only_owner).map((team) => team.name);
    const onlyOwner = person.teams.filter((team) => team.only_owner).map((team) => team.name);
    const loses = account.businesses - person.teams.length;
    const pending = account.invitations.filter((inv) => inv.by === person.id).length;
    const who = self ? 'self' : 'other';

    const confirm = () =>
        remove.mutate(
            { account: account.id, person: person.id, teams: teams && canLeave.length > 0, self },
            {
                onSuccess: ({ left, stays }) => {
                    const more = [
                        left.length > 0 ? t(`agency.team.remove.${who}.left`, { places: names(left) }) : null,
                        stays.length > 0 ? t(`agency.team.remove.${who}.stays`, { places: names(stays.map((s) => s.name)) }) : null,
                    ].filter(Boolean);
                    toast.success(t(`agency.team.remove.${who}.done`, { name: person.name }), more.length > 0 ? more.join(' ') : undefined);
                    if (self) void changed(true);
                    onClose();
                },
                onError: (e) => {
                    toast.error(t('team.cannotChange'), firstError(e, t('errors.generic')));
                    onClose();
                },
            },
        );

    return (
        <ConfirmDialog
            open
            onOpenChange={(open) => !open && onClose()}
            tone="danger"
            title={t(`agency.team.remove.${who}.title`, { name: person.name })}
            description={loses > 0 ? `${t(`agency.team.remove.${who}.loses`, { count: loses })} ${t(`agency.team.remove.${who}.work`)}` : t(`agency.team.remove.${who}.losesNone`)}
            confirmLabel={t(`agency.team.remove.${who}.action`)}
            loading={remove.isPending}
            onConfirm={confirm}
        >
            <div className="igr:space-y-3 igr:text-support igr:empty:hidden">
                {canLeave.length > 0 ? (
                    <CheckLine
                        checked={teams}
                        onChange={setTeams}
                        title={t(`agency.team.remove.${who}.teams`, { places: names(canLeave) })}
                        help={t(teams ? 'agency.team.remove.teamsOn' : `agency.team.remove.${who}.teamsOff`)}
                    />
                ) : null}
                {onlyOwner.length > 0 ? <Fact>{t(`agency.team.remove.${who}.onlyOwner`, { places: names(onlyOwner) })}</Fact> : null}
                {pending > 0 ? <Fact>{t(`agency.team.remove.${who}.invitations`, { count: pending })}</Fact> : null}
                {person.keys.length > 0 ? (
                    <Fact>
                        {t(`agency.team.remove.${who}.keys`)}{' '}
                        {person.keys.map((key, i) => (
                            <span key={key.id}>
                                {i > 0 ? ', ' : null}
                                <Link to={`/w/${key.id}/integraciones?tab=tokens`} className="igr:font-medium igr:text-primary igr:hover:underline">
                                    {t('agency.team.remove.keysAt', { business: key.business, count: key.count })}
                                </Link>
                            </span>
                        ))}
                        .
                    </Fact>
                ) : null}
            </div>
        </ConfirmDialog>
    );
}

/** Algo más que pasa con la salida, en su renglón. */
function Fact({ children }: { children: ReactNode }) {
    return <p className="igr:text-muted-foreground">{children}</p>;
}
