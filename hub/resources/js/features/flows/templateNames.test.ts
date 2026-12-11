import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { secondPurchaseText, summarize, templateKeyName, triggerText } from './catalog';

const t = i18n.t.bind(i18n);

describe('cero claves técnicas en las automatizaciones (0.28.0, M4)', () => {
    it('un texto de la biblioteca se ve por su nombre, nunca por su clave', () => {
        expect(templateKeyName(t, 'wa_abandoned_cart_1')).toBe('Carrito abandonado · recordatorio por WhatsApp');
        expect(templateKeyName(t, 'clave_que_no_existe')).toBe('Un texto de la biblioteca');
        // La ayuda del paso cuando la plantilla no está instalada.
        const help = t('flows.config.libraryKey', { key: 'wa_abandoned_cart_1' });
        expect(help).toContain('Carrito abandonado · recordatorio por WhatsApp');
        expect(help).not.toContain('wa_');
        expect(t('flows.config.libraryKey', { key: 'clave_que_no_existe' })).not.toContain('clave_que_no_existe');
        // El resumen del paso en el lienzo.
        expect(summarize(t, { id: 'a', type: 'send_whatsapp', config: { template_key: 'wa_cod_confirm' } }, undefined)).not.toContain('wa_');
    });

    it('«Segunda compra» dice los días que son lo normal en la tienda', () => {
        const trigger = { type: 'date' as const, attribute: 'second_purchase_due', offset_days: 0, hour: 10 };
        expect(secondPurchaseText(t, 0, '10', { days: 38, measured: true })).toContain('38 días sin volver (lo normal en tu tienda)');
        expect(secondPurchaseText(t, 5, '10', { days: 38, measured: true })).toContain('33 días');
        expect(secondPurchaseText(t, 0, '10', { days: 45, measured: false })).toContain('mientras tu tienda junta más segundas compras');
        expect(triggerText(t, trigger)).toBe('Cuando un cliente de una sola compra lleva sin volver lo normal en tu tienda, a las 10:00');
        expect(triggerText(t, trigger)).not.toContain('mediano');
    });
});
