import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { wsPath } from '@/api/queries';
import { postMultipart } from '@/features/contacts/api';
import { api } from '@/lib/api';

/*
 * Perfil de WhatsApp Business y preguntas sugeridas de un número oficial (0.32.0, revisión de módulos C11). Rutas en
 * hub/routes/api/whatsapp-profile.php; las llamadas a Meta, en `Messaging\WhatsAppProfile\WhatsAppProfile`.
 */

export interface WaProfile {
    about: string;
    address: string;
    description: string;
    email: string;
    websites: string[];
    vertical: string;
    photo_url: string | null;
}

export interface WaProfileLimits {
    about: number;
    address: number;
    description: number;
    email: number;
    websites: number;
    website: number;
    prompts: number;
    prompt: number;
    photo_bytes: number;
    photo_min_side: number;
}

export interface BusinessHours {
    days: number[];
    start: string;
    end: string;
}

export interface WaProfileData {
    profile: WaProfile;
    prompts: string[];
    hours: BusinessHours | null;
    limits: WaProfileLimits;
    verticals: string[];
}

/** El formulario: siempre 2 webs y 4 preguntas (las vacías no se mandan). */
export interface WaProfileForm {
    about: string;
    address: string;
    description: string;
    email: string;
    websites: string[];
    vertical: string;
    prompts: string[];
}

export type WaProfileBody = Omit<WaProfileForm, 'prompts' | 'websites'> & { websites: string[]; prompts: string[] };

export type FieldProblem = 'required' | 'tooLong' | 'url' | 'email';

const pad = (values: string[], size: number) => [...values, ...Array<string>(size).fill('')].slice(0, size);

export function formFrom(data: WaProfileData): WaProfileForm {
    const p = data.profile;
    return {
        about: p.about,
        address: p.address,
        description: p.description,
        email: p.email,
        websites: pad(p.websites, data.limits.websites),
        vertical: data.verticals.includes(p.vertical) ? p.vertical : '',
        prompts: pad(data.prompts, data.limits.prompts),
    };
}

/** Sin vacías ni repetidas (sin distinguir mayúsculas), con los espacios de más quitados. La misma regla del hub. */
export function cleanPrompts(values: string[], max = 4): string[] {
    const out: string[] = [];
    for (const value of values) {
        const text = value.replace(/\s+/g, ' ').trim();
        if (text !== '' && !out.some((p) => p.toLowerCase() === text.toLowerCase())) out.push(text);
    }
    return out.slice(0, max);
}

export function bodyFrom(form: WaProfileForm, limits: WaProfileLimits): WaProfileBody {
    return {
        about: form.about.trim(),
        address: form.address.trim(),
        description: form.description.trim(),
        email: form.email.trim(),
        websites: [...new Set(form.websites.map((w) => w.trim()).filter((w) => w !== ''))],
        vertical: form.vertical,
        prompts: cleanPrompts(form.prompts, limits.prompts),
    };
}

/** Lo que Meta no aceptaría, antes de llamar. Claves: `about`, `email`, `websites.0`, `prompts.2`… */
export function formProblems(form: WaProfileForm, limits: WaProfileLimits): Record<string, FieldProblem> {
    const out: Record<string, FieldProblem> = {};
    const about = form.about.trim();
    if (about === '') out.about = 'required';
    else if (about.length > limits.about) out.about = 'tooLong';
    if (form.address.trim().length > limits.address) out.address = 'tooLong';
    if (form.description.trim().length > limits.description) out.description = 'tooLong';
    const email = form.email.trim();
    if (email.length > limits.email) out.email = 'tooLong';
    else if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) out.email = 'email';
    form.websites.forEach((w, i) => {
        const site = w.trim();
        if (site === '') return;
        if (site.length > limits.website) out[`websites.${i}`] = 'tooLong';
        else if (!/^https?:\/\/\S+\.\S+$/i.test(site)) out[`websites.${i}`] = 'url';
    });
    form.prompts.forEach((p, i) => {
        if (p.trim().length > limits.prompt) out[`prompts.${i}`] = 'tooLong';
    });
    return out;
}

const hour = (value: string) => value.replace(/^0(\d)/, '$1');

/** «Horario: lunes a viernes, de 8:00 a 18:00» con el horario del negocio; null si no hay días. */
export function hoursText(hours: BusinessHours | null, t: TFunction): string | null {
    if (!hours || hours.days.length === 0) return null;
    const days = [...new Set(hours.days)].filter((d) => d >= 1 && d <= 7).sort((a, b) => a - b);
    const name = (d: number) => t(`channels.waProfile.days.${d}`);
    const contiguous = days.length > 2 && days.every((d, i) => i === 0 || d === (days[i - 1] ?? 0) + 1);
    const which =
        days.length === 7
            ? t('channels.waProfile.everyDay')
            : contiguous
              ? t('channels.waProfile.dayRange', { from: name(days[0] ?? 1), to: name(days[days.length - 1] ?? 7) })
              : days.length === 1
                ? name(days[0] ?? 1)
                : t('channels.waProfile.dayList', { list: days.slice(0, -1).map(name).join(', '), last: name(days[days.length - 1] ?? 7) });
    return t('channels.waProfile.hoursLine', { days: which, start: hour(hours.start), end: hour(hours.end) });
}

/**
 * La descripción con el horario al final: si ya tenía una línea que empieza como el horario («Horario:»), la cambia.
 * Null si no cabe en el tope de Meta.
 */
export function withHours(description: string, line: string, max: number): string | null {
    const prefix = line.split(':')[0]?.trim().toLowerCase() ?? '';
    const kept = description
        .split('\n')
        .filter((l) => prefix === '' || !l.trim().toLowerCase().startsWith(`${prefix}:`))
        .join('\n')
        .trim();
    const next = kept === '' ? line : `${kept}\n${line}`;
    return next.length > max ? null : next;
}

/** La foto antes de subirla: JPG o PNG y hasta el peso de Meta (el tamaño en píxeles lo revisa el hub). */
export function photoProblem(file: Pick<File, 'type' | 'size'>, limits: WaProfileLimits): 'type' | 'size' | null {
    if (!['image/jpeg', 'image/png'].includes(file.type)) return 'type';
    return file.size > limits.photo_bytes ? 'size' : null;
}

const profileKey = (ws: string, id: string) => ['ws', ws, 'channels', id, 'whatsapp-profile'] as const;

export function useWaProfile(ws: string, id: string | null) {
    return useQuery({
        queryKey: profileKey(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<{ data: WaProfileData }>(`${wsPath(ws)}/channels/${id}/whatsapp-profile`, signal),
        enabled: id !== null,
        retry: false,
        staleTime: 0,
    });
}

export function useSaveWaProfile(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: WaProfileBody) => api.put<{ data: WaProfileData }>(`${wsPath(ws)}/channels/${id}/whatsapp-profile`, body),
        onSuccess: () => qc.invalidateQueries({ queryKey: profileKey(ws, id) }),
    });
}

export function useUploadWaPhoto(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (file: File) => {
            const form = new FormData();
            form.append('photo', file);
            return postMultipart<{ ok: boolean }>(`${wsPath(ws)}/channels/${id}/whatsapp-profile/photo`, form);
        },
        onSuccess: () => qc.invalidateQueries({ queryKey: profileKey(ws, id) }),
    });
}
