import type { ShipmentFacts } from '../shipment';

/* Nombrar a un compañero con «@» en una nota (0.88.0, docs/diseno/equipo-en-orden.md §3). Formas de la API del hub (`Support\ChatAccess`). */

/** A quien mira lo nombraron en este chat, y todavía lo puede abrir por eso. */
export interface ChatMention {
    /** La nota (la última, si fueron varias). */
    note: string;
    by: string | null;
    at: string | null;
    /** Hasta cuándo lo puede abrir por eso. */
    until: string | null;
    seen: boolean;
    /** Entra **solo** por eso: el chat lo lleva otra persona. Lo lee, deja notas y responde; no lo cambia. */
    guest: boolean;
}

/** Un nombre dentro de una nota: como quedó escrito, sin la «@». `me`: es quien la lee, o su equipo. */
export interface NoteMention {
    label: string;
    me: boolean;
}

/** Lo que contesta el hub al guardar una nota: a quiénes les avisó y los nombres que tienen dos personas (no se supo a cuál). */
export interface SavedNote {
    id: string;
    told?: string[];
    which?: string[];
}

/** El panel al lado del chat para quien solo nombraron en él: lo que hace falta para responder, y nada más de esa persona. */
export interface GuestPanel {
    guest: true;
    contact: { name: string; phone: string | null; city: string | null; orders_count: number };
    orders: { id: string; number: string | null; status: string; total: string; currency: string | null; created_at: string | null; shipment?: ShipmentFacts }[];
    cart: { status: string; items_count: number; subtotal: string; currency: string | null; items: { name: string | null; qty: number }[] } | null;
}
