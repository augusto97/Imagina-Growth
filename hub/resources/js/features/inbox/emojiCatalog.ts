import raw from './emojis.es.json';

/*
 * Todos los emojis (0.80.0): el catálogo de Unicode en español, con lo que hace falta para buscarlos y para no ofrecer los
 * que este equipo no sabe dibujar. Pesa, así que solo lo carga `EmojiPanel`, la primera vez que se abre. Un emoji es texto:
 * todos los canales (WhatsApp, Messenger, Instagram, correo, chat de la web) los aceptan todos.
 *
 * `emojis.es.json` lo genera `scripts/emojis.mjs`; no se edita a mano.
 */

export const EMOJI_GROUPS = ['smileys', 'people', 'nature', 'food', 'travel', 'activities', 'objects', 'symbols', 'flags'] as const;
export type EmojiGroup = (typeof EMOJI_GROUPS)[number];

/** Los de siempre para vender, juntos y arriba. */
export const SALES_EMOJIS: readonly string[] = ['🛒', '🛍️', '📦', '🚚', '💳', '💵', '🏷️', '🎁', '📅', '⏰', '📍', '📞', '📲', '💬', '📝', '📄', '🧾', '🏪', '🔥', '⭐', '✨', '🎉', '✅', '🙏'];

export interface Emoji {
    char: string;
    name: string;
    /** Nombre y otras palabras, sin tildes y con un espacio delante de cada una. */
    words: string;
    toned: boolean;
    /** Desde la 13; 0 en los que ya dibuja cualquier equipo. */
    version: number;
}

const plain = (text: string) =>
    text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^\p{L}\p{N}]+/gu, ' ')
        .trim();

function read(line: string): Emoji {
    const [char = '', name = '', words = '', tone = '', version = ''] = line.split('|');
    return { char, name, words: ` ${plain(`${name} ${words}`)}`, toned: tone === 't', version: Number(version) || 0 };
}

export const CATALOG: Readonly<Record<EmojiGroup, Emoji[]>> = Object.fromEntries(EMOJI_GROUPS.map((g) => [g, raw[g].map(read)])) as Record<EmojiGroup, Emoji[]>;

const BY_CHAR = new Map(EMOJI_GROUPS.flatMap((g) => CATALOG[g]).map((e) => [e.char, e]));

/** Los emojis de una lista, con su nombre; uno que ya no exista (o con otro tono de piel) sale tal cual. */
export function named(chars: readonly string[]): Emoji[] {
    return chars.map((char) => BY_CHAR.get(char) ?? { char, name: char, words: '', toned: false, version: 0 });
}

const RESULTS = 160;

/** Busca por palabras completas o a medias, sin importar tildes; primero los que se llaman así. */
export function searchEmojis(query: string, shown: (e: Emoji) => boolean = () => true): Emoji[] {
    const tokens = plain(query).split(' ').filter((w) => w !== '');
    const all = EMOJI_GROUPS.flatMap((g) => CATALOG[g]).filter(shown);
    if (tokens.length === 0) {
        const pasted = query.trim();
        return pasted === '' ? [] : all.filter((e) => e.char === pasted);
    }
    const rank = (e: Emoji) => {
        const name = ` ${plain(e.name)}`;
        return name === ` ${tokens.join(' ')}` ? 0 : tokens.every((w) => name.includes(` ${w}`)) ? 1 : 2;
    };
    return all
        .filter((e) => tokens.every((w) => e.words.includes(` ${w}`)))
        .map((e) => ({ e, r: rank(e) }))
        .sort((a, b) => a.r - b.r)
        .slice(0, RESULTS)
        .map((x) => x.e);
}

/** Sin tono (amarillo) y los cinco de Unicode, del más claro al más oscuro. */
export const TONES = ['', '\u{1F3FB}', '\u{1F3FC}', '\u{1F3FD}', '\u{1F3FE}', '\u{1F3FF}'] as const;

/** El emoji con el tono de piel elegido, si lo admite. */
export function withTone(emoji: Pick<Emoji, 'char' | 'toned'>, tone: number): string {
    const modifier = TONES[tone];
    if (!emoji.toned || modifier === undefined || modifier === '') return emoji.char;
    const [first = '', ...rest] = Array.from(emoji.char);
    return first + modifier + (rest[0] === '\uFE0F' ? rest.slice(1) : rest).join('');
}

const RECENT_KEY = 'igr-emoji-recent';
const TONE_KEY = 'igr-emoji-tone';
/** Dos filas. */
const RECENT_MAX = 16;

function stored(key: string): string | null {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
}

function store(key: string, value: string): void {
    try {
        localStorage.setItem(key, value);
    } catch {
        // Sin espacio o en privado: solo se pierde el recuerdo.
    }
}

export function recentEmojis(): string[] {
    try {
        const list: unknown = JSON.parse(stored(RECENT_KEY) ?? '[]');
        return Array.isArray(list) ? list.filter((c): c is string => typeof c === 'string' && c !== '' && c.length <= 40).slice(0, RECENT_MAX) : [];
    } catch {
        return [];
    }
}

export function rememberEmoji(char: string): void {
    store(RECENT_KEY, JSON.stringify([char, ...recentEmojis().filter((c) => c !== char)].slice(0, RECENT_MAX)));
}

export function savedTone(): number {
    const tone = Number(stored(TONE_KEY));
    return Number.isInteger(tone) && tone > 0 && tone < TONES.length ? tone : 0;
}

export function saveTone(tone: number): void {
    store(TONE_KEY, String(tone));
}

/** Uno de cada versión, para saber si este equipo la dibuja. */
const SAMPLES: readonly (readonly [number, string])[] = [
    [13, '🫀'],
    [13.1, '❤️‍🔥'],
    [14, '🫠'],
    [15, '🫨'],
    [15.1, '🙂‍↔️'],
    [16, '🫩'],
    [17, '🫪'],
];

let missing: Set<number> | null = null;

/**
 * Las versiones que este equipo no sabe dibujar: saldrían como un cuadro vacío o partidas en dos. Se pinta uno de cada una:
 * un emoji de verdad tiene color y el ancho de uno solo. Si no se puede pintar, se muestran todos.
 */
export function missingVersions(): Set<number> {
    if (missing !== null) return missing;
    missing = new Set();
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 24;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    if (ctx === null) return missing;
    ctx.font = '16px "Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji", sans-serif';
    ctx.textBaseline = 'top';
    const width = ctx.measureText('😀').width;
    for (const [version, sample] of SAMPLES) {
        ctx.clearRect(0, 0, 24, 24);
        ctx.fillText(sample, 0, 2);
        const { data } = ctx.getImageData(0, 0, 24, 24);
        let color = false;
        for (let i = 0; i < data.length && !color; i += 4) {
            color = Math.abs((data[i] ?? 0) - (data[i + 1] ?? 0)) > 12 || Math.abs((data[i + 1] ?? 0) - (data[i + 2] ?? 0)) > 12;
        }
        if (!color || ctx.measureText(sample).width > width * 1.4) missing.add(version);
    }
    return missing;
}
