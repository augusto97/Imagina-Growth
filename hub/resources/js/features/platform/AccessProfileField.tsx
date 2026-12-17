import { ShieldCheck } from "lucide-react";
import { useTranslation } from "react-i18next";
import { RolePicker } from "@/components/RolePicker";
import { Label } from "@/components/ui/label";
import { type AccessProfile, PROFILES } from "./accessProfiles";

/**
 * «Perfil de acceso» con lo que puede hacer cada uno a la vista (0.67.1; desde la 0.67.2, debajo de cada opción). `agency` dice qué queda en la cuenta de la
 * agencia; siempre recuerda que ningún perfil entra a la Plataforma ni a otros clientes.
 */
export function AccessProfileField({
    id,
    value,
    onChange,
    options = PROFILES,
    agency = false,
    error,
}: {
    id: string;
    value: AccessProfile;
    onChange: (value: AccessProfile) => void;
    options?: readonly AccessProfile[];
    agency?: boolean;
    error?: string;
}) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{t("platform.clients.profile.label")}</Label>
            <RolePicker
                id={id}
                value={value}
                options={options}
                onChange={onChange}
            />
            <div className="igr:flex igr:gap-2 igr:rounded-md igr:border igr:bg-muted/40 igr:p-2.5 igr:text-xs">
                <ShieldCheck
                    aria-hidden
                    className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary"
                />
                <div className="igr:space-y-1">
                    <p>{t(`roleHelp.${value}`)}</p>
                    {agency && (value === "owner" || value === "admin") && (
                        <p>{t(`platform.clients.profile.agency.${value}`)}</p>
                    )}
                    <p className="igr:text-muted-foreground">
                        {t("platform.clients.profile.never")}
                    </p>
                </div>
            </div>
            {error && (
                <p className="igr:text-xs igr:text-destructive">{error}</p>
            )}
        </div>
    );
}
