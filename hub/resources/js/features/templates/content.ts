import type { TemplateCategory, TemplateChannel, TemplateCheck, WaSlots, WaSource, WaVariables } from './api';
import { estimateSms, measureSms, smsOverflow, type SmsLimits } from './sms';

/* Reglas que el editor muestra en vivo, iguales a las del servidor (TemplateChecks.php). */

export interface SmsInfo {
    encoding: 'GSM-7' | 'UCS-2';
    length: number;
    segments: number;
}

/** Partes de un SMS tal cual: 160/153 caracteres en GSM-7; 70/67 si una letra no está en GSM-7 (`sms.ts`). */
export function smsSegments(text: string): SmsInfo {
    const m = measureSms(text);
    return { encoding: m.encoding, length: m.length, segments: Math.max(1, m.segments) };
}

function usesVariable(body: string, variable: string): boolean {
    const escaped = variable.replace(/\./g, '\\.');
    return new RegExp(`\\{\\{[^}]*${escaped}`).test(body);
}

export interface DraftForChecks {
    channel: TemplateChannel;
    category: TemplateCategory;
    subject?: string | null;
    preheader?: string | null;
    body?: string | null; // HTML o MJML del correo, o el texto del SMS
    /** SMS: para contar el peor caso como el hub (sin ellos, el texto tal cual). */
    smsLimits?: SmsLimits | null;
    smsAllowMultipart?: boolean;
}

/** El largo del asunto y del preencabezado antes de que se corten en la bandeja de entrada (`TemplateChecks`). */
export const SUBJECT_MAX = 80;
export const PREHEADER_MAX = 120;
/** Cada variable cuenta como un nombre corto al medir el asunto y el preencabezado. */
export const VARIABLE_LENGTH = 10;
/**
 * Gmail corta el correo de más de 102 KB y esconde el final, con el enlace para darse de baja: se avisa antes, con espacio
 * para los enlaces rastreados y los productos de cada persona (0.63.0, `TemplateChecks::EMAIL_HEAVY_BYTES`).
 */
export const EMAIL_HEAVY_BYTES = 90_000;

/**
 * El largo que ve quien recibe el asunto o el preencabezado: sin las etiquetas `{% … %}` y cada variable como un nombre
 * corto. «Hola{% if contacto.nombre != "" %} {{ contacto.nombre }}{% endif %}, …» no cuenta como 110 letras (0.63.0).
 */
export function visibleLength(text: string): number {
    const visible = text.replace(/\{%[\s\S]*?%\}/g, '').replace(/\{\{[\s\S]*?\}\}/g, 'x'.repeat(VARIABLE_LENGTH));
    return Array.from(visible.trim()).length;
}

/** Revisiones rápidas mientras se escribe (el servidor hace la revisión completa al guardar). */
export function liveChecks(draft: DraftForChecks): TemplateCheck[] {
    const out: TemplateCheck[] = [];
    const body = draft.body ?? '';
    if (draft.channel === 'email') {
        const subject = (draft.subject ?? '').trim();
        if (subject === '') out.push({ level: 'error', code: 'subject_missing', message: 'subject_missing' });
        else if (visibleLength(subject) > SUBJECT_MAX) out.push({ level: 'warning', code: 'subject_long', message: 'subject_long' });
        if (visibleLength(draft.preheader ?? '') > PREHEADER_MAX) out.push({ level: 'warning', code: 'preheader_long', message: 'preheader_long' });
        if (new TextEncoder().encode(body).length > EMAIL_HEAVY_BYTES) out.push({ level: 'warning', code: 'email_heavy', message: 'email_heavy' });
        if (draft.category === 'marketing' && body.trim() !== '' && !usesVariable(body, 'enlaces.baja')) {
            out.push({ level: 'error', code: 'unsubscribe_missing', message: 'unsubscribe_missing' });
        }
        if (usesPlaceholderImage(body)) out.push({ level: 'warning', code: 'placeholder_image', message: 'placeholder_image' });
    }
    if (draft.channel === 'sms') {
        if (body.trim() === '') out.push({ level: 'error', code: 'body_missing', message: 'body_missing' });
        const info = estimateSms(body, draft.smsLimits);
        if (body.trim() !== '' && smsOverflow(info, draft.smsAllowMultipart ?? false)) out.push({ level: 'error', code: 'sms_too_long', message: 'sms_too_long' });
        if (info.encoding === 'UCS-2') out.push({ level: 'warning', code: 'sms_unicode', message: 'sms_unicode' });
        if (draft.category === 'marketing' && body.trim() !== '' && !/\b(baja|stop|salir)\b/i.test(body)) {
            out.push({ level: 'error', code: 'sms_optout_missing', message: 'sms_optout_missing' });
        }
    }
    return out;
}

