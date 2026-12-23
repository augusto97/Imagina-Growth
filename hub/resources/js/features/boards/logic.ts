import type { BoardCard, BoardColor, BoardColumn, BoardDraft, BoardLimits, BoardSummary, ChatBoard, ColumnDraft } from './types';

/*
 * Tableros (0.43.0): la lógica pura del editor de columnas, del orden de las tarjetas y del desplegable del chat. Las
 * reglas son las del servidor (`BoardColumns::normalize`, `PlaceCard`); aquí solo se avisan antes de guardar.
 */

export const BOARD_COLORS: readonly BoardColor[] = ['gray', 'blue', 'green', 'yellow', 'orange', 'red', 'purple', 'pink'];

/** El punto de color de una columna. */
export const COLOR_DOT: Record<BoardColor, string> = {
    gray: 'igr:bg-muted-foreground/50',
    blue: 'igr:bg-sky-500',
    green: 'igr:bg-emerald-500',
    yellow: 'igr:bg-amber-400',
    orange: 'igr:bg-orange-500',
    red: 'igr:bg-red-500',
    purple: 'igr:bg-violet-500',
    pink: 'igr:bg-pink-500',
};

/** Tableros a la vista en el chat; los demás, detrás de «Ver más». */
const CHAT_BOARDS = 3;

/** Los tableros del chat (0.80.0): todos si caben o si se pidió verlos; si no, primero en los que ya está la persona. */
export function chatBoardRows(boards: readonly ChatBoard[], all: boolean): { rows: ChatBoard[]; hidden: number } {
    if (all || boards.length <= CHAT_BOARDS) return { rows: [...boards], hidden: 0 };
    const mine = boards.filter((b) => b.card !== null);
    return { rows: [...mine, ...boards.filter((b) => b.card === null)].slice(0, Math.max(CHAT_BOARDS, mine.length)), hidden: boards.length - Math.max(CHAT_BOARDS, mine.length) };
}

export const DEFAULT_LIMITS: BoardLimits = { boards: 50, columns: 20, label: 40, name: 60, cards: 2000 };

/** Cuántas tarjetas de cada columna se traen y se pintan de entrada, y cuántas más con cada «Ver más» (0.84.0). */
export const BOARD_TOP = 50;

/** Hasta dónde se abrió cada columna con «Ver más», por su clave; la que no está va con `BOARD_TOP`. */
export type OpenColumns = Readonly<Record<string, number>>;

/** Lo que se le pide al hub: las primeras de cada columna y más de las que se abrieron; para buscar, todas. */
export function boardQuery(open: OpenColumns, all: boolean): string {
    const q = new URLSearchParams({ top: String(all ? DEFAULT_LIMITS.cards : BOARD_TOP) });
    if (!all) for (const [key, n] of Object.entries(open)) q.set(`more[${key}]`, String(n));
    return q.toString();
}

/** Las tarjetas que se pintan de una columna y cuántas quedan detrás de «Ver más». Al buscar, de las que coinciden. */
export function shownCards(column: BoardColumn, limit: number, searching: boolean): { cards: BoardCard[]; rest: number } {
    const cards = column.cards.slice(0, limit);
    return { cards, rest: Math.max(0, (searching ? column.cards.length : column.count) - cards.length) };
}

let seq = 0;
function uid(): string {
    seq += 1;
    return `col-${seq}`;
}

/** Un tablero nuevo con las columnas sugeridas (los nombres los pone la pantalla, ya traducidos). */
export function newDraft(labels: readonly string[]): BoardDraft {
    const colors: BoardColor[] = ['blue', 'yellow', 'green', 'purple', 'orange'];
    return { name: '', shared: true, moveTo: {}, columns: labels.map((label, i) => ({ uid: uid(), key: null, label, color: colors[i % colors.length] ?? 'gray' })) };
}

/** Lo que ya tiene un tablero, para editarlo. */
export function draftFrom(board: BoardSummary): BoardDraft {
    return { name: board.name, shared: board.shared, moveTo: {}, columns: board.columns.map((c) => ({ uid: uid(), key: c.key, label: c.label, color: c.color })) };
}

