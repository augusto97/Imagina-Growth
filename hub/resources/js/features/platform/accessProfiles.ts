/**
 * Perfiles de acceso de una persona en el negocio de un cliente (0.67.1). Antes, crear un cliente siempre invitaba a
 * la persona como dueña; ahora se elige y, sin elegir, entra como administradora. Ningún perfil da acceso a la
 * Plataforma ni a otros clientes. El hub valida lo mismo (`CreateClientAccount::rolesFor`).
 */
export const PROFILES = ["owner", "admin", "marketing", "agent", "viewer"] as const;

export type AccessProfile = (typeof PROFILES)[number];

export const DEFAULT_PROFILE: AccessProfile = "admin";

/** Una agencia entra como dueña o administradora: con otro perfil no podría crear ni atender a sus clientes. */
export function profilesFor(type: "direct" | "agency"): readonly AccessProfile[] {
    return type === "agency" ? (["owner", "admin"] as const) : PROFILES;
}

export function isProfile(value: unknown): value is AccessProfile {
    return typeof value === "string" && (PROFILES as readonly string[]).includes(value);
}

/** Si el perfil elegido no se ofrece para ese tipo (p. ej. pasar de negocio a agencia), vuelve al de por defecto. */
export function keepProfile(current: string, type: "direct" | "agency"): AccessProfile {
    return isProfile(current) && profilesFor(type).includes(current) ? current : DEFAULT_PROFILE;
}