/** ¿Quedó alguna de las imágenes de muestra de los bloques del editor (`/images/email/placeholder-…`)? */
export function usesPlaceholderImage(body: string): boolean {
    return /\/images\/email\/placeholder-[a-z]+\.png/.test(body);
}

/** Inserta texto en la posición del cursor y devuelve el valor y el nuevo cursor. */
export function insertAt(value: string, start: number, end: number, insertion: string): { value: string; caret: number } {
    const from = Math.max(0, Math.min(start, value.length));
    const to = Math.max(from, Math.min(end, value.length));
    return { value: value.slice(0, from) + insertion + value.slice(to), caret: from + insertion.length };
}

/** Ranuras de WhatsApp que todavía no tienen variable. */
export function missingWaSlots(slots: WaSlots, mapping: WaVariables): string[] {
    const missing: string[] = [];
    for (const part of ['header', 'body'] as const) {
        for (const key of slots[part]) {
            if (!(mapping[part]?.[key] ?? '').trim()) missing.push(`${part}.${key}`);
        }
    }
    for (const b of slots.buttons) {
        if (b.needs_value && !(mapping.buttons?.[String(b.index)] ?? '').trim()) missing.push(`buttons.${b.index}`);
    }
    if (slots.header_media && !(mapping.header_media ?? '').trim()) missing.push('header_media');
    return missing;
}

/** Texto de la plantilla de WhatsApp con los parámetros resueltos (vista previa en burbuja). */
export function fillWaText(text: string, values: string[] | Record<string, string>): string {
    return text.replace(/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/g, (_, key: string) => {
        const value = Array.isArray(values) ? values[Number(key) - 1] : values[key];
        return value ?? `{{${key}}}`;
    });
}

/** Correo nuevo en blanco: encabezado, texto, botón y el pie legal obligatorio. */
export const BLANK_EMAIL_MJML = `<mjml>
  <mj-head>
    <mj-attributes>
      <mj-all font-family="Inter, Helvetica, Arial, sans-serif" />
      <mj-text padding="8px 0" />
      <mj-section background-color="#ffffff" />
    </mj-attributes>
  </mj-head>
  <mj-body background-color="#f3f4f6" width="600px">
    <mj-section padding="24px 24px 8px">
      <mj-column>
        <mj-text align="center" font-size="20px" font-weight="700" color="#111827">{{ tienda.nombre }}</mj-text>
      </mj-column>
    </mj-section>
    <mj-section padding="8px 24px">
      <mj-column>
        <mj-text font-size="24px" line-height="32px" font-weight="700" color="#111827">Hola {{ contacto.nombre | default: 'hola' }}</mj-text>
        <mj-text font-size="16px" line-height="24px" color="#111827">Escribe aquí tu mensaje.</mj-text>
        <mj-button href="{{ tienda.url }}" background-color="#111827" color="#ffffff" border-radius="8px" font-size="16px" font-weight="600" inner-padding="14px 28px">Ir a la tienda</mj-button>
      </mj-column>
    </mj-section>
    <mj-section padding="24px 24px 32px">
      <mj-column>
        <mj-divider border-color="#e5e7eb" border-width="1px" padding="0 0 16px" />
        <mj-text align="center" font-size="12px" line-height="18px" color="#6b7280">Recibes este correo porque aceptaste recibir novedades de {{ tienda.nombre }}.<br>{{ tienda.nombre }} · {{ tienda.direccion }} · {{ tienda.contacto }}<br><a href="{{ enlaces.preferencias }}" style="color:#6b7280">Preferencias</a> · <a href="{{ enlaces.baja }}" style="color:#6b7280">Darte de baja</a></mj-text>
      </mj-column>
    </mj-section>
  </mj-body>
</mjml>`;