export function addColumn(draft: BoardDraft): BoardDraft {
    const used = new Set(draft.columns.map((c) => c.color));
    const color = BOARD_COLORS.find((c) => c !== 'gray' && !used.has(c)) ?? 'gray';
    return { ...draft, columns: [...draft.columns, { uid: uid(), key: null, label: '', color }] };
}

export function setColumn(draft: BoardDraft, index: number, patch: Partial<Pick<ColumnDraft, 'label' | 'color'>>): BoardDraft {
    return { ...draft, columns: draft.columns.map((c, i) => (i === index ? { ...c, ...patch } : c)) };
}

/** Sube (-1) o baja (+1) una columna; en los bordes no hace nada. */
export function moveColumn(draft: BoardDraft, index: number, dir: -1 | 1): BoardDraft {
    const to = index + dir;
    if (to < 0 || to >= draft.columns.length) return draft;
    const columns = [...draft.columns];
    const [col] = columns.splice(index, 1);
    if (col) columns.splice(to, 0, col);
    return { ...draft, columns };
}

/** Quita una columna; si las personas de una columna quitada iban a otra que también se quitó, se olvida a dónde. */
export function removeColumn(draft: BoardDraft, index: number): BoardDraft {
    const columns = draft.columns.filter((_, i) => i !== index);
    const kept = new Set(columns.map((c) => c.key).filter((k): k is string => k !== null));
    const moveTo = Object.fromEntries(Object.entries(draft.moveTo).filter(([from, to]) => !kept.has(from) && kept.has(to)));
    return { ...draft, columns, moveTo };
}

/** Las columnas que se quitaron y tienen personas: hay que decir a cuál pasan. */
export function removedWithPeople(board: BoardSummary | null, draft: BoardDraft): BoardSummary['columns'] {
    if (board === null) return [];
    const kept = new Set(draft.columns.map((c) => c.key).filter((k): k is string => k !== null));
    return board.columns.filter((c) => c.count > 0 && !kept.has(c.key));
}

