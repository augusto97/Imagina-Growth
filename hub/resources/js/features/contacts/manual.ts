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

export interface ManualForm {
    name: string;
    phone: string;
    email: string;
    /** Por dónde aceptó recibir promociones. */
    permissions: Record<ManualChannel, boolean>;
    /** Cómo lo aceptó y la nota se preguntan una vez: valen para los canales marcados (0.84.0). */
    how: PermissionHow | '';
    note: string;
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
        permissions: { whatsapp: false, email: false },
        how: '',
        note: '',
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

/** Los canales con permiso marcado y dirección: sin dirección, el permiso no cuenta. */
export function allowedChannels(form: ManualForm): ManualChannel[] {
    return MANUAL_CHANNELS.filter((c) => form.permissions[c] && hasAddress(form, c));
}

/** Por qué todavía no se puede guardar, o null. `write`: después se le va a escribir, y para eso hace falta su WhatsApp. */
export function manualProblem(form: ManualForm, write = false): 'name' | 'reach' | 'write' | 'email' | 'how' | null {
    if (form.name.trim().length < 2) {
        return 'name';
    }
    if (write && !hasAddress(form, 'whatsapp')) {
        return 'write';
    }
    if (form.phone.trim() === '' && form.email.trim() === '') {
        return 'reach';
    }
    if (form.email.trim() !== '' && !looksLikeEmail(form.email)) {
        return 'email';
    }
    return allowedChannels(form).length > 0 && form.how === '' ? 'how' : null;
}

/** El permiso de un canal solo cuenta si la persona tiene esa dirección. */
export function hasAddress(form: ManualForm, channel: ManualChannel): boolean {
    return (channel === 'whatsapp' ? form.phone : form.email).trim() !== '';
}

/** El cuerpo de `POST contacts`: sin permiso marcado no va ningún consentimiento. */
export function manualPayload(form: ManualForm) {
    const note = form.note.trim() === '' ? null : form.note.trim();
    const permissions = form.how === '' ? [] : allowedChannels(form).map((channel) => ({ channel, how: form.how, note }));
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
