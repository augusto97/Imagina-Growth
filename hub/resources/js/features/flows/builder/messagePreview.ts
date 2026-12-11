import type { TFunction } from 'i18next';
import { BLANK_EMAIL_MJML } from '@/features/templates/content';
import type { GraphNode, TemplateOption } from '../types';

/*
 * El mensaje de un paso de envío (M3 de la revisión de diciembre): qué plantilla usa, su texto con las variables en
 * palabras, en qué va la aprobación de Meta y los enlaces para editarla o crear una ahí mismo y volver al paso.
 * Lógica pura: la usan el panel del paso (StepMessage.tsx), el lienzo y la lista del celular (describe.ts).
 */

export type StepChannel = 'whatsapp' | 'email' | 'sms';

export function stepChannel(type: string): StepChannel | null {
    return type === 'send_whatsapp' ? 'whatsapp' : type === 'send_email' ? 'email' : type === 'send_sms' ? 'sms' : null;
}

/** La plantilla del paso: la elegida o, si el paso la pide por su clave de la biblioteca, la instalada con esa clave. */
export function stepTemplate(node: GraphNode, templates: TemplateOption[] | undefined): TemplateOption | undefined {
    const channel = stepChannel(node.type);
    if (!channel || !templates) return undefined;
    const own = templates.filter((tpl) => tpl.channel === channel);
    const c = node.config;
    return own.find((tpl) => tpl.id === c.template_id) ?? own.find((tpl) => tpl.library_key !== null && tpl.library_key === c.template_key);
}

export type MessagePart = { kind: 'text'; text: string } | { kind: 'var'; label: string };

/** «contacto.nombre» → «nombre»; «tienda.nombre» → «nombre de tu negocio»; lo desconocido, su último nombre sin guiones. */
export function varLabel(t: TFunction, expression: string): string {
    const path = expression.split('|')[0]?.trim() ?? '';
    const parts = path.split('.').filter(Boolean);
    if (parts.length === 0) return expression.trim();
    const field = parts.at(-1) ?? path;
    const fallback = field.replace(/_/g, ' ');
    return parts.length < 2 ? fallback : t(`flows.stepMessage.vars.${parts[0]}_${parts.slice(1).join('_')}`, { defaultValue: fallback });
}

/** El texto en trozos: lo escrito y cada variable con su nombre en palabras (las etiquetas `{% %}` no se muestran). */
export function messageParts(t: TFunction, text: string): MessagePart[] {
    const clean = text.replace(/\{%-?[\s\S]*?-?%\}/g, '');
    const out: MessagePart[] = [];
    const re = /\{\{-?\s*([\s\S]*?)\s*-?\}\}/g;
    let last = 0;
    for (let m = re.exec(clean); m !== null; m = re.exec(clean)) {
        if (m.index > last) out.push({ kind: 'text', text: clean.slice(last, m.index) });
        out.push({ kind: 'var', label: varLabel(t, m[1] ?? '') });
        last = m.index + m[0].length;
    }
    if (last < clean.length) out.push({ kind: 'text', text: clean.slice(last) });
    return out.filter((p) => p.kind === 'var' || p.text !== '');
}

/** El comienzo del mensaje en una sola línea, con las variables entre corchetes, para el paso del lienzo. */
export function messageExcerpt(t: TFunction, text: string | null | undefined, max = 140): string | null {
    if (!text) return null;
    const flat = messageParts(t, text)
        .map((p) => (p.kind === 'var' ? `[${p.label}]` : p.text))
        .join('')
        .replace(/\s+/g, ' ')
        .trim();
    if (flat === '') return null;
    return flat.length > max ? `${flat.slice(0, max - 1).trimEnd()}…` : flat;
}

export type MetaState = 'approved' | 'pending' | 'rejected' | 'paused' | 'disabled' | 'notSent';

/** En qué va la aprobación de Meta de una plantilla de WhatsApp (null en correo y SMS). */
export function metaState(tpl: Pick<TemplateOption, 'channel' | 'wa_status'>): MetaState | null {
    if (tpl.channel !== 'whatsapp') return null;
    switch (tpl.wa_status) {
        case 'APPROVED':
            return 'approved';
        case 'PENDING':
        case 'IN_APPEAL':
            return 'pending';
        case 'REJECTED':
            return 'rejected';
        case 'PAUSED':
            return 'paused';
        case undefined:
        case null:
            return 'notSent';
        default:
            return 'disabled';
    }
}

/** A dónde vuelve el editor de plantillas: este flujo con el paso abierto. */
export function backPath(ws: string, flowId: string, nodeId: string): string {
    return `/w/${ws}/flujos/${flowId}?paso=${encodeURIComponent(nodeId)}`;
}

/** El editor de la plantilla con la vuelta al paso (`volver`, la respeta el editor de plantillas). */
export function editorPath(ws: string, templateId: string, back: string): string {
    return `/w/${ws}/plantillas/${templateId}?volver=${encodeURIComponent(back)}`;
}

const NAME_MAX = 100;

/** Lo que se crea al tocar «Crear mensaje» en un paso: el canal, un nombre del flujo y el paso, y el tipo del paso. */
export function newTemplateInput(channel: StepChannel, name: string, kind: string) {
    const category: 'marketing' | 'utility' | 'transactional' = kind === 'utility' || kind === 'transactional' ? kind : 'marketing';
    const trimmed = name.trim().slice(0, NAME_MAX);
    return {
        channel,
        name: trimmed,
        category,
        ...(channel === 'email' ? { subject: '', body_mjml: BLANK_EMAIL_MJML } : {}),
        ...(channel === 'sms' ? { body_text: '{{ tienda.nombre }}: ' } : {}),
    };
}

/** El paso con la plantilla nueva (deja de pedirla por la clave de la biblioteca). */
export function withTemplate(config: Record<string, unknown>, templateId: string): Record<string, unknown> {
    return { ...config, template_id: templateId, template_key: null };
}
