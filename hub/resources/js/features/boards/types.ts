import type { InboxChannel } from '@/features/inbox/types';

/* Tableros con columnas propias (0.43.0, modulos.md M11): cada asesor arma sus columnas y mueve a las personas. */

export type BoardColor = 'gray' | 'blue' | 'green' | 'yellow' | 'orange' | 'red' | 'purple' | 'pink';

export interface BoardColumnSummary {
    key: string;
    label: string;
    color: BoardColor;
    count: number;
}

export interface BoardSummary {
    id: string;
    name: string;
    /** Compartido con el equipo; si no, solo lo ve quien lo creó. */
    shared: boolean;
    mine: boolean;
    /** Cambiar el nombre, las columnas o borrarlo: quien lo creó o quien administra la bandeja. */
    can_edit: boolean;
    columns: BoardColumnSummary[];
    total: number;
}

export interface BoardLimits {
    boards: number;
    columns: number;
    label: number;
    name: number;
    cards: number;
}

export interface BoardsResponse {
    data: BoardSummary[];
    limits: BoardLimits;
    colors: BoardColor[];
    can_manage_all: boolean;
}

export interface BoardCardChat {
    id: string;
    channel: InboxChannel | null;
    status: string;
    last_message_at: string | null;
    awaiting: boolean;
    unread: number;
    assignee: string | null;
}

export interface BoardCard {
    id: string;
    contact: { id: string; name: string | null; phone: string | null };
    /** El último chat de la persona que quien mira puede abrir. */
    chat: BoardCardChat | null;
    moved_at: string | null;
    moved_by: string | null;
}

export interface BoardColumn extends BoardColumnSummary {
    cards: BoardCard[];
}

export interface BoardDetail extends Omit<BoardSummary, 'columns'> {
    columns: BoardColumn[];
}

/** Un tablero visto desde el chat: sus columnas y en cuál está esta persona (null = no está). */
export interface ChatBoard {
    id: string;
    name: string;
    columns: { key: string; label: string; color: BoardColor }[];
    card: { id: string; column: string } | null;
}

/** Una columna mientras se edita: `key` null = nueva (el servidor le da su clave). */
export interface ColumnDraft {
    uid: string;
    key: string | null;
    label: string;
    color: BoardColor;
}

export interface BoardDraft {
    name: string;
    shared: boolean;
    columns: ColumnDraft[];
    /** Columnas quitadas que tenían personas → la columna a la que pasan. */
    moveTo: Record<string, string>;
}
