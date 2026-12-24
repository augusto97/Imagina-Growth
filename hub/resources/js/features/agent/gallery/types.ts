import type { SheetPick } from '@/features/sheets/api';
import type { AgentAction, FieldType } from '../actions';

/*
 * Las acciones listas para elegir (0.90.0, docs/diseno/conexiones-abiertas.md §2.3, §2.4 y §3): lo que manda y recibe el hub
 * (`agent/action-gallery`, `agent/app-actions`, `agent/sheet-actions`) y los borradores de sus pantallas.
 */

/** De dónde sale lo que va en una columna: lo pregunta el agente (`field`) o lo pone la app. */
export const SOURCES = ['field', 'date', 'name', 'phone', 'email', 'chat', 'code'] as const;
export type Source = (typeof SOURCES)[number];

/** Con qué se arregla: a qué paso lleva el botón, o a dónde. */
export type Fix = 'connect' | 'sheet' | 'columns' | 'retry' | 'key' | 'address' | 'choose' | 'share' | 'text';

/** Lo que le pasó a una hoja o a otra app, en palabras. */
export interface Trouble {
    reason: string;
    text: string;
    fix: Fix | null;
}

/* ---- La hoja ---- */

export interface TableColumn {
    index: number;
    letter: string;
    /** Vacío: esa columna no se puede elegir, no hay con qué nombrarla. */
    title: string;
    n: number;
    of: number;
    filled: number;
    lookup: 'name' | 'code' | 'say' | 'private' | null;
    append: { source: Source | null; type: FieldType; required: boolean };
}

export interface SheetTable {
    empty: boolean;
    /** Desde cero. */
    header_row: number;
    /** Si no, la primera fila ya parece un dato. */
    titled: boolean;
    title_rows: { row: number; text: string }[];
    columns: TableColumn[];
    /** `cells`: por la posición de la columna. */
    rows: { row: number; cells: Record<number, string> | string[] }[];
    total: number;
    /** Cuántas filas no tienen nombre y toman el de arriba. */
    carried: number;
    cut: boolean;
    wide: boolean;
    read_at: string;
}

export type SheetSearch =
    | { ok: false; problem: Trouble }
    | {
          ok: true;
          found: boolean;
          level: 'equal' | 'contains' | 'similar' | 'none';
          total: number;
          titles: string[];
          rows: string[][];
          alike: string[];
          /** De hace cuántos minutos es la copia, si no se pudo leer la de ahora. */
          minutes: number | null;
          cut: boolean;
          /** Quitamos un texto que le daba órdenes a la IA. */
          removed: boolean;
      };

export interface SheetNote {
    ok: boolean;
    row: { title: string; value: string }[];
    /** Lo que el cliente leería antes de confirmar. */
    asks: string;
    /** El de la fila de prueba, si se escribió. */
    code: string | null;
    problem?: Trouble;
}

/** Lo que trae una acción de hojas guardada (`AgentAction.detail`). */
export interface SheetDetail {
    sheet: (SheetPick & { url: string }) | null;
    columns: { title: string; n: number; of: number; search?: boolean; source?: Source; field?: AskedField | null }[];
    /** En qué fila estaban los títulos, desde cero. */
    header_row?: number;
    /** Cuántas columnas dejó por fuera la persona (nunca cuáles). */
    hidden?: number;
    code?: string | null;
    problem: Trouble | null;
}

/* ---- Una app de la lista ---- */

export type AppGroup = 'tables' | 'automation' | 'team' | 'customers';

export interface AppInput {
    key: string;
    type: 'address' | 'secret' | 'text' | 'choice';
    /** Se guarda cifrada y no vuelve a salir. */
    secret: boolean;
    optional: boolean;
    /** La inventa la persona: se le ofrece una. */
    generate: boolean;
    label: string;
    help: string | null;
    placeholder: string | null;
    default: string | null;
    max: number;
    /** Donde suele estar esa app: si es otro lugar, se avisa. */
    host: string | null;
    /** Para encontrarla hay que escribir algo: qué escribir. */
    search: string | null;
    /** La que hay que elegir antes. */
    after: string | null;
    /** Va al lado de esa otra. */
    with: string | null;
    pattern: string | null;
    wrong: string | null;
    /** Si con esa clave no se puede traer la lista, se escribe. */
    manual: { label: string; help: string } | null;
}

/** Un dato que el agente le pregunta al cliente, como lo guarda el hub. */
export interface AskedField {
    key: string;
    label: string;
    type: FieldType;
    required: boolean;
    description: string | null;
    options?: string[];
    from_customer: boolean;
}

export interface AppField extends AskedField {
    example: string;
    /** La llamada lo nombra: se queda. */
    fixed: boolean;
}

export interface AppText {
    key: string;
    label: string;
    default: string;
    max: number;
    lines: number;
    optional: boolean;
}

export interface AppColumns {
    /** `say`: las que puede decir. `fill`: las de una tabla que se llenan. `send`: los nombres los pone la persona. */
    mode: 'say' | 'fill' | 'send';
    /** ¿Se traen de esa app? */
    reads: boolean;
    start: { title: string; source: Source; field: Partial<AppField> | null }[];
    /** Por el tipo que tiene cada columna allá (`*`, todas). */
    types: Record<string, { sources: Source[]; field: FieldType | null; asks: FieldType[] }>;
}

