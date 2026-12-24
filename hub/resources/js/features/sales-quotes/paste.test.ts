import { describe, expect, it } from 'vitest';
import { fromText, readPasted } from './paste';

const short = (text: string, locale = 'es-CO') => readPasted(text, locale)?.map((l) => [l.name, l.quantity, l.unit, l.price, l.detail]) ?? null;

describe('pegar varias filas', () => {
    it('una tabla con títulos se reconoce en cualquier orden, y el total no es un renglón', () => {
        expect(short('Cant.\tDescripción\tValor unitario\tTotal\n3\tCamiseta blanca\t$ 45.000\t$ 135.000\n2,5\tTela por metro\t18.000\t45.000\n\t\tTOTAL\t180.000')).toEqual([
            ['Camiseta blanca', '3', '', '45000', ''],
            ['Tela por metro', '2.5', '', '18000', ''],
        ]);
        expect(short('Producto\tUnidad\tCantidad\tPrecio\tObservaciones\nPintura\tgalón\t4\t89900\tcolor hueso')).toEqual([['Pintura', '4', 'galón', '89900', 'color hueso']]);
    });

    it('sin títulos: el nombre es la columna con palabras, después la cantidad y el precio', () => {
        expect(short('Visita técnica\t1\t80.000\nInstalación\t2\t120.000')).toEqual([
            ['Visita técnica', '1', '', '80000', ''],
            ['Instalación', '2', '', '120000', ''],
        ]);
        expect(short('3\tSilla\t150000\t450000')).toEqual([['Silla', '3', '', '150000', '']]);
        // Una sola columna de números: es plata o es cuántos.
        expect(short('Silla\t$150.000\nMesa\t$400.000')).toEqual([
            ['Silla', '1', '', '150000', ''],
            ['Mesa', '1', '', '400000', ''],
        ]);
        expect(short('Silla\t4\nMesa\t1')).toEqual([
            ['Silla', '4', '', '', ''],
            ['Mesa', '1', '', '', ''],
        ]);
    });

    it('si solo viene el valor del renglón, se reparte cuando da exacto; si no, queda sin precio', () => {
        expect(short('Producto\tCantidad\tTotal\nSilla\t4\t600000\nMesa\t3\t100000')).toEqual([
            ['Silla', '4', '', '150000', ''],
            ['Mesa', '3', '', '', ''],
        ]);
    });

    it('una celda con saltos de línea entre comillas es una sola', () => {
        expect(short('"Mesa de\ncomedor"\t1\t900000\nSilla\t4\t150000')).toEqual([
            ['Mesa de comedor', '1', '', '900000', ''],
            ['Silla', '4', '', '150000', ''],
        ]);
    });

    it('una lista escrita en un mensaje', () => {
        expect(short('- 2 x Camiseta talla M - $45.000\n- 3 galones de pintura\n• Instalación: 120.000\n1. Transporte\nTotal: 500.000')).toEqual([
            ['Camiseta talla M', '2', '', '45000', ''],
            ['galones de pintura', '3', '', '', ''],
            ['Instalación', '1', '', '120000', ''],
            ['Transporte', '1', '', '', ''],
        ]);
        expect(fromText('Camiseta x3', 'es-CO')).toMatchObject({ name: 'Camiseta', quantity: '3' });
        expect(fromText('Aceite 20W50', 'es-CO')).toMatchObject({ name: 'Aceite 20W50', quantity: '1', price: '' });
    });

    it('un texto de una línea no es una tabla: se pega donde está el cursor', () => {
        expect(readPasted('Camiseta blanca', 'es-CO')).toBeNull();
        expect(readPasted('   \n ', 'es-CO')).toBeNull();
    });

    it('un nombre muy largo va completo en el detalle y una cantidad en cero queda en uno', () => {
        const long = 'a'.repeat(240);
        const [first] = readPasted(`${long}\t0\t1000\nOtro\t1\t2000`, 'es-CO') ?? [];
        expect([first?.name.length, first?.detail.length, first?.quantity]).toEqual([200, 240, '1']);
    });
});
