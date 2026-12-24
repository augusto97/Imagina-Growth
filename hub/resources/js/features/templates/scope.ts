import type { TFunction } from 'i18next';
import { createContext, useContext } from 'react';

/*
 * De qué habla un mensaje (0.84.0): el contacto, el negocio y los enlaces están en todos los envíos; un carrito, un pedido o una
 * cita, solo en algunos. El hub lo calcula por plantilla (`TemplateNeeds`) y aquí se usa para no ofrecer en una campaña lo que
 * saldría vacío, y para poner primero en cada automatización lo que sirve para como empieza.
 */

/** Dónde se edita el mensaje: en una campaña o suelto, en Plantillas. */
export type MessageScope = 'campaign' | 'library';

export const MessageScopeContext = createContext<MessageScope>('library');

export function useMessageScope(): MessageScope {
    return useContext(MessageScopeContext);
}

/** Los datos que solo existen en automatizaciones: salen de como empezó cada una. */
export const AUTOMATION_DATA = ['carrito', 'pedido', 'producto', 'envio', 'cita', 'paquete', 'lead', 'cotizacion', 'cobro', 'suscripcion', 'caso', 'evento'];

/** ¿Ese texto o bloque muestra datos que solo hay en automatizaciones? */
export function usesAutomationData(content: string): boolean {
    return new RegExp(`\\{[{%][^}]*(?<![\\w.])(?:${AUTOMATION_DATA.join('|')})\\.`).test(content);
}

/** «un carrito», «un pedido y un cupón». Un pedido que espera el pago ya es un pedido: no se repite. */
export function dataWords(t: TFunction, data: string[]): string {
    const words = data.filter((d) => (d !== 'pedido' || !data.includes('pago')) && (d !== 'cobro' || !data.includes('cobro_pendiente'))).map((d) => t(`templates.data.${d}`, { defaultValue: d }));
    const last = words.pop() ?? '';
    return words.length === 0 ? last : t('templates.data.list', { list: words.join(', '), last });
}
