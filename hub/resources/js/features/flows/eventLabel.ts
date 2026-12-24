import type { TFunction } from 'i18next';

/** El nombre de algo que pasa («Pedido pagado»), nunca su clave. Va aparte del catálogo: quien solo necesita el nombre no carga los textos de todo el constructor. */
export function eventLabel(t: TFunction, event: string): string {
    return t(`flows.events.${event.replace(/\./g, '_')}`, { defaultValue: event });
}