export interface GalleryApp {
    key: string;
    app: string;
    name: string;
    does: string;
    group: AppGroup;
    icon: string;
    search: string[];
    kind: 'read' | 'write';
    /** Lo que hay que saber antes de empezar. */
    needs: string | null;
    /** También se conecta con un enlace. */
    other: string | null;
    /** Los nombres de los botones van entre `**`. */
    steps: { text: string; url: string | null }[];
    after: string[];
    inputs: AppInput[];
    when: string;
    fields: AppField[];
    texts: AppText[];
    columns: AppColumns | null;
    /** Cómo empieza lo que confirma el cliente. */
    confirm: string | null;
    done: string | null;
    /** Qué va a pasar al probar. */
    test: string;
    success: string;
    /** Lo que debe contestar, si hay que armarlo allá. */
    example: unknown;
}

export interface AppOption {
    value: string;
    label: string;
    hint: string | null;
    /** Lo que queda elegido con ella (el embudo de una etapa). */
    with: Record<string, string> | null;
}

export interface AppOptions {
    options: AppOption[];
    manual: boolean;
    empty: string | null;
}

export interface AppTable {
    columns: {
        title: string;
        type: string | null;
        usable: boolean;
        guess: 'name' | 'code' | 'say' | 'private' | { source: Source | null; type: FieldType; required: boolean } | null;
    }[];
    rows: string[][];
    empty: string | null;
}

export interface AppTest {
    ok: boolean;
    text: string | null;
    /** Contestó bien, pero a medias. */
    warning: string | null;
    /** Lo que falta hacer allá. */
    after: string[];
    /** El enlace de lo que se creó. */
    open: string | null;
    values: Record<string, unknown>;
    found: boolean | null;
    http_status: number | null;
    ms: number;
    asks: string | null;
    problem: Trouble | null;
}

/** Lo que trae una acción hecha desde la lista (`AgentAction.detail`). */
export interface AppDetail {
    app: string;
    template: string;
    icon: string;
    /** `null`: la cambiaron toda con el editor de siempre. */
    setup: {
        inputs: Record<string, { value: string; label: string | null }>;
        texts: Record<string, string>;
        columns: { title: string; type?: string | null; search?: boolean; source?: Source; field?: AskedField | null }[];
    } | null;
    /** Las claves guardadas y, si son largas, cómo terminan. */
    saved: Record<string, string | null>;
    /** La dirección es la clave: está guardada y en `request.url` va solo su dominio. */
    address_kept: boolean;
    problem: Trouble | null;
}

/* ---- Los borradores ---- */

/** Un dato que pregunta el agente, mientras se arma. */
export interface AskedDraft {
    /** Su nombre corto: se decide al crearlo y ya no cambia, para no tener que probar otra vez por cambiarle el nombre. */
    key: string;
    label: string;
    type: FieldType;
    required: boolean;
    description: string;
    /** Separadas por comas. */
    options: string;
    from_customer: boolean;
    /** Con qué se prueba. */
    example: string;
}

/** Una columna que el agente puede decir. */
export interface SaidColumn {
    title: string;
    n: number;
    of: number;
    /** Por ella busca. */
    search: boolean;
}

/** Una columna que se llena. */
export interface FilledColumn {
    /** El de la lista en pantalla: el título se puede cambiar. */
    id: number;
    title: string;
    n: number;
    of: number;
    /** El tipo que tiene en esa app. */
    type: string | null;
    source: Source;
    field: AskedDraft | null;
}

/** Una columna que ya existe en la hoja o en la tabla de esa app, y lo que se propone para ella. */
export interface KnownColumn {
    title: string;
    n: number;
    of: number;
    /** A, B…: para distinguir dos con el mismo título. */
    letter: string | null;
    /** Lo que tiene en la primera fila llena. */
    example: string;
    say: 'name' | 'code' | 'say' | 'private' | null;
    fill: { source: Source | null; type: FieldType; required: boolean };
    type: string | null;
    /** Qué se le puede poner; vacío: no se puede llenar desde aquí. */
    sources: readonly Source[];
    asks: readonly FieldType[];
}

export type SheetUse = 'sheet_lookup' | 'sheet_append';

export interface SheetDraft {
    type: SheetUse;
    sheet: SheetPick | null;
    /** La fila de los títulos que dijo la persona (desde cero); `null`, la que encontramos. */
    row: number | null;
    /** La que se usó al elegir las columnas. */
    header: number;
    said: SaidColumn[];
    filled: FilledColumn[];
    name: string;
    when: string;
    confirm: string;
    done: string;
}

export interface AppDraft {
    template: string;
    /** Lo que se pegó o se eligió. Una clave vacía es la guardada. */
    inputs: Record<string, string>;
    /** Cómo se llama lo que se eligió de una lista. */
    labels: Record<string, string>;
    /** Las claves guardadas que se quitan. */
    forget: string[];
    fields: AskedDraft[];
    texts: Record<string, string>;
    said: SaidColumn[];
    filled: FilledColumn[];
    name: string;
    when: string;
    confirm: string;
    done: string;
}

/** Los tres pasos de todas: dónde (la hoja o la clave), qué (las columnas o los datos) y la prueba. */
export type WizardStep = 0 | 1 | 2;

/** Lo que falta o está mal: la clave de su texto («problems»), o el texto que ya trae el hub. */
export type Problem = { key: string; values?: Record<string, string | number> } | { text: string };
export type Problems = Record<string, Problem>;

/** Una acción de hojas o de la lista, con lo suyo a la vista. */
export const sheetDetail = (a: AgentAction): SheetDetail => a.detail as unknown as SheetDetail;
export const appDetail = (a: AgentAction): AppDetail => a.detail as unknown as AppDetail;
