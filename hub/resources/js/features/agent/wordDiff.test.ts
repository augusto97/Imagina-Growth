import { describe, expect, it } from 'vitest';
import { type DiffPart, wordDiff } from './wordDiff';

/* Qué palabras cambian entre el «antes» y el «después» de un cambio (0.87.0). */

const changed = (parts: DiffPart[]): string[] => parts.filter((p) => p.changed).map((p) => p.text);
const whole = (parts: DiffPart[]): string => parts.map((p) => p.text).join('');

describe('wordDiff', () => {
    it('marca solo lo que cambia y no pierde nada del texto', () => {
        const before = 'Enviamos solo a Bogotá.\nDomicilio gratis 🚚 desde $80.000.';
        const after = 'Enviamos a Bogotá y a Cali.\nDomicilio gratis 🚚 desde $90.000.';
        const diff = wordDiff(before, after);
        expect(changed(diff?.before ?? [])).toEqual(['solo', '$80.000']);
        expect(changed(diff?.after ?? [])).toEqual(['y a Cali', '$90.000']);
        expect(whole(diff?.before ?? [])).toBe(before);
        expect(whole(diff?.after ?? [])).toBe(after);
    });

    it('las palabras nuevas seguidas van juntas, con sus espacios', () => {
        expect(changed(wordDiff('Abrimos de lunes a viernes.', 'Abrimos de lunes a viernes. Los sábados hasta las 2.')?.after ?? [])).toEqual(['Los sábados hasta las 2.']);
    });

    it('si es otro texto, no hay antes o es demasiado largo, no resalta nada', () => {
        expect(wordDiff('Solo efectivo.', 'La garantía es de un año con la factura.')).toBeNull();
        expect(wordDiff('', 'Bogotá y Cali.')).toBeNull();
        expect(wordDiff('Igual.', 'Igual.')).toBeNull();
        const long = (from: number) => Array.from({ length: 900 }, (_, i) => `p${from + i}`).join(' ');
        expect(wordDiff(long(0), long(5000))).toBeNull();
    });

    it('en un texto largo compara solo lo que cambió', () => {
        const words = Array.from({ length: 4000 }, (_, i) => `palabra${i}`);
        const after = [...words];
        after[2000] = 'distinta';
        expect(changed(wordDiff(words.join(' '), after.join(' '))?.after ?? [])).toEqual(['distinta']);
    });
});
