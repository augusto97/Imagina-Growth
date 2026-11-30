import { type QueryClient, useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Qué es un contacto para el negocio (lote 0.4.2, modulos.md M03): cliente, familia o amigos, equipo o proveedor. Lo
 * que no es comercial no crea leads desde los chats, no recibe marketing, no lo atiende el agente con IA y no cuenta en
 * las métricas de la bandeja ni de leads. La regla vive en el hub (`ContactRelationship::isBusiness()`); aquí solo se
 * marca y se muestra.
 */

export type Relationship = 'customer' | 'personal' | 'team' | 'supplier';
export type NonBusiness = Exclude<Relationship, 'customer'>;

/** En el orden del menú: lo más común primero. */
export const RELATIONSHIPS: readonly Relationship[] = ['customer', 'personal', 'team', 'supplier'];
export const NON_BUSINESS: readonly NonBusiness[] = ['personal', 'team', 'supplier'];

/** La etiqueta de la IA cuando un chat de alguien sin marcar parece de familia o amigos (ClassifyInboundMessage). */
export const MAYBE_PERSONAL_LABEL = 'posible_personal';

/** Sin marcar o cliente: cuenta como negocio. */
export function isBusiness(relationship: Relationship | null | undefined): boolean {
    return relationship === null || relationship === undefined || relationship === 'customer';
}

export function isNonBusiness(relationship: Relationship | null | undefined): relationship is NonBusiness {
    return relationship === 'personal' || relationship === 'team' || relationship === 'supplier';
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
