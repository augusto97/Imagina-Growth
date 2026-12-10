import { useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { contactKeys } from './api';

/*
 * Agregar una persona a mano (K1, modulos.md M03): `POST contacts` (ManualContactController). Si ya existe alguien con ese
 * WhatsApp o correo, el hub la une con esa persona y responde `created: false`.
 */

export const MANUAL_CHANNELS = ['whatsapp', 'email'] as const;
export type ManualChannel = (typeof MANUAL_CHANNELS)[number];
/** Cómo dio la persona el permiso (AddContactManually::HOW). */
export const PERMISSION_HOW = ['in_person', 'phone_call', 'written', 'message', 'other'] as const;
export type PermissionHow = (typeof PERMISSION_HOW)[number];

export interface ManualPermission {
    on: boolean;
    how: PermissionHow | '';
    note: string;
}

export interface ManualForm {
    name: string;
    phone: string;
    email: string;
    permissions: Record<ManualChannel, ManualPermission>;
}

export interface ManualContactResult {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
    created: boolean;
    consents: string[];
    skipped: string[];
}

export function emptyManualForm(): ManualForm {
    return {
        name: '',
        phone: '',
        email: '',
        permissions: { whatsapp: { on: false, how: '', note: '' }, email: { on: false, how: '', note: '' } },
    };
}

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/** Lo que se escribió en el buscador va al campo que le corresponde: correo, WhatsApp o nombre. */
export function prefillFromQuery(query: string): ManualForm {
    const form = emptyManualForm();
    const q = query.trim();
    if (q === '') {
        return form;
    }
    if (EMAIL.test(q)) {
        form.email = q;
    } else if (/^[+\d][\d\s().-]{5,}$/.test(q)) {
        form.phone = q;
    } else {
        form.name = q;
    }
    return form;
}

export function looksLikeEmail(value: string): boolean {
    return EMAIL.test(value.trim());
}

/** Por qué todavía no se puede guardar, o null. */
export function manualProblem(form: ManualForm): 'name' | 'reach' | 'email' | 'how' | null {
    if (form.name.trim().length < 2) {
        return 'name';
    }
    if (form.phone.trim() === '' && form.email.trim() === '') {
        return 'reach';
    }
    if (form.email.trim() !== '' && !looksLikeEmail(form.email)) {
        return 'email';
    }
    for (const channel of MANUAL_CHANNELS) {
        const p = form.permissions[channel];
        if (p.on && hasAddress(form, channel) && p.how === '') {
            return 'how';
        }
    }
    return null;
}

/** El permiso de un canal solo cuenta si la persona tiene esa dirección. */
export function hasAddress(form: ManualForm, channel: ManualChannel): boolean {
    return (channel === 'whatsapp' ? form.phone : form.email).trim() !== '';
}

/** El cuerpo de `POST contacts`: sin permiso marcado no va ningún consentimiento. */
export function manualPayload(form: ManualForm) {
    const permissions = MANUAL_CHANNELS.filter((c) => form.permissions[c].on && form.permissions[c].how !== '' && hasAddress(form, c)).map((c) => ({
        channel: c,
        how: form.permissions[c].how,
        note: form.permissions[c].note.trim() === '' ? null : form.permissions[c].note.trim(),
    }));
    return {
        name: form.name.trim().replace(/\s+/g, ' '),
        phone: form.phone.trim() === '' ? null : form.phone.trim(),
        email: form.email.trim() === '' ? null : form.email.trim(),
        permissions,
    };
}

export function useAddContact(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (form: ManualForm) => api.post<ManualContactResult>(`${wsPath(ws)}/contacts`, manualPayload(form)),
        onSuccess: () => qc.invalidateQueries({ queryKey: contactKeys.all(ws) }),
    });
}