/** El texto de una plantilla aprobada de WhatsApp por partes (encabezado, cuerpo, pie y botones), para la vista previa. */
export function waBodyOf(source: WaSource | undefined): { header?: string; body: string; footer?: string; buttons: string[]; urlButtons: boolean[] } | undefined {
    if (!source) return undefined;
    const header = source.components.find((c) => c.type.toUpperCase() === 'HEADER');
    const body = source.components.find((c) => c.type.toUpperCase() === 'BODY');
    const footer = source.components.find((c) => c.type.toUpperCase() === 'FOOTER');
    const buttons = source.components.find((c) => c.type.toUpperCase() === 'BUTTONS');
    return {
        ...(header?.text ? { header: header.text } : {}),
        body: body?.text ?? '',
        ...(footer?.text ? { footer: footer.text } : {}),
        buttons: (buttons?.buttons ?? []).map((b) => b.text ?? ''),
        urlButtons: (buttons?.buttons ?? []).map((b) => b.type.toUpperCase() === 'URL'),
    };
}

/** Si un texto lleva Liquid (`{{ … }}` o `{% … %}`): solo entonces vale la pena mostrar cómo se ve con datos (0.59.0). */
export function hasLiquid(text: string): boolean {
    return /\{\{[^}]*\}\}|\{%[^%]*%\}/.test(text);
}

/** Las variables más comunes en palabras, para mostrar el texto de la galería sin Liquid («Hola Laura…»). */
export function humanizeLiquid(text: string, business: string): string {
    return text
        .replace(/\{%[^%]*%\}/g, '')
        .replace(/\{\{\s*([a-z_]+)\.([a-z_]+)[^}]*\}\}/g, (_, group: string, field: string) => {
            if (group === 'contacto' && field === 'nombre') return 'Laura';
            if (group === 'tienda' && field === 'nombre') return business;
            return `[${field.replace(/_/g, ' ')}]`;
        })
        .replace(/\s+\n/g, '\n')
        .trim();
}

/**
 * El texto de una plantilla como lo leería el cliente (0.61.0), para las miniaturas y la lista: cada variable con su
 * dato de ejemplo (`examples`: `contacto.nombre` → «Laura»), con su nombre entre corchetes si no hay ejemplo, sin la
 * lógica `{% … %}` y sin una variable cortada al final (la lista del hub trae el inicio del texto: «Hola {{ cup»). Si se
 * cortó algo, termina en «…».
 */
export function readableExcerpt(text: string | null | undefined, opts: { business: string; examples?: Record<string, string>; max?: number }): string {
    if (!text) return '';
    let body = text;
    let clipped = false;
    // Una variable o una etiqueta sin cerrar al final: se quita.
    const open = Math.max(body.lastIndexOf('{{'), body.lastIndexOf('{%'));
    if (open >= 0) {
        const rest = body.slice(open);
        if (!/\}\}|%\}/.test(rest)) {
            body = body.slice(0, open);
            clipped = true;
        }
    }
    if (body.endsWith('…')) {
        body = body.slice(0, -1);
        clipped = true;
    }
    const out = body
        .replace(/\{%[^%]*%\}/g, '')
        // Los {{1}} de una plantilla de Meta: no se sabe qué dato va ahí.
        .replace(/\{\{\s*\d+\s*\}\}/g, '…')
        .replace(/\{\{\s*([a-z_]+(?:\.[a-z_]+)*)[^}]*\}\}/gi, (_, path: string) => {
            const example = opts.examples?.[path];
            if (example !== undefined && example !== '') return example;
            if (path === 'contacto.nombre') return 'Laura';
            if (path === 'tienda.nombre') return opts.business;
            const field = path.split('.').pop() ?? path;
            return `[${field.replace(/_/g, ' ')}]`;
        })
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
    const max = opts.max ?? 0;
    if (max > 0 && out.length > max) {
        return `${out.slice(0, max).trimEnd()}…`;
    }
    return clipped && out !== '' ? `${out.trimEnd()}…` : out;
}

/** Los ejemplos del catálogo de variables por ruta (`contacto.nombre` → «Laura»), para `readableExcerpt`. */
export function examplesFrom(groups: readonly { items: readonly { expr: string; example?: string | null }[] }[] | undefined): Record<string, string> {
    const out: Record<string, string> = {};
    for (const g of groups ?? []) {
        for (const item of g.items) {
            const m = /^\{\{\s*([a-z_]+(?:\.[a-z_]+)*)/i.exec(item.expr.trim());
            if (m?.[1] && item.example) out[m[1]] = item.example;
        }
    }
    return out;
}
