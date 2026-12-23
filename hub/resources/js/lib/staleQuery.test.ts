import { readdirSync, readFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { ApiError } from './api';
import { blockedByError, showingStale } from './staleQuery';

const root = resolve(__dirname, '../features');

const sources = readdirSync(root, { recursive: true, encoding: 'utf8' })
    .filter((f) => /\.tsx?$/.test(f) && !/\.test\.tsx?$/.test(f))
    .map((f) => ({ file: relative(root, join(root, f)).replaceAll('\\', '/'), src: readFileSync(join(root, f), 'utf8') }));

/** Nombres que son una acción (guardar, enviar…) y no una consulta, aunque el archivo la reciba ya hecha. */
const ACTIONS: Record<string, string[]> = {
    'billing/UsageCard.tsx': ['refresh'],
    'campaigns/CampaignDetailPage.tsx': ['m'],
    'templates/editor/TemplatePreview.tsx': ['preview'],
};

const escaped = (name: string) => name.replace(/[.$?]/g, '\\$&');
const isAction = (file: string, src: string, name: string) =>
    /mutation/i.test(name) ||
    (ACTIONS[file] ?? []).includes(name) ||
    new RegExp(`(?<![\\w$.])${escaped(name)}\\??\\.(mutate|mutateAsync|reset)\\b|\\{[^{}]*\\bmutate(Async)?\\b[^{}]*\\} = ${escaped(name)};`).test(src);
const lineOf = (src: string, index: number) => src.slice(0, index).split('\n').length;

/**
 * Un tropiezo de la conexión no borra lo que la persona está viendo o escribiendo (0.84.0): el error a pantalla completa
 * es solo para cuando no llegó nada. `consulta.isError` también es cierto cuando falla una actualización con los datos
 * en memoria, así que una pantalla nunca decide con él.
 */
describe('una actualización que falla no borra la pantalla', () => {
    it('ninguna pantalla decide con `consulta.isError`: usa `blockedByError(consulta)` y `StaleLine`', () => {
        const found: string[] = [];
        for (const { file, src } of sources) {
            for (const m of src.matchAll(/([\w$]+(?:\??\.[\w$]+)*)\??\.isError\b/g)) {
                const name = m[1] ?? '';
                if (!isAction(file, src, name)) found.push(`${file}:${lineOf(src, m.index)} · ${name}.isError`);
            }
        }
        expect(found).toEqual([]);
    });

    it('el error de una consulta a pantalla completa siempre pasa por `blockedByError`', () => {
        const found: string[] = [];
        for (const { file, src } of sources) {
            for (const m of src.matchAll(/<(?:ErrorState|MissingOrError)\s+error=\{([\w$]+(?:\.[\w$]+)*)\.error\b/g)) {
                const name = m[1] ?? '';
                if (!isAction(file, src, name) && !src.includes(`blockedByError(${name})`) && !/^editor$/.test(name)) {
                    found.push(`${file}:${lineOf(src, m.index)} · ${name}`);
                }
            }
        }
        expect(found).toEqual([]);
    });

    it('una página o una pestaña que puede quedar con datos viejos lo dice', () => {
        const found = sources
            .filter((s) => /(Page|Tab)\.tsx$/.test(s.file))
            .filter(({ src }) => /<ErrorState\s+error=\{[\w$.]+\.error/.test(src) && src.includes('blockedByError(') && !/<Stale(Line|Notice)\b/.test(src))
            .map((s) => s.file);
        expect(found).toEqual([]);
    });
});

describe('blockedByError y showingStale', () => {
    const failed = (data: unknown, status = 502) => ({ isError: true, data, error: new ApiError(status, 'server_error', 'falló') });

    it('sin datos, el error; con datos, el aviso', () => {
        expect(blockedByError(failed(undefined))).toBe(true);
        expect(showingStale(failed(undefined))).toBe(false);
        expect(blockedByError(failed({ total: 1 }))).toBe(false);
        expect(showingStale(failed({ total: 1 }))).toBe(true);
    });

    it('lo definitivo (sin sesión, sin permiso o ya no existe) sí cambia la pantalla', () => {
        for (const status of [401, 403, 404, 410]) {
            expect(blockedByError(failed({ total: 1 }, status))).toBe(true);
        }
    });
});
