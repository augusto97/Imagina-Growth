import type { TemplateChannel, TemplateSummary } from './api';
import { waStateOf, type WaState } from './WaStatus';

/*
 * La lista de plantillas (modulos.md M08): cuadrícula o lista y los filtros. Desde la 0.84.0 el canal y lo que dijo Meta son una sola
 * fila («Todas · WhatsApp · Correo · En revisión»). Lógica pura con pruebas (listView.test.ts).
 */

export type TemplatesView = 'grid' | 'list';

/** `?vista=lista` o `?vista=cuadricula`; sin decirlo, la cuadrícula en una pantalla grande y la lista en el celular (cabe el triple). */
export function templatesView(raw: string | null, phone = false): TemplatesView {
    if (raw === 'lista') return 'list';
    if (raw === 'cuadricula') return 'grid';
    return phone ? 'list' : 'grid';
}

export type WaGroup = 'approved' | 'pending' | 'problem' | 'draft';
/** Los grupos que se ofrecen como filtro: los que piden mirar algo. «Aprobadas» sería casi todas. */
export const WA_GROUPS = ['pending', 'problem', 'draft'] as const;

/** En qué grupo de la aprobación cae una plantilla de WhatsApp (las de solo texto, sin número oficial, cuentan como listas). */
export function waGroup(state: WaState | null): WaGroup | null {
    switch (state) {
        case null:
            return null;
        case 'approved':
        case 'text_only':
            return 'approved';
        case 'pending':
            return 'pending';
        case 'rejected':
        case 'paused':
        case 'disabled':
            return 'problem';
        default:
            return 'draft';
    }
}

/** Lo que se está viendo: todas, un canal o un grupo de WhatsApp según Meta. */
export type TemplateFilter = 'all' | TemplateChannel | (typeof WA_GROUPS)[number];

export interface Connected {
    connected: boolean;
    textOnly: boolean;
}

const groupOf = (tpl: TemplateSummary, wa: Connected) => (tpl.status === 'archived' ? null : waGroup(waStateOf(tpl, wa.connected, wa.textOnly)));

export function matches(tpl: TemplateSummary, filter: TemplateFilter, wa: Connected): boolean {
    if (filter === 'all') return true;
    return (WA_GROUPS as readonly string[]).includes(filter) ? groupOf(tpl, wa) === filter : tpl.channel === filter;
}

/** Los filtros de la fila con cuántas hay en cada uno: solo los que tienen algo, y el elegido aunque se quede vacío. */
export function filterOptions(all: readonly TemplateSummary[], current: TemplateFilter, wa: Connected): { value: TemplateFilter; count: number }[] {
    const options: TemplateFilter[] = ['whatsapp', 'email', 'sms', ...WA_GROUPS];
    const counted = options.map((value) => ({ value, count: all.filter((tpl) => matches(tpl, value, wa)).length }));
    return [{ value: 'all', count: all.length }, ...counted.filter((o) => o.value === current || (o.count > 0 && !(o.count === all.length && isChannel(o.value))))];
}

export const isChannel = (value: TemplateFilter): value is TemplateChannel => value === 'whatsapp' || value === 'email' || value === 'sms';
