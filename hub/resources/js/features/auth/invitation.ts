/**
 * La invitación con la que se crea una cuenta (0.67.0, A1): con el registro cerrado, el hub pide el token de la invitación
 * para ese mismo correo, y la prueba del buzón (`v`, solo en el enlace del correo) deja la cuenta con el correo verificado.
 * Llegan en `?invitacion=&v=` o dentro de `?next=/invitacion/{token}?v=…`.
 */
export interface RegistrationInvitation {
    token: string;
    proof: string | null;
}

export function invitationFrom(params: URLSearchParams, next: string): RegistrationInvitation | null {
    const direct = params.get('invitacion');
    if (direct !== null && direct !== '') {
        return { token: direct, proof: params.get('v') };
    }
    const match = /^\/invitacion\/([^/?#]+)(?:\?([^#]*))?/.exec(next);
    if (match === null) {
        return null;
    }
    const token = decodeURIComponent(match[1] ?? '');
    const proof = new URLSearchParams(match[2] ?? '').get('v') ?? params.get('v');

    return token === '' ? null : { token, proof };
}

/** El enlace a una invitación, con la prueba del buzón si vino en el correo. */
export function invitationPath(token: string, proof: string | null): string {
    const path = `/invitacion/${encodeURIComponent(token)}`;
    return proof !== null && proof !== '' ? `${path}?v=${encodeURIComponent(proof)}` : path;
}
