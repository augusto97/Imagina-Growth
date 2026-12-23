import { describe, expect, it } from 'vitest';
import type { VariableGroup } from './api';
import { AUTOMATION_BLOCKS, blocksFor, EMAIL_BLOCKS, type BlockContext } from './editor/blocks';
import { groupsFor } from './editor/VariablePicker';
import { usesAutomationData } from './scope';

/* En una campaña no se ofrece lo que solo hay en automatizaciones (0.84.0, M7): a todas las personas les saldría vacío. */

const ctx: BlockContext = { brand: '#4f46e5', onBrand: '#ffffff', origin: 'https://growth.test', t: (key: string) => key };
const groups = ['contacto', 'tienda', 'carrito', 'cupon', 'pedido', 'producto', 'recomendaciones', 'catalogo', 'cita', 'lead', 'enlaces'].map(
    (key): VariableGroup => ({ key, label: key, items: [] }),
);

describe('un mensaje de campaña', () => {
    it('«Variable» no ofrece el carrito, el pedido ni la cita; en Plantillas sí', () => {
        expect(groupsFor(groups, 'store', 'campaign').map((g) => g.key)).toEqual(['contacto', 'tienda', 'cupon', 'recomendaciones', 'catalogo', 'enlaces']);
        expect(groupsFor(groups, 'services', 'campaign').map((g) => g.key)).toEqual(['contacto', 'tienda', 'enlaces']);
        expect(groupsFor(groups, 'store').map((g) => g.key)).toContain('carrito');
    });

    it('tampoco los bloques del correo que los muestran, y la lista de esos bloques está completa', () => {
        const both = { store: true, services: true };
        const ids = blocksFor(both, 'campaign').map((b) => b.id);
        expect(ids).not.toContain('igr-cart');
        expect(ids).toContain('igr-coupon');
        expect(blocksFor(both)).toHaveLength(EMAIL_BLOCKS.length);
        expect(EMAIL_BLOCKS.filter((b) => usesAutomationData(b.content(ctx))).map((b) => b.id)).toEqual(AUTOMATION_BLOCKS);
    });

    it('reconoce el dato en una variable, una condición o un recorrido, y no en un texto', () => {
        expect(usesAutomationData('Hola {{ contacto.nombre }}, tu carrito. te espera')).toBe(false);
        expect(usesAutomationData('{{ carrito.subtotal | moneda }}')).toBe(true);
        expect(usesAutomationData('{% for item in carrito.items limit: 6 %}')).toBe(true);
        expect(usesAutomationData('{% if pedido.metodo_pago != "" %}')).toBe(true);
    });
});
