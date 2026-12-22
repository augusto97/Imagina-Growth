import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import es from '@/locales/es-CO/flows.json';
import { eventProps } from './eventProps';

/*
 * Los filtros en palabras (0.81.0) contra el contrato de eventos: cada dato existe en el esquema de su evento, cada valor
 * fijo es uno de los que ese evento puede traer, y todo tiene su nombre en español.
 */
const DIR = join(process.cwd(), 'resources/schemas/events');
type Schema = { $ref?: string; properties?: Record<string, Schema>; enum?: (string | null)[]; additionalProperties?: unknown; [k: string]: unknown };
const read = (file: string) => JSON.parse(readFileSync(join(DIR, file), 'utf8')) as Schema;
const defs = read('_defs.json');

function resolve(node: Schema | undefined): Schema | undefined {
    let n = node;
    for (let i = 0; n?.$ref && i < 5; i++) {
        n = n.$ref
            .split('#/')[1]
            ?.split('/')
            .reduce<Schema | undefined>((acc, k) => acc?.[k] as Schema | undefined, defs);
    }
    return n;
}

const names = es.flows as unknown as { eventProps: Record<string, string>; eventValues: Record<string, Record<string, string>> };
const events = readdirSync(DIR)
    .filter((f) => f.endsWith('.json') && !f.startsWith('_'))
    .map((f) => f.replace(/\.json$/, ''));

describe('los datos de los filtros', () => {
    it('existen en el esquema del evento, con valores que el evento sí trae y su nombre en español', () => {
        const problems: string[] = [];
        for (const event of events) {
            for (const p of eventProps(event)) {
                const node = p.prop.split('.').reduce<Schema | undefined>((acc, k) => resolve(resolve(acc)?.properties?.[k]), read(`${event}.json`));
                if (!node) problems.push(`${event}: ${p.prop} no existe`);
                if (!names.eventProps[p.prop.replace(/\./g, '_')]) problems.push(`${event}: ${p.prop} sin nombre`);
                for (const v of p.values ?? []) {
                    if (node?.enum && !node.enum.includes(v)) problems.push(`${event}: ${p.prop} no puede ser ${v}`);
                    if (!names.eventValues[p.labels ?? p.prop]?.[v]) problems.push(`${event}: ${p.prop}=${v} sin nombre`);
                }
                // Si el esquema tiene una lista cerrada, se ofrecen todos sus valores.
                for (const v of p.values ? (node?.enum ?? []) : []) {
                    if (v !== null && !p.values?.includes(v)) problems.push(`${event}: falta ${p.prop}=${v}`);
                }
            }
        }
        expect(problems).toEqual([]);
        expect(eventProps('order.created').length).toBeGreaterThan(3);
        expect(eventProps('custom')).toEqual([]);
        expect(eventProps(null)).toEqual([]);
    });
});
