import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Campos propios del contacto (0.24.0, modulos.md M03): lo que el negocio quiere tener de cada persona (talla, barrio,
 * mascota…). El valor va en `custom_attributes[clave]`; la clave sale del nombre y no cambia (la usan los segmentos y
 * los flujos). Con «La IA puede llenarlo», el agente lo guarda cuando el cliente lo escribe en el chat (nunca un campo
 * delicado). La regla de los valores vive en el hub (`ContactFieldValues`); aquí, la misma lectura para el formulario.
 */

export type ContactFieldType = 'text' | 'number' | 'date' | 'bool' | 'enum';
export const FIELD_TYPES: readonly ContactFieldType[] = ['text', 'number', 'date', 'bool', 'enum'];
export const FIELD_LIMITS = { label: 60, options: 30, option: 60, hint: 200, text: 120 } as const;

export interface ContactField {
    id: string;
    key: string;
    label: string;
    type: ContactFieldType;
    options: string[] | null;
    sensitive: boolean;
    ai_fill: boolean;
    ai_hint: string | null;
}

/** Lo que trae el perfil: sin el id ni lo de la IA (solo para pintar el formulario). */
export type ProfileField = Pick<ContactField, 'key' | 'label' | 'type' | 'options' | 'sensitive'>;

export interface ContactFieldsResponse {
    data: ContactField[];
    can_manage: boolean;
    max: number;
    types: ContactFieldType[];
}

export interface ContactFieldBody {
    label: string;
    type?: ContactFieldType;
    options?: string[] | null;
    sensitive?: boolean;
    ai_fill?: boolean;
    ai_hint?: string | null;
}

export const contactFieldsKey = (ws: string) => ['ws', ws, 'contact-fields'] as const;

/** GET contacts/fields — los campos del negocio y si quien mira los puede cambiar. */
export function useContactFields(ws: string, enabled = true) {
    return useQuery({
        queryKey: contactFieldsKey(ws),
        queryFn: ({ signal }) => api.get<ContactFieldsResponse>(`${wsPath(ws)}/contacts/fields`, signal),
        enabled,
        staleTime: 60_000,
    });
}

/** Crear, cambiar y borrar: al terminar se vuelven a pedir los campos y los perfiles (traen los nombres). */
export function useContactFieldActions(ws: string) {
    const qc = useQueryClient();
    const base = `${wsPath(ws)}/contacts/fields`;
    const done = () => {
        void qc.invalidateQueries({ queryKey: contactFieldsKey(ws) });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'contacts'] });
    };
    return {
        create: useMutation({ mutationFn: (body: ContactFieldBody) => api.post<ContactField>(base, body), onSuccess: done }),
        update: useMutation({ mutationFn: ({ id, ...body }: ContactFieldBody & { id: string }) => api.patch<ContactField>(`${base}/${id}`, body), onSuccess: done }),
        remove: useMutation({ mutationFn: (id: string) => api.delete<{ ok: boolean }>(`${base}/${id}`), onSuccess: done }),
    };
}

/** Las opciones de una lista escritas una por línea (o separadas por coma): sin vacías ni repetidas. */
export function parseOptions(text: string): string[] {
    const seen = new Set<string>();
    const out: string[] = [];
    for (const raw of text.split(/[\n,]/)) {
        const option = raw.trim().slice(0, FIELD_LIMITS.option);
        const key = option.toLocaleLowerCase('es');
        if (option !== '' && !seen.has(key)) {
            seen.add(key);
            out.push(option);
        }
    }
    return out;
}

/** El valor guardado como texto para el campo del formulario (sí/no como `true`/`false`; vacío si no hay). */
export function fieldInput(value: unknown): string {
    if (value === null || value === undefined) return '';
    if (typeof value === 'boolean') return value ? 'true' : 'false';
    if (typeof value === 'number' || typeof value === 'string') return String(value);
    return JSON.stringify(value);
}

/**
 * Lo que se escribió en el formulario → el valor con su tipo (como `ContactFieldValues::normalize` del hub), o
 * `undefined` si está vacío (no se guarda). Un número no válido se manda como texto y el hub dice qué está mal.
 */
export function fieldValue(field: Pick<ContactField, 'type'>, input: string): string | number | boolean | undefined {
    const text = input.trim();
    if (text === '') return undefined;
    switch (field.type) {
        case 'number': {
            const n = Number(text.replace(',', '.'));
            return Number.isFinite(n) ? n : text;
        }
        case 'bool':
            return text === 'true';
        case 'text':
            return text.slice(0, FIELD_LIMITS.text);
        default:
            return text;
    }
}

/** Cómo se lee un valor (sí/no con palabras). */
export function fieldDisplay(field: Pick<ContactField, 'type'>, value: unknown, yes: string, no: string): string {
    if (field.type === 'bool' && typeof value === 'boolean') return value ? yes : no;
    return fieldInput(value);
}

/** Lo que no deja guardar el formulario de un campo (antes de ir al hub). */
export function fieldProblem(body: ContactFieldBody, others: readonly Pick<ContactField, 'label'>[]): 'label' | 'duplicate' | 'options' | null {
    const label = body.label.trim();
    if (label === '') return 'label';
    if (others.some((f) => f.label.trim().toLocaleLowerCase('es') === label.toLocaleLowerCase('es'))) return 'duplicate';
    if (body.type === 'enum' && (body.options ?? []).length < 2) return 'options';
    return null;
}
