import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import texts from '../../../locales/es-CO/leads-import.json';
import { type LeadImport, SOURCES } from './api';
import { importedLine } from './importedLine';
import { bothReadings, currentStep, entering, GUIDES, progressOf, repeatedColumns, ROW_KINDS, stepOfGap } from './logic';
import i18n from '@/lib/i18n';

/* Reglas de «Traer mi embudo» (0.92.0). */

const php = (file: string) => readFileSync(`app/Domain/Services/Leads/${file}`, 'utf8');
const words = (source: string, constant: string) => [...(new RegExp(`const ${constant} = \\[([^\\]]*)\\]`).exec(source)?.[1] ?? '').matchAll(/'([a-z0-9_]+)'/g)].map((m) => m[1] ?? '');
const zero = { rows: 0, open: 0, won: 0, lost: 0, completed: 0, kept: 0, joined: 0, repeated: 0, known: 0, skipped: 0, rejected: 0, incomplete: 0, new_people: 0, known_people: 0 };

describe('lo que dice el servidor tiene su texto', () => {
    it('conoce los mismos programas, y cada uno trae todos sus pasos', () => {
        expect([...SOURCES]).toEqual(words(php('Models/LeadImport.php'), 'SOURCES'));
        const how = texts.leadsImport.how as Record<string, Record<string, string>>;
        for (const source of SOURCES) {
            const guide = GUIDES[source];
            const steps = Object.keys(how[source] ?? {}).filter((key) => key !== 'note');
            expect(steps, source).toEqual(Array.from({ length: guide.steps }, (_, i) => `s${i + 1}`));
            expect('note' in (how[source] ?? {}), source).toBe(guide.note === true);
        }
    });

    it('nombra cada cosa que puede ser una columna', () => {
        const fields = php('Import/Fields.php');
        const known = [...words(fields, 'DEAL'), ...words(fields, 'PERSON'), 'note', 'ignore'];
        expect(known.length).toBeGreaterThan(28);
        expect(Object.keys(texts.leadsImport.fields).sort()).toEqual(known.sort());
    });

    it('explica cada clase de fila y cada estado', () => {
        for (const kind of ROW_KINDS) {
            expect(texts.leadsImport.rows.kinds[kind], kind).toBeTruthy();
            expect(texts.leadsImport.rows.kinds[`${kind}Help`], kind).toBeTruthy();
        }
        const model = php('Models/LeadImport.php');
        const statuses = [...words(model, 'OPEN'), ...words(model, 'BUSY'), 'reading', 'checking', 'completed', 'failed', 'undone'];
        expect(Object.keys(texts.leadsImport.status).sort()).toEqual(statuses.sort());
    });
});

describe('las columnas', () => {
    it('dice cuál repite a cuál, menos en lo que puede salir de varias', () => {
        const many = ['phone', 'email', 'note', 'ignore'];
        expect([...repeatedColumns(['stage', 'phone', 'phone', 'value', 'stage', 'note', 'note'], many)]).toEqual([[4, 0]]);
        expect(repeatedColumns(['stage', 'value'], many).size).toBe(0);
    });

    it('lee de las dos formas una fecha que se puede leer de dos', () => {
        const read = bothReadings('03/04/2026 10:20');
        expect(read?.dmy.toISOString().slice(0, 10)).toBe('2026-04-03');
        expect(read?.mdy.toISOString().slice(0, 10)).toBe('2026-03-04');
        expect(bothReadings('03/04/26')?.dmy.getUTCFullYear()).toBe(2026);
        expect(bothReadings('ayer')).toBeNull();
    });
});

describe('por dónde se abre', () => {
    it('respeta la dirección y, si no dice nada, sigue donde iba', () => {
        expect(currentStep('etapas', 'draft')).toBe('etapas');
        expect(currentStep(null, 'draft')).toBe('columnas');
        expect(currentStep('otra-cosa', 'draft')).toBe('columnas');
        expect(currentStep(null, 'ready')).toBe('revisar');
        expect(currentStep(null, 'checking')).toBe('revisar');
    });

    it('manda cada cosa que falta al paso donde se arregla', () => {
        expect(['reach', 'link', 'order', 'stages'].map(stepOfGap)).toEqual(['columnas', 'columnas', 'columnas', 'columnas']);
        expect(stepOfGap('full')).toBe('etapas');
    });
});

describe('las cuentas', () => {
    it('suma las que entran o se escriben en otra, no las que se quedan por fuera', () => {
        expect(entering({ ...zero, open: 3, won: 2, lost: 1, completed: 1, joined: 1, kept: 5, known: 4, rejected: 9 })).toBe(8);
    });

    it('dice cuánto va sin llegar al final antes de terminar', () => {
        const job = { status: 'running', rows: 200, done: 50, totals: zero, undo: null } as unknown as LeadImport;
        expect(progressOf(job)).toBe(0.25);
        expect(progressOf({ ...job, done: 200 })).toBe(0.99);
        expect(progressOf({ ...job, done: 0 })).toBeNull();
        const undo = { leads: 3, kept_leads: 1, people: 0, kept_people: 0, restored: 0, stages: 0, kept_stages: [], why: {}, left: [] };
        expect(progressOf({ ...job, status: 'undoing', totals: { ...zero, open: 8 }, undo })).toBe(0.5);
        expect(progressOf({ ...job, status: 'undoing', undo })).toBeNull();
    });
});

describe('la historia de un lead que vino de otro programa', () => {
    it('dice de cuál y en qué iba allá', async () => {
        await i18n.changeLanguage('es-CO');
        const t = i18n.getFixedT('es-CO');
        expect(importedLine({ from: 'kommo', stage: 'Cotizado', pipeline: 'Ventas' }, t)).toBe('Vino de Kommo: estaba en «Cotizado», del embudo «Ventas»');
        expect(importedLine({ from: 'sheet', stage: 'Nuevos' }, t)).toBe('Vino de una hoja de cálculo: estaba en «Nuevos»');
        expect(importedLine({ from: 'hubspot', status: 'Ganado' }, t)).toBe('Vino de HubSpot: estaba como «Ganado»');
        expect(importedLine({ from: 'otro', outcome: 'joined' }, t)).toBe('Otra venta suya de otro programa quedó escrita aquí');
        expect(importedLine({ from: 'zoho', outcome: 'completed', stage: 'Demo' }, t)).toBe('Se completó con lo que traía de Zoho CRM: estaba en «Demo»');
        // Lo que pasó allá va en su fecha, con el motivo.
        expect(importedLine({ from: 'kommo', outcome: 'won' }, t)).toBe('Se ganó, según Kommo');
        expect(importedLine({ from: 'sheet', outcome: 'lost', reason: 'Muy caro' }, t)).toBe('Se perdió, según una hoja de cálculo · Muy caro');
        expect(importedLine({ from: 'kommo', stage: 'Venta Perdido', reason: 'No respondió' }, t)).toBe('Vino de Kommo: estaba en «Venta Perdido» · No respondió');
    });
});
