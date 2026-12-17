import { UserX } from "lucide-react";
import { useState } from "react";
import { useTranslation } from "react-i18next";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/input";
import { isApiError } from "@/lib/api";
import { toast } from "@/stores/toast";
import { PROFILES, isProfile } from "./accessProfiles";
import { useMemberProfile, useRevokeClientInvitation } from "./api";

const fail = (t: (k: string) => string, e: unknown) =>
    toast.error(t("errors.title"), isApiError(e) ? e.message : undefined);

/**
 * Cambiar el perfil de una persona en un negocio del cliente o sacarla (0.67.1). Sirve para corregir a quien quedó
 * como dueño cuando crear un cliente no dejaba elegir el perfil.
 */
export function MemberProfileControl({
    account,
    workspace,
    member,
}: {
    account: string;
    workspace: string;
    member: { id: string; name: string; role: string };
}) {
    const { t } = useTranslation();
    const change = useMemberProfile();
    const [confirm, setConfirm] = useState(false);
    const save = (role: string | null) =>
        change.mutate(
            { account, workspace, user: member.id, role },
            {
                onSuccess: () => {
                    setConfirm(false);
                    toast.success(
                        role === null
                            ? t("platform.clients.profile.removed", {
                                  name: member.name,
                              })
                            : t("platform.clients.profile.changed", {
                                  name: member.name,
                                  role: t(`platform.clients.roles.${role}`),
                              }),
                    );
                },
                onError: (e) => fail(t, e),
            },
        );
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1">
            <Select
                aria-label={t("platform.clients.profile.changeFor", {
                    name: member.name,
                })}
                className="igr:h-7 igr:w-auto igr:py-0 igr:text-xs"
                value={isProfile(member.role) ? member.role : ""}
                disabled={change.isPending}
                onChange={(e) => save(e.target.value)}
            >
                {PROFILES.map((p) => (
                    <option key={p} value={p}>
                        {t(`platform.clients.roles.${p}`)}
                    </option>
                ))}
            </Select>
            {confirm ? (
                <>
                    <Button
                        size="sm"
                        variant="destructive"
                        loading={change.isPending}
                        onClick={() => save(null)}
                    >
                        {t("platform.clients.profile.confirmRemove")}
                    </Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setConfirm(false)}
                    >
                        {t("common.cancel")}
                    </Button>
                </>
            ) : (
                <Button
                    size="sm"
                    variant="ghost"
                    aria-label={t("platform.clients.profile.remove", {
                        name: member.name,
                    })}
                    onClick={() => setConfirm(true)}
                >
                    <UserX aria-hidden />
                </Button>
            )}
        </span>
    );
}

/** «Anular» una invitación pendiente (0.67.1): el enlace deja de servir. */
export function RevokeInvitationButton({
    account,
    invitation,
    email,
}: {
    account: string;
    invitation: string;
    email: string;
}) {
    const { t } = useTranslation();
    const revoke = useRevokeClientInvitation();
    return (
        <Button
            size="sm"
            variant="ghost"
            loading={revoke.isPending}
            onClick={() =>
                revoke.mutate(
                    { account, invitation },
                    {
                        onSuccess: () =>
                            toast.success(
                                t("platform.clients.profile.revoked", {
                                    email,
                                }),
                            ),
                        onError: (e) => fail(t, e),
                    },
                )
            }
        >
            {t("platform.clients.profile.revoke")}
        </Button>
    );
}