/** Para comparar nombres como el servidor: sin tildes, sin mayúsculas y con un solo espacio. */
export function sameLabel(label: string): string {
    return label
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

export type DraftProblem = 'name' | 'name_long' | 'no_columns' | 'too_many' | 'empty_label' | 'long_label' | 'duplicate' | 'move_to';

/** El primer problema del borrador, o null si se puede guardar. */
export function draftProblem(draft: BoardDraft, board: BoardSummary | null, limits: BoardLimits = DEFAULT_LIMITS): DraftProblem | null {
    const name = draft.name.trim();
    if (name === '') return 'name';
    if (name.length > limits.name) return 'name_long';
    if (draft.columns.length === 0) return 'no_columns';
    if (draft.columns.length > limits.columns) return 'too_many';
    const seen = new Set<string>();
    for (const c of draft.columns) {
        const label = c.label.replace(/\s+/g, ' ').trim();
        if (label === '') return 'empty_label';
        if (label.length > limits.label) return 'long_label';
        const k = sameLabel(label);
        if (seen.has(k)) return 'duplicate';
        seen.add(k);
    }
    const kept = new Set(draft.columns.map((c) => c.key).filter((k): k is string => k !== null));
    if (removedWithPeople(board, draft).some((c) => !kept.has(draft.moveTo[c.key] ?? ''))) return 'move_to';
    return null;
}

/** Lo que va al servidor (`POST|PUT boards`). */
export function draftBody(draft: BoardDraft, board: BoardSummary | null) {
    const removed = new Set(removedWithPeople(board, draft).map((c) => c.key));
    const moveTo = Object.fromEntries(Object.entries(draft.moveTo).filter(([from]) => removed.has(from)));
    return {
        name: draft.name.trim(),
        shared: draft.shared,
        columns: draft.columns.map((c) => ({ ...(c.key !== null ? { key: c.key } : {}), label: c.label.replace(/\s+/g, ' ').trim(), color: c.color })),
        ...(Object.keys(moveTo).length > 0 ? { move_to: moveTo } : {}),
    };
}

/**
 * La posición al soltar una tarjeta, contada sin ella (así la cuenta `PlaceCard`): antes de `beforeId` o al final.
 * null si la tarjeta queda donde estaba.
 */
export function dropIndex(cards: readonly BoardCard[], draggedId: string, beforeId: string | null, sameColumn: boolean): number | null {
    if (beforeId === draggedId) return null;
    const others = cards.filter((c) => c.id !== draggedId);
    const index = beforeId === null ? others.length : others.findIndex((c) => c.id === beforeId);
    const at = index < 0 ? others.length : index;
    if (sameColumn && cards.findIndex((c) => c.id === draggedId) === at) return null;
    return at;
}

/** Mueve una tarjeta en la copia local (el cambio se ve al instante y se deshace si el servidor lo rechaza). */
export function moveCard(columns: readonly BoardColumn[], cardId: string, toKey: string, index: number | null): BoardColumn[] {
    const card = columns.flatMap((c) => c.cards).find((c) => c.id === cardId);
    if (!card) return [...columns];
    const without = columns.map((c) => (c.cards.some((x) => x.id === cardId) ? { ...c, cards: c.cards.filter((x) => x.id !== cardId), count: c.count - 1 } : c));
    return without.map((c) => {
        if (c.key !== toKey) return c;
        const cards = [...c.cards];
        const at = index === null || index <= 0 ? 0 : Math.min(index, cards.length);
        cards.splice(at, 0, card);
        return { ...c, cards, count: c.count + 1 };
    });
}

/** Quita una tarjeta de la copia local. */
export function removeCard(columns: readonly BoardColumn[], cardId: string): BoardColumn[] {
    return columns.map((c) => (c.cards.some((x) => x.id === cardId) ? { ...c, cards: c.cards.filter((x) => x.id !== cardId), count: c.count - 1 } : c));
}

/** Cómo se llama la persona de una tarjeta: el nombre o, sin él, el teléfono. */
export function cardName(card: BoardCard): string {
    return card.contact.name ?? card.contact.phone ?? '';
}

/** El tablero elegido: el de la URL si existe, si no el primero. */
export function pickBoard(boards: readonly BoardSummary[], wanted: string | null): BoardSummary | null {
    return boards.find((b) => b.id === wanted) ?? boards[0] ?? null;
}

/** En el celular, la columna a la vista: la elegida o la primera con personas. */
export function visibleColumn(columns: readonly BoardColumn[], picked: string | null): BoardColumn | null {
    return columns.find((c) => c.key === picked) ?? columns.find((c) => c.cards.length > 0) ?? columns[0] ?? null;
}

/** Busca por nombre o teléfono dentro del tablero (sin tildes ni mayúsculas). */
export function filterCards(columns: readonly BoardColumn[], q: string): BoardColumn[] {
    const needle = sameLabel(q);
    if (needle === '') return [...columns];
    return columns.map((c) => ({ ...c, cards: c.cards.filter((card) => sameLabel(cardName(card)).includes(needle)) }));
}

/*
 * Plantillas para el primer tablero (0.61.0): cuatro formas comunes de llevar a las personas. Los nombres los pone la
 * pantalla, ya traducidos (`boards.templates.<clave>.c1…c4`); aquí van el orden y los colores.
 */
export type BoardTemplateKey = 'sales' | 'quotes' | 'appointments' | 'support';

export const BOARD_TEMPLATES: Record<BoardTemplateKey, readonly BoardColor[]> = {
    sales: ['blue', 'yellow', 'orange', 'green'],
    quotes: ['purple', 'blue', 'yellow', 'green'],
    appointments: ['blue', 'purple', 'green', 'gray'],
    support: ['red', 'yellow', 'blue', 'green'],
};

/** El orden de las plantillas según el negocio: una tienda empieza por vender; un negocio de servicios, por las citas. */
export function templateOrder(store: boolean, services: boolean): BoardTemplateKey[] {
    if (services && !store) return ['appointments', 'quotes', 'sales', 'support'];
    return ['sales', 'support', 'quotes', 'appointments'];
}

/** El tablero que arma una plantilla, listo para revisar en el editor antes de crearlo. */
export function templateDraft(key: BoardTemplateKey, name: string, labels: readonly string[]): BoardDraft {
    const colors = BOARD_TEMPLATES[key];
    return { name, shared: true, moveTo: {}, columns: labels.map((label, i) => ({ uid: uid(), key: null, label, color: colors[i] ?? 'gray' })) };
}
