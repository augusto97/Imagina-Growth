import { type QueryClient, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Qué es un contacto para el negocio (lote 0.4.2, modulos.md M03): cliente, familia o amigos, equipo, proveedor o un
 * tipo propio del negocio (0.11.0, `c_…`) con sus cuatro opciones: si cuenta como cliente (leads, métricas, la bandeja
 * normal), si recibe marketing, si la IA le responde y si se asigna y avisa al equipo. La regla vive en el hub
 * (`ContactRelationship`); aquí se marca, se muestra y se administran los tipos propios.
 */

export type BuiltinRelationship = 'customer' | 'personal' | 'team' | 'supplier';
/** Una de fábrica o la clave de un tipo propio (`c_` + 10 letras). */
export type Relationship = string;
/** Una relación que no cuenta como cliente (de fábrica o propia). */
export type NonBusiness = string;

/** En el orden del menú: lo más común primero. */
export const RELATIONSHIPS: readonly BuiltinRelationship[] = ['customer', 'personal', 'team', 'supplier'];
export const NON_BUSINESS: readonly BuiltinRelationship[] = ['personal', 'team', 'supplier'];

/** La etiqueta de la IA cuando un chat de alguien sin marcar parece de familia o amigos (ClassifyInboundMessage). */
export const MAYBE_PERSONAL_LABEL = 'posible_personal';

export interface RelationshipFlags {
    business: boolean;
    marketing: boolean;
    ai: boolean;
    alerts: boolean;
}

export const RELATIONSHIP_FLAGS = ['business', 'marketing', 'ai', 'alerts'] as const;

/** Un tipo de «¿Quién es?» como lo da `GET contacts/relationship-types`. */
export interface RelationshipType extends RelationshipFlags {
    key: Relationship;
    builtin: boolean;
    /** Solo los propios: los de fábrica se nombran con sus textos. */
    name: string | null;
    icon: string | null;
    contacts: number;
}

export interface RelationshipTypesResponse {
    data: RelationshipType[];
    can_manage: boolean;
    max: number;
    icons: string[];
}

const ALL_ON: RelationshipFlags = { business: true, marketing: true, ai: true, alerts: true };
const ALL_OFF: RelationshipFlags = { business: false, marketing: false, ai: false, alerts: false };

export function isBuiltin(relationship: Relationship | null | undefined): relationship is BuiltinRelationship {
    return relationship === 'customer' || relationship === 'personal' || relationship === 'team' || relationship === 'supplier';
}

/** Las opciones de una relación: las de fábrica son fijas; las propias, las del tipo (uno borrado cuenta como sin marcar). */
export function flagsOf(relationship: Relationship | null | undefined, types?: readonly RelationshipType[]): RelationshipFlags {
    if (relationship === null || relationship === undefined || relationship === 'customer') return ALL_ON;
    if (relationship === 'personal' || relationship === 'team' || relationship === 'supplier') return ALL_OFF;
    const type = types?.find((x) => x.key === relationship);
    return type ? { business: type.business, marketing: type.marketing, ai: type.ai, alerts: type.alerts } : ALL_ON;
}

/** Sin marcar, cliente o un tipo propio que cuenta como cliente: cuenta como negocio. */
export function isBusiness(relationship: Relationship | null | undefined, types?: readonly RelationshipType[]): boolean {
    return flagsOf(relationship, types).business;
}

export function isNonBusiness(relationship: Relationship | null | undefined, types?: readonly RelationshipType[]): relationship is NonBusiness {
    return relationship !== null && relationship !== undefined && !flagsOf(relationship, types).business;
}

/** ¿Tiene alguna opción apagada? (familia, equipo, proveedor o un tipo propio que no hace todo lo de un cliente). */
export function hasLimits(relationship: Relationship | null | undefined, types?: readonly RelationshipType[]): boolean {
    const flags = flagsOf(relationship, types);
    return RELATIONSHIP_FLAGS.some((f) => !flags[f]);
}

/** El tipo propio de una clave, si existe. */
export function customType(relationship: Relationship | null | undefined, types?: readonly RelationshipType[]): RelationshipType | null {
    if (!relationship || isBuiltin(relationship)) return null;
    return types?.find((x) => x.key === relationship) ?? null;
}

export const relationshipTypesKey = (ws: string) => ['ws', ws, 'relationship-types'] as const;

/** GET contacts/relationship-types — los de fábrica y los propios del negocio, con sus opciones. */
export function useRelationshipTypes(ws: string) {
    return useQuery({
        queryKey: relationshipTypesKey(ws),
        queryFn: ({ signal }) => api.get<RelationshipTypesResponse>(`${wsPath(ws)}/contacts/relationship-types`, signal),
        staleTime: 5 * 60_000,
    });
}

export interface RelationshipTypeBody extends RelationshipFlags {
    name: string;
    icon: string;
}

/** Crear, cambiar y borrar tipos propios: refresca los tipos y todo lo que depende de la relación. */
export function useRelationshipTypeActions(ws: string) {
    const qc = useQueryClient();
    const done = () => {
        void qc.invalidateQueries({ queryKey: relationshipTypesKey(ws) });
        invalidateRelationship(qc, ws);
    };
    // Lo guardado entra a la caché en el momento: el menú marca con un tipo recién creado y su aviso ya lo nombra.
    const saved = (type: RelationshipType) => {
        qc.setQueryData<RelationshipTypesResponse>(relationshipTypesKey(ws), (prev) =>
            prev ? { ...prev, data: prev.data.some((x) => x.key === type.key) ? prev.data.map((x) => (x.key === type.key ? type : x)) : [...prev.data, type] } : prev,
        );
        done();
    };
    const base = `${wsPath(ws)}/contacts/relationship-types`;
    return {
        create: useMutation({ mutationFn: (body: RelationshipTypeBody) => api.post<RelationshipType>(base, body), onSuccess: saved }),
        update: useMutation({ mutationFn: ({ key, ...body }: RelationshipTypeBody & { key: string }) => api.patch<RelationshipType>(`${base}/${key}`, body), onSuccess: saved }),
        remove: useMutation({ mutationFn: (key: string) => api.delete<{ released: number }>(`${base}/${key}`), onSuccess: done }),
    };
}

export interface RelationshipResult {
    id: string;
    relationship: Relationship | null;
    dismissed_leads: number;
}

export interface BulkRelationshipResult {
    updated: number;
    dismissed_leads: number;
    phones_not_found: number;
    phones_invalid: number;
}

/**
 * Separa una lista de números pegada (una por línea, o con comas o punto y coma) y quita repetidos. No valida el
 * formato: eso lo hace el hub con el país del espacio de trabajo, y cuenta aparte los que no entiende.
 */
export function parsePhones(text: string): string[] {
    const seen = new Set<string>();
    for (const raw of text.split(/[\n,;]+/)) {
        const phone = raw.trim();
        if (phone !== '' && /\d/.test(phone)) seen.add(phone);
    }
    return [...seen].slice(0, 500);
}

/** Lo que cambia al marcar: el perfil, la lista de contactos, la bandeja (vistas, contadores, chats) y los leads. */
export function invalidateRelationship(qc: QueryClient, ws: string): void {
    for (const key of [
        ['ws', ws, 'contacts'],
        ['ws', ws, 'contact'],
        ['ws', ws, 'inbox', 'list'],
        ['ws', ws, 'inbox', 'conversation'],
        ['ws', ws, 'inbox', 'panel'],
        ['ws', ws, 'leads'],
    ]) {
        void qc.invalidateQueries({ queryKey: key });
    }
}

/** PUT contacts/{id}/relationship — marca (o quita, con null) la relación de un contacto. */
export function useSetRelationship(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ contactId, relationship }: { contactId: string; relationship: Relationship | null }) =>
            api.put<RelationshipResult>(`${wsPath(ws)}/contacts/${encodeURIComponent(contactId)}/relationship`, { relationship }),
        onSuccess: () => invalidateRelationship(qc, ws),
    });
}

/** POST contacts/relationship — en lote: contactos elegidos en la lista o una lista de números. */
export function useBulkRelationship(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { relationship: Relationship | null; contact_ids?: string[]; phones?: string[] }) => api.post<BulkRelationshipResult>(`${wsPath(ws)}/contacts/relationship`, body),
        onSuccess: () => invalidateRelationship(qc, ws),
    });
}
