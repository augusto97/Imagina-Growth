import { describe, expect, it } from 'vitest';
import type { VariableGroup } from '../api';
import { bracketMeanings, buildDictionary, extendDictionary, findToken, insertToken, sampleText, toLiquid, toTokens, usedTokens, waIssues } from './tokens';

const groups: VariableGroup[] = [
    {
        key: 'contacto',
        label: 'Contacto',
        items: [
            { expr: "{{ contacto.nombre | default: 'hola' }}", label: 'Nombre (con respaldo)', example: 'Laura' },
            { expr: '{{ contacto.ciudad }}', label: 'Ciudad', example: 'Manizales' },
        ],
    },
    { key: 'tienda', label: 'Tu negocio', items: [{ expr: '{{ tienda.nombre }}', label: 'Nombre del negocio', example: 'Pinturas La 14' }] },
    {
        key: 'pedido',
        label: 'Pedido',
        items: [
            { expr: '{{ pedido.total | moneda }}', label: 'Total', example: '$ 50.000' },
            { expr: "{% for item in carrito.items %}{{ item.nombre }}{% endfor %}", label: 'Lista', example: 'x' },
        ],
    },
    { key: 'cotizacion', label: 'Cotización', items: [{ expr: '{{ cotizacion.valor | moneda }}', label: 'Total', example: '$ 90.000' }] },
];
const dict = buildDictionary(groups, { 'contacto.nombre': 'Nombre del cliente' });

describe('fichas de WhatsApp', () => {
    it('da un nombre legible y único a cada dato, sin las listas', () => {
        expect(dict.map((d) => d.label)).toEqual(['Nombre del cliente', 'Ciudad', 'Nombre del negocio', 'Total · Pedido', 'Total · Cotización']);
    });

    it('va de Liquid a fichas y vuelve igual', () => {
        const liquid = "Hola {{ contacto.nombre | default: 'hola' }}, tu pedido de {{pedido.total | moneda}} en {{ tienda.nombre }}.";
        const tokens = toTokens(liquid, dict);
        expect(tokens).toBe('Hola [Nombre del cliente], tu pedido de [Total · Pedido] en [Nombre del negocio].');
        expect(toLiquid(tokens, dict)).toBe("Hola {{ contacto.nombre | default: 'hola' }}, tu pedido de {{ pedido.total | moneda }} en {{ tienda.nombre }}.");
        expect(usedTokens(tokens, dict).map((d) => d.label)).toEqual(['Nombre del cliente', 'Total · Pedido', 'Nombre del negocio']);
        expect(sampleText(tokens, dict)).toBe('Hola Laura, tu pedido de $ 50.000 en Pinturas La 14.');
    });

    it('conserva una expresión que no está en el catálogo con el nombre de su dato', () => {
        const liquid = "Hola {{ contacto.nombre | default: 'amigo' }} y {{ contacto.nombre | default: 'hola' }} de {{ otra.cosa }}";
        const extended = extendDictionary(dict, liquid);
        const tokens = toTokens(liquid, extended);
        expect(tokens).toBe('Hola [Nombre del cliente 2] y [Nombre del cliente] de [otra.cosa]');
        expect(toLiquid(tokens, extended)).toBe("Hola {{ contacto.nombre | default: 'amigo' }} y {{ contacto.nombre | default: 'hola' }} de {{ otra.cosa }}");
    });

    it('un dato con otro respaldo se llama igual si el texto no usa los dos (0.84.0)', () => {
        const liquid = "¡Gracias, {{ contacto.nombre | default: 'amigo' }}!";
        const extended = extendDictionary(dict, liquid);
        expect(toTokens(liquid, extended)).toBe('¡Gracias, [Nombre del cliente]!');
        expect(toLiquid('¡Gracias, [Nombre del cliente]!', extended)).toBe(liquid);
        // Elegirlo en el selector pone el que el texto ya tiene, no uno nuevo.
        expect(findToken(extended, "{{ contacto.nombre | default: 'hola' }}")?.expr).toBe("{{ contacto.nombre | default: 'amigo' }}");
        expect(findToken(extended, '{{ otra.cosa }}')).toBeUndefined();
    });

    it('un corchete que no es un dato queda como texto', () => {
        expect(toLiquid('Precio [especial] para ti', dict)).toBe('Precio [especial] para ti');
    });

    it('avisa lo que Meta rechazaría', () => {
        expect(waIssues('')).toEqual(['empty']);
        expect(waIssues('{{ contacto.nombre }} hola')).toContain('starts');
        expect(waIssues('Hola {{ contacto.nombre }}.')).toContain('ends');
        expect(waIssues('Hola {{ a.b }} {{ c.d }} adiós')).toEqual(['adjacent']);
        expect(waIssues('Hola {% for x in y %}{% endfor %} ya')).toContain('loop');
        expect(waIssues('Hola {{ contacto.nombre }}, gracias.')).toEqual([]);
    });

    it('inserta una ficha con su espacio y marca lo que la IA no supo de dónde sale', () => {
        expect(insertToken('Hola', 4, 4, 'Ciudad')).toEqual({ value: 'Hola [Ciudad]', caret: 13 });
        expect(bracketMeanings('Hola {{1}}, tu {{2}} llegó', [{ index: 1, meaning: 'nombre' }])).toBe('Hola [nombre], tu {{2}} llegó');
    });
});
