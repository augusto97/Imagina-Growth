import { readdirSync, readFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';
import { makeFormatters } from '@/features/analytics/format';
import { periodDates } from '@/features/measurement/adChats';

/*
 * Las fechas van en la zona del negocio (0.84.0, auditoría 84 R29): desde Madrid, una venta del 1 de dic a las 9:51 p. m.
 * salía como 2 de dic, y el mapa RFM decía 23 cuando en Bogotá era 22.
 */

const root = resolve(__dirname, '../features');

/** Las áreas revisadas: al revisar otra, agrégala aquí. */
const AREAS = ['analytics', 'consumption', 'copilot', 'home', 'insights', 'intelligence', 'measurement', 'predictions', 'recommendations', 'strategies', 'survey'];

const files = AREAS.flatMap((area) =>
    readdirSync(join(root, area), { recursive: true, encoding: 'utf8' })
        .filter((f) => /\.tsx?$/.test(f) && !/\.test\.tsx?$/.test(f))
        .map((f) => join(root, area, f)),
);

describe('fechas en la zona del negocio', () => {
    it('ninguna pantalla revisada escribe una fecha sin decir la zona', () => {
        const found: string[] = [];
        for (const file of files) {
            const src = readFileSync(file, 'utf8');
            if (!/\bformatDate(Time)?\(/.test(src) || !/from '@\/lib\/format'/.test(src)) continue;
            const sf = ts.createSourceFile(file, src, ts.ScriptTarget.Latest, true, file.endsWith('x') ? ts.ScriptKind.TSX : ts.ScriptKind.TS);
            const visit = (node: ts.Node): void => {
                if (ts.isCallExpression(node) && ts.isIdentifier(node.expression) && /^formatDate(Time)?$/.test(node.expression.text) && node.arguments.length < 3) {
                    found.push(`${relative(root, file)}:${sf.getLineAndCharacterOfPosition(node.getStart()).line + 1} · ${node.getText()}`);
                }
                ts.forEachChild(node, visit);
            };
            visit(sf);
        }
        // `formatDate(iso, workspace.locale, workspace.timezone)`; un día suelto («2026-12-22») va con 'UTC'.
        expect(found).toEqual([]);
    });

    it('los formatos de Resultados pasan un momento al día del negocio y dejan igual un día suelto', () => {
        const fmt = makeFormatters('es-CO', 'COP', 'America/Bogota');
        expect(fmt.date('2026-12-23T02:30:00Z')).toMatch(/^22 de dic/);
        expect(fmt.date('2026-12-23 02:30:00')).toMatch(/^22 de dic/);
        expect(fmt.date('2026-12-23')).toMatch(/^23 de dic/);
        expect(fmt.date(null)).toBe('—');
    });

    it('los chats y el gasto de los anuncios van hasta hoy en el negocio, no en el navegador', () => {
        const night = new Date('2026-12-16T03:30:00Z');
        expect(periodDates(30, 'America/Bogota', night)).toEqual({ from: '2026-11-16', to: '2026-12-15' });
        expect(periodDates(1, 'Europe/Madrid', night)).toEqual({ from: '2026-12-16', to: '2026-12-16' });
    });
});
