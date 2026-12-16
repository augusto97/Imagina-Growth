import { describe, expect, it } from 'vitest';
import type { WaTemplate } from '@/features/channels/api';
import { metaParts } from './metaParts';

describe('metaParts', () => {
    it('saca el encabezado, el cuerpo, el pie y los botones de una plantilla de Meta', () => {
        const components: WaTemplate['components'] = [
            { type: 'HEADER', format: 'TEXT', text: 'Tu pedido' },
            { type: 'BODY', text: 'Hola {{1}}, tu pedido {{2}} va en camino.' },
            { type: 'FOOTER', text: 'Pinturas Demo' },
            {
                type: 'BUTTONS',
                buttons: [
                    { type: 'URL', text: 'Ver el pedido', url: 'https://tienda.co/{{1}}' },
                    { type: 'QUICK_REPLY', text: 'Gracias' },
                    { type: 'voice_call', text: 'Llamar' },
                ],
            },
        ];
        expect(metaParts({ components })).toEqual({
            header: 'Tu pedido',
            body: 'Hola {{1}}, tu pedido {{2}} va en camino.',
            footer: 'Pinturas Demo',
            buttons: [
                { text: 'Ver el pedido', url: true, call: false },
                { text: 'Gracias', url: false, call: false },
                { text: 'Llamar', url: false, call: true },
            ],
        });
    });

    it('acepta los tipos en minúsculas y una plantilla sin cuerpo', () => {
        const components = [{ type: 'body', text: 'Hola' }] as unknown as WaTemplate['components'];
        expect(metaParts({ components }).body).toBe('Hola');
        expect(metaParts({ components: [] })).toEqual({ header: null, body: '', footer: null, buttons: [] });
    });
});
