/*
 * «Destacados» del contacto (0.19.0, competencia-experiencia.md §3 #27): seis datos y un resumen de 3 líneas, iguales en
 * el perfil del contacto y en el chat. Las cifras salen del hub (`ContactHighlights`, `ContactRecap`); aquí solo se
 * decide cómo se dicen.
 */

export type HighlightKey =
    | 'value'
    | 'last_order'
    | 'next_order'
    | 'churn'
    | 'loyalty'
    | 'origin'
    | 'lead_stage'
    | 'lead_value'
    | 'next_appointment'
    | 'temperature'
    | 'last_contact';

/** Lo que «Su proceso» (`ContactLeadCard`) ya muestra en el perfil (0.59.0): no se repite en «Destacados». */
export const LEAD_CARD_KEYS: readonly HighlightKey[] = ['lead_stage', 'lead_value', 'temperature'];

/** En el perfil, por dónde llegó lo dice «De dónde llegó», con su campaña y su fecha (0.81.0): no va otra vez en «Destacados». */
export const ORIGIN_CARD_KEYS: readonly HighlightKey[] = ['origin'];

export interface HighlightItem {
    key: HighlightKey;
    value: Record<string, unknown> | null;
    /** Sin dato, por qué en palabras (0.27.0, K7): la clave de `contacts.highlightsEmpty`. */
    empty?: string;
}

/** Lo que se dice de un dato vacío: el motivo en palabras si el hub lo manda; si no, «—». */
export function emptyKey(item: HighlightItem): string {
    return item.empty ? `contacts.highlightsEmpty.${item.empty}` : 'contacts.highlights.none';
}

export interface ContactHighlightsData {
    kind: 'store' | 'services';
    items: HighlightItem[];
}

export interface ContactRecapData {
    lines: string[];
    source: 'ai' | 'fallback';
    generated_at: string | null;
    kind: 'store' | 'services';
    /** Si hay IA con qué escribirlo (0.84.0): sin ella no se ofrece pedir otra versión. */
    ai?: boolean;
}

/**
 * Lo que se lee del resumen (0.84.0). El que escribe la IA va completo. Sin IA, sus dos primeras líneas son los mismos
 * datos que están debajo, así que con datos a la vista queda solo la última: qué conviene hacer.
 */
export function recapView(recap: ContactRecapData | undefined, factsShown: boolean): { lines: string[]; next: string | null } {
    const lines = (recap?.lines ?? []).filter((l) => l.trim() !== '');
    if (recap?.source !== 'fallback' || !factsShown || lines.length < 3) return { lines, next: null };
    return { lines: [], next: lines.at(-1) ?? null };
}

export type HighlightTone = 'default' | 'success' | 'warning' | 'danger';

/** Cómo se dice un dato: la llave del texto (bajo `contacts.highlights.values`) con sus valores, y el tono. */
export interface HighlightView {
    key: HighlightKey;
    text: string | null;
    values: Record<string, string | number>;
    tone: HighlightTone;
}

export interface HighlightFormat {
    money: (amount: string) => string;
    date: (iso: string) => string;
    dateTime: (iso: string) => string;
    /** El nombre de un canal de origen (o null si no lo conoce). */
    channel: (channel: string) => string;
}

const str = (v: unknown): string | null => (typeof v === 'string' && v !== '' ? v : null);
const num = (v: unknown): number | null => (typeof v === 'number' && Number.isFinite(v) ? v : typeof v === 'string' && v !== '' && Number.isFinite(Number(v)) ? Number(v) : null);

