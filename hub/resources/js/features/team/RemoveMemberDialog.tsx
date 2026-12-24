import { useTranslation } from 'react-i18next';
import type { Member, MembersResponse } from '@/api/types';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { CheckLine } from './CheckLine';
import { anyOf, listOf } from './logic';

/**
 * «Quitar del equipo». A quien además entra a los negocios de todos los clientes por la agencia (0.87.0) eso no se lo quita salir del equipo:
 * el dueño de la agencia decide las dos cosas aquí mismo (`also`, encendida); quien no lo es sabe que va a seguir entrando y a quién pedírselo.
 */
export function RemoveMemberDialog({
    member,
    agency,
    also,
    onAlso,
    loading,
    onClose,
    onConfirm,
}: {
    member: Member | null;
    agency: MembersResponse['agency'];
    /** Que tampoco entre a los negocios de los clientes. */
    also: boolean;
    onAlso: (also: boolean) => void;
    loading: boolean;
    onClose: () => void;
    onConfirm: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const access = member?.agency != null && agency != null ? agency : null;
    const stays = access !== null && !(access.can_remove && also);
    const places = member?.also_in ?? [];
    return (
        <ConfirmDialog
            open={member !== null}
            onOpenChange={(o) => !o && onClose()}
            tone="danger"
            title={t('team.removeConfirm', { name: member?.name })}
            description={`${t(stays ? 'teamPage.agency.removeHelp' : 'teamPage.removeHelp')} ${t('teamPage.removeWork')}`}
            confirmLabel={t('team.remove')}
            loading={loading}
            onConfirm={onConfirm}
        >
            {access === null ? null : access.can_remove ? (
                <CheckLine
                    checked={also}
                    onChange={onAlso}
                    title={t('teamPage.agency.also')}
                    help={
                        also
                            ? `${t('teamPage.agency.alsoOn')}${places.length > 0 ? ` ${t('teamPage.agency.willStayIn', { places: listOf(places, workspace.locale) })}` : ''}`
                            : t('teamPage.agency.alsoOff')
                    }
                />
            ) : (
                <Callout tone="warning" title={t('teamPage.agency.stays')}>
                    {access.owners.length > 0
                        ? t('teamPage.agency.staysHelp', { agency: access.name, owners: anyOf(access.owners, workspace.locale) })
                        : t('teamPage.agency.staysNoOwner', { agency: access.name })}
                </Callout>
            )}
        </ConfirmDialog>
    );
}
