import { api } from '@/lib/api';

/** El nombre y el correo. Con otro correo hace falta la contraseña, y el nuevo queda esperando a que lo confirmen (Fortify). */
export function updateProfile(data: { name: string; email: string; current_password?: string }) {
    return api.put<unknown>('/auth/user/profile-information', data);
}

export function changePassword(data: { current_password: string; password: string; password_confirmation: string }) {
    return api.put<unknown>('/auth/user/password', data);
}

export function confirmEmail(token: string) {
    return api.post<{ email: string }>('/api/me/email/confirm', { token });
}

export function cancelEmailChange() {
    return api.delete<unknown>('/api/me/email');
}

/** «Tu firma» de los correos que se responden en los chats (0.96.0). */
export interface MailSignature {
    off: boolean;
    name: string;
    role: string;
    phone: string;
}

export function fetchMailSignature(signal?: AbortSignal) {
    return api.get<{ data: MailSignature }>('/api/me/mail-signature', signal).then((r) => r.data);
}

export function saveMailSignature(data: MailSignature) {
    return api.put<{ data: MailSignature }>('/api/me/mail-signature', data).then((r) => r.data);
}

export function leaveWorkspace(id: string) {
    return api.delete<unknown>(`/api/me/workspaces/${encodeURIComponent(id)}`);
}