export function highlightView(item: HighlightItem, f: HighlightFormat): HighlightView {
    const v = item.value;
    const none: HighlightView = { key: item.key, text: null, values: {}, tone: 'default' };
    if (v === null) return none;
    switch (item.key) {
        case 'value': {
            const amount = str(v.amount) ?? '0';
            const orders = num(v.orders) ?? 0;
            return { key: item.key, text: 'value', values: { amount: f.money(amount), count: orders }, tone: 'default' };
        }
        case 'last_order':
        case 'last_contact': {
            const days = num(v.days);
            const date = str(v.date);
            if (days === null || date === null) return none;
            // Días de calendario en la zona del negocio (el hub, 0.26.1): 0 es hoy y 1 es ayer, nunca «Hace 1 día».
            return { key: item.key, text: days <= 0 ? 'today' : days === 1 ? 'yesterday' : 'daysAgo', values: { count: days, date: f.date(date) }, tone: 'default' };
        }
        case 'next_order': {
            const date = str(v.date);
            if (date === null) return none;
            return v.overdue === true
                ? { key: item.key, text: 'overdue', values: { date: f.date(date) }, tone: 'warning' }
                : { key: item.key, text: 'expected', values: { date: f.date(date) }, tone: 'default' };
        }
        case 'churn': {
            const band = str(v.band);
            if (band === null) return none;
            return { key: item.key, text: `churn_${band}`, values: {}, tone: band === 'high' ? 'danger' : band === 'medium' ? 'warning' : 'success' };
        }
        case 'loyalty': {
            const points = num(v.points) ?? 0;
            const tier = str(v.tier);
            return { key: item.key, text: tier ? 'pointsTier' : 'points', values: { count: points, tier: tier ?? '' }, tone: 'default' };
        }
        case 'origin': {
            const channel = str(v.channel);
            if (channel === null) return none;
            const campaign = str(v.campaign);
            const said = channel.startsWith('hdyhau:') ? channel.slice('hdyhau:'.length) : null;
            const name = said ?? f.channel(channel);
            return { key: item.key, text: said ? 'said' : campaign ? 'campaign' : 'channel', values: { channel: name, campaign: campaign ?? '' }, tone: 'default' };
        }
        case 'lead_stage': {
            const label = str(v.label) ?? str(v.stage);
            if (label === null) return none;
            const service = str(v.service);
            return { key: item.key, text: service ? 'stageService' : 'stage', values: { stage: label, service: service ?? '' }, tone: v.open === false ? 'default' : 'success' };
        }
        case 'lead_value': {
            const amount = str(v.amount);
            return amount === null ? none : { key: item.key, text: 'amount', values: { amount: f.money(amount) }, tone: 'default' };
        }
        case 'next_appointment': {
            const at = str(v.starts_at);
            if (at === null) return none;
            const service = str(v.service);
            return { key: item.key, text: service ? 'appointmentService' : 'appointment', values: { date: f.dateTime(at), service: service ?? '' }, tone: 'default' };
        }
        case 'temperature': {
            const temperature = str(v.temperature);
            if (temperature === null) return none;
            const score = num(v.score);
            return {
                key: item.key,
                text: score === null ? `temp_${temperature}` : `tempScore_${temperature}`,
                values: { score: score ?? 0 },
                // Qué tan interesado está lo dice `TemperatureTag`: no es un error ni un aviso.
                tone: 'default',
            };
        }
    }
}

/** Qué tan interesado está, para pintarlo con sus barras (`TemperatureTag`). */
export function temperatureOf(item: HighlightItem): 'cold' | 'warm' | 'hot' | null {
    const value = item.key === 'temperature' ? item.value?.temperature : null;
    return value === 'cold' || value === 'warm' || value === 'hot' ? value : null;
}

/** ¿Hay algo que mostrar? (con todo vacío, la tarjeta dice que aún no hay datos). */
export function hasHighlights(data: ContactHighlightsData | undefined): boolean {
    return (data?.items ?? []).some((i) => i.value !== null);
}

/** Las claves que los destacados ya muestran (con valor): así otra tarjeta del mismo perfil no las repite (0.20.0). */
export function shownHighlightKeys(data: ContactHighlightsData | undefined): ReadonlySet<string> {
    return new Set((data?.items ?? []).filter((i) => i.value !== null).map((i) => i.key));
}

/** Los vacíos que sirven para atender a la persona: no ha comprado o no tiene una cita. Los demás («no sabemos…») no dicen qué hacer. */
const USEFUL_EMPTY: ReadonlySet<string> = new Set(['no_orders', 'no_appointment']);

/**
 * Los destacados al lado del chat (v5): los que tienen un dato y los vacíos que invitan a hacer algo, una sola vez cada
 * motivo («Todavía no ha comprado» no va en «Ha comprado» y otra vez en «Última compra»). El perfil los muestra todos.
 */
export function chatHighlights(items: HighlightItem[], f: HighlightFormat): HighlightItem[] {
    const said = new Set<string>();
    return items.filter((item) => {
        if (highlightView(item, f).text !== null) return true;
        const why = item.empty ?? '';
        if (!USEFUL_EMPTY.has(why) || said.has(why)) return false;
        said.add(why);
        return true;
    });
}
