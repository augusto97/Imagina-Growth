import { usesCalling, VOICE_CALL_DEFAULT_DAYS, VOICE_CALL_TEXT_MAX } from '@/features/channels/templates';
import type { WaButton, WaCompose } from '../api';

/*
 * Llamadas de WhatsApp en el editor de una sola pantalla (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): el botón
 * «Llamar por WhatsApp» y «Pedir permiso para llamar», con las mismas reglas que Las de Meta (`features/channels/templates.ts`
 * y `WaTemplateBuilder` en el hub): un solo botón de llamar, de hasta 20 letras, y el permiso sin otros botones. Solo se
 * ofrecen con las llamadas activas en un número oficial (`calls`); lo que la plantilla ya traía se puede dejar o quitar.
 */

export { usesCalling, VOICE_CALL_DAYS, VOICE_CALL_DEFAULT_DAYS, VOICE_CALL_TEXT_MAX } from '@/features/channels/templates';

/** Los tipos de botón que ofrece el editor: «Llamar por WhatsApp» con las llamadas activas, o si este botón ya lo es. */
export function composeButtonTypes(compose: WaCompose, calls: boolean, current?: WaButton['type']): WaButton['type'][] {
    const base: WaButton['type'][] = ['QUICK_REPLY', 'URL'];
    if (current === 'VOICE_CALL') return [...base, 'VOICE_CALL'];
    const taken = compose.buttons.some((b) => b.type === 'VOICE_CALL');
    return calls && !taken ? [...base, 'VOICE_CALL'] : base;
}

/** Cambia el tipo de un botón; el de llamar nace con su texto y los 7 días de Meta (y pierde el enlace). */
export function withButtonType(button: WaButton, type: WaButton['type'], voiceText: string): WaButton {
    if (type === 'VOICE_CALL') {
        const text = button.text.trim() === '' || button.text.length > VOICE_CALL_TEXT_MAX ? voiceText : button.text;
        return { type, text, ttl_days: button.ttl_days ?? VOICE_CALL_DEFAULT_DAYS };
    }
    const rest: WaButton = { ...button, type };
    delete rest.ttl_days;
    return rest;
}

/** «Pedir permiso para llamar»: con el permiso no van otros botones (Meta pone el suyo). */
export function withPermission(compose: WaCompose, on: boolean): WaCompose {
    return on ? { ...compose, call_permission: true, buttons: [] } : { ...compose, call_permission: false };
}

/** ¿Se puede agregar otro botón? Hasta 3, y ninguno con el permiso para llamar. */
export function canAddButton(compose: WaCompose): boolean {
    return compose.buttons.length < 3 && !compose.call_permission;
}

export type BubbleButton = { text: string; kind: 'reply' | 'url' | 'call' };

/**
 * Los botones de la burbuja como los ve el cliente: los del editor con su icono (enlace, respuesta o llamada) y, con el
 * permiso para llamar, el botón que pone Meta (`permissionText`).
 */
export function bubbleButtons(compose: WaCompose, permissionText: string): BubbleButton[] {
    if (compose.call_permission) return [{ text: permissionText, kind: 'call' }];
    return compose.buttons
        .filter((b) => b.text.trim() !== '')
        .map((b) => ({ text: b.text, kind: b.type === 'URL' ? 'url' : b.type === 'VOICE_CALL' ? 'call' : 'reply' }));
}

/** Trae llamadas pero ya no se ofrecen (llamadas apagadas o solo WhatsApp no oficial): no salen hasta quitarlas o activarlas. */
export function callsOff(compose: WaCompose, calls: boolean): boolean {
    return !calls && usesCalling(compose);
}

/**
 * La burbuja de un WhatsApp escrito en el editor (con `wa_compose`), tal como la devuelve la vista previa: el texto ya
 * armado con los datos de ejemplo, su pie y sus botones. Sin texto armado o sin `wa_compose`, `null` (es una plantilla
 * aprobada de Meta y se arma con sus partes).
 */
export function writtenWaBubble(
    result: { text: string | null; wa_compose?: WaCompose | null },
    permissionText: string,
): { body: string; footer: string | null; buttons: { text: string; url: boolean; call: boolean }[] } | null {
    const compose = result.wa_compose;
    if (!compose || !result.text || result.text.trim() === '') return null;
    return {
        body: result.text,
        footer: compose.footer ?? null,
        buttons: bubbleButtons(compose, permissionText).map((b) => ({ text: b.text, url: b.kind === 'url', call: b.kind === 'call' })),
    };
}
