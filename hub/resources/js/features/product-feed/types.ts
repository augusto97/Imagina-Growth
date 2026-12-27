/* «Tus productos» (0.95.0): lo que contesta `sites/{site}/product-feed` (App\Domain\Commerce\Feed\Http\ProductFeedView). */

/** Lo que corre en la cola: leer uno para mostrarlo, ponerlo en uso o actualizarlo. */
export type FeedTask = 'reading' | 'saving' | 'refreshing';

export interface FeedProblem {
    reason: string;
    at: string;
    title: string;
    help: string;
}

/** Lo que solo el dueño sabe: la moneda, o si «1.500» son mil quinientos o uno y medio. */
export type FeedAsk =
    | { kind: 'currency'; name: string; raw: string }
    | { kind: 'decimal'; name: string; raw: string; options: { value: '.' | ','; price: string | null; currency: string }[] };

/** El archivo trae muchos menos, o casi todos los precios cambiaron: no se toca nada hasta que diga. */
export interface FeedDoubt {
    kind: 'fewer' | 'prices';
    before: number;
    after: number;
    examples: { name: string; from: string; from_currency: string; to: string; to_currency: string }[];
    /** Ya dijo que no: se queda con los de antes hasta que el archivo cambie. */
    answered: boolean;
}

export type FeedQuestion = FeedAsk | FeedDoubt;

export interface SampleProduct {
    name: string;
    image: string | null;
    url: string | null;
    price: string | null;
    regular_price: string | null;
    currency: string | null;
    /** null: el archivo no dice si hay. */
    stock: 'instock' | 'outofstock' | 'onbackorder' | null;
    /** Tallas o colores que tiene. */
    options: number;
}

export type FeedNoteKey = 'no_price' | 'repeated' | 'unnamed' | 'no_link' | 'no_image' | 'offer_dates' | 'no_stock';

export interface FeedLook {
    products: number;
    sample: SampleProduct[];
    notes: { key: FeedNoteKey; count: number; examples: string[] }[];
    question: FeedAsk | null;
    /** A dónde llevan los enlaces, si no es a esta web. */
    other_host: string | null;
}

export type FeedCounts = Partial<Record<'prices' | 'new' | 'back' | 'sold_out' | 'in_stock' | 'removed' | 'other', number>>;

export interface FeedEntry extends FeedCounts {
    at: string;
    kind: 'started' | 'updated' | 'same' | 'failed' | 'held' | 'offers';
    products?: number | null;
    reason?: string;
    /** Qué pasó, en palabras, si falló. */
    problem?: string;
}

interface FeedSource {
    id: string;
    source: 'url' | 'file';
    /** El enlace recortado: puede traer una clave. */
    link: string | null;
    filename: string | null;
    task: FeedTask | null;
    problem: FeedProblem | null;
}

export interface FeedDraft extends FeedSource {
    look: FeedLook | null;
}

export interface FeedInUse extends FeedSource {
    products: number;
    /** Cuándo confirmó la tienda lo que está en uso. */
    data_at: string | null;
    next_at: string | null;
    /** Más de tres días sin saber de la tienda: el agente confirma antes de dar un precio. */
    stale: boolean;
    question: FeedQuestion | null;
    history: FeedEntry[];
}

export interface ProductFeedState {
    platform: string;
    /** Shopify: la lista de todos sus productos. */
    suggested_url: string | null;
    /** Vende productos. Si no, no se le habla de ellos hasta que los pida. */
    shop: boolean;
    currency: string;
    feed: FeedInUse | null;
    draft: FeedDraft | null;
    removed: { products: number; until: string | null } | null;
}
