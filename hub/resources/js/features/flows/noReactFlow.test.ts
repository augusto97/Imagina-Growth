import { existsSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { CATEGORY_TONE } from './builder/categoryTone';

/*
 * La lista de automatizaciones no baja React Flow (0.42.0, docs/rendimiento.md): solo el constructor lo usa. Recorre lo
 * que importa la lista (importaciones de verdad, no `import type` ni `import()` perezosos) y falla si llega a
 * `@xyflow/*`. Antes, `CATEGORY_TONE` vivía en `FlowNode.tsx` y metía React Flow en la pantalla de la lista.
 */

const root = resolve(__dirname, '../..');
const EXTENSIONS = ['.ts', '.tsx', '/index.ts', '/index.tsx'];
const STATIC_IMPORT = /(?:^|\n)\s*(?:import|export)\s+(type\s+)?(?:[^;'"]*?\s+from\s+)?['"]([^'"]+)['"]/g;

function resolveLocal(from: string, spec: string): string | null {
    const base = spec.startsWith('@/') ? join(root, spec.slice(2)) : spec.startsWith('.') ? resolve(dirname(from), spec) : null;
    if (base === null) return null;
    if (/\.(tsx?|css|json|svg|png)$/.test(base)) return existsSync(base) && /\.tsx?$/.test(base) ? base : null;
    for (const ext of EXTENSIONS) {
        if (existsSync(base + ext)) return base + ext;
    }
    return null;
}

/** Los paquetes que se cargan al abrir un archivo (con todo lo que importa de forma estática). */
function staticPackages(entry: string): Set<string> {
    const seen = new Set<string>();
    const packages = new Set<string>();
    const queue = [entry];
    for (let file = queue.pop(); file !== undefined; file = queue.pop()) {
        if (seen.has(file)) continue;
        seen.add(file);
        const code = readFileSync(file, 'utf8');
        for (const match of code.matchAll(STATIC_IMPORT)) {
            const spec = match[2];
            if (match[1] || spec === undefined) continue; // import type: no llega al navegador.
            const local = resolveLocal(file, spec);
            if (local) queue.push(local);
            else if (!spec.startsWith('.') && !spec.startsWith('@/')) packages.add(spec);
        }
    }
    return packages;
}

describe('la lista de automatizaciones sin React Flow', () => {
    it('FlowsPage y lo que importa no llegan a @xyflow', () => {
        const packages = [...staticPackages(join(root, 'features/flows/FlowsPage.tsx'))];
        expect(packages.filter((p) => p.startsWith('@xyflow'))).toEqual([]);
        // El recorrido sí ve los paquetes de la pantalla (si no, la prueba no probaría nada).
        expect(packages).toContain('react');
    });

    it('el constructor sí usa React Flow', () => {
        expect([...staticPackages(join(root, 'features/flows/builder/FlowBuilderPage.tsx'))]).toContain('@xyflow/react');
    });

    it('los colores de las categorías siguen siendo los de siempre', () => {
        expect(Object.keys(CATEGORY_TONE).sort()).toEqual(['action', 'chat', 'control', 'logic', 'trigger', 'wait']);
        expect(CATEGORY_TONE.trigger).toBe('igr:bg-primary igr:text-primary-foreground');
    });
});
