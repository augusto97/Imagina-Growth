import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import texts from '@/locales/es-CO/predictions.json';
import { MODEL_KEYS, type ModelRun, type PredictionStrategy, type PredictionsOverview, type Readiness, pendingNotice, predictionsKey, readinessText, strategyAction } from './api';
import { PredictionsPage } from './PredictionsPage';

/* Predicciones desde el primer día (0.33.0, R12): cuándo estará lista cada una y la estrategia que las usa. */

afterEach(cleanup);

type Tree = { [key: string]: string | Tree };
const has = (path: string) => {
    let node: string | Tree = texts;
    for (const part of path.split('.')) {
        if (typeof node !== 'object' || !(part in node)) return false;
        node = node[part] as string | Tree;
    }
    return typeof node === 'string';
};

const run = (key: ModelRun['key'], over: Partial<ModelRun> = {}): ModelRun => ({ key, status: 'never', trained_at: null, reason: null, reliability: null, params: null, metrics: {}, ready: null, ...over });

const overview = (over: Partial<PredictionsOverview> = {}): PredictionsOverview => ({
    models: MODEL_KEYS.map((k) => run(k)),
    ml_configured: true,
    coverage: { contacts: 0, customers: 0, with_clv: 0, with_churn: 0, with_next_order: 0, with_affinity: 0 },
    distributions: { churn: {}, p_alive: [], next_order: { overdue: 0, next_7: 0, next_30: 0, later: 0 }, clv_total: '0' },
    holdout_days: 90,
    schedule: { importing: false, imported_at: null, next_nightly_at: '2026-12-10T03:40:00+00:00', next_training_at: '2026-12-13T04:20:00+00:00' },
    strategies: {},
    ...over,
});

const winback: PredictionStrategy = { key: 'winback', name: 'Recupera a quien dejó de comprar', status: 'available', on: false };

describe('cuándo estará lista', () => {
    it('dice cada caso con su texto y sus cifras', () => {
        const cases: [Readiness, string][] = [
            [{ when: 'after_import' }, 'predictions.ready.afterImport'],
            [{ when: 'soon' }, 'predictions.ready.soon'],
            [{ when: 'service' }, 'predictions.needsServiceHelp'],
            [{ when: 'at', at: '2026-12-10T03:40:00+00:00' }, 'predictions.ready.at'],
            [{ when: 'more_data', need: 300, have: 120 }, 'predictions.ready.moreData'],
            [{ when: 'more_data', need: 500, have: 40, need_months: 12, have_months: 7 }, 'predictions.ready.moreDataMonths'],
        ];
        const now = new Date('2026-12-01T00:00:00Z');
        for (const [ready, key] of cases) {
            expect(readinessText(ready, now)?.key).toBe(key);
            expect(has(key)).toBe(true);
        }
        expect(readinessText({ when: 'more_data', need: 300, have: 120 })?.values).toEqual({ need: 300, have: 120, missing: 180 });
        // Sin cifras, mejor el motivo que dejó la corrida; ya lista, nada.
        expect(readinessText({ when: 'more_data' })).toBeNull();
        expect(readinessText(null)).toBeNull();
    });

    it('una hora que ya pasó no se muestra como «próximo cálculo»: se dice que se puede calcular ya (0.61.0)', () => {
        const ready: Readiness = { when: 'at', at: '2026-12-10T03:40:00+00:00' };
        expect(readinessText(ready, new Date('2026-12-16T12:00:00Z'))?.key).toBe('predictions.ready.overdue');
        expect(has('predictions.ready.overdue')).toBe(true);
    });

    it('el aviso de arriba: importando o calculando después de importar', () => {
        expect(pendingNotice(overview({ schedule: { importing: true, imported_at: null, next_nightly_at: '', next_training_at: '' } }))).toBe('importing');
        expect(pendingNotice(overview({ models: [run('churn', { ready: { when: 'soon' } })] }))).toBe('soon');
        // Una de las de abajo calculándose no merece el aviso.
        expect(pendingNotice(overview({ models: [run('affinity', { ready: { when: 'soon' } })] }))).toBeNull();
    });

    it('qué ofrecer con la estrategia de una predicción', () => {
        expect(strategyAction(winback, true)).toBe('activate');
        expect(strategyAction({ ...winback, status: 'paused' }, true)).toBe('activate');
        expect(strategyAction({ ...winback, status: 'needs_setup' }, true)).toBe('setup');
        expect(strategyAction({ ...winback, status: 'active', on: true }, true)).toBe('view');
        expect(strategyAction(winback, false)).toBe('view');
        expect(strategyAction(undefined, true)).toBeNull();
        for (const k of ['activate', 'setup', 'view', 'on', 'activated', 'failed']) expect(has(`predictions.strategy.${k}`)).toBe(true);
        for (const k of ['importingTitle', 'importing', 'soonTitle', 'soon']) expect(has(`predictions.pending.${k}`)).toBe(true);
    });
});

describe('la pantalla', () => {
    const workspace = {
        id: 'ws_1',
        name: 'Moda Andina',
        slug: 'andina',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        business_type: 'store',
        abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'],
        requires_two_factor: false,
    } as unknown as Workspace;
    const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

    function show(data: PredictionsOverview) {
        const qc = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } });
        qc.setQueryData(predictionsKey('ws_1'), data);
        render(
            <QueryClientProvider client={qc}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <TooltipProvider>
                            <PredictionsPage />
                        </TooltipProvider>
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
    }

    it('dice cuándo estará cada una y ofrece prender la estrategia que la usa', async () => {
        await i18n.loadNamespaces('predictions');
        show(
            overview({
                schedule: { importing: true, imported_at: null, next_nightly_at: '', next_training_at: '' },
                models: MODEL_KEYS.map((k) =>
                    k === 'edno' ? run(k, { status: 'insufficient_data', reason: 'Hay 120 clientes…', ready: { when: 'more_data', need: 300, have: 120 } }) : run(k, { ready: { when: 'after_import' } }),
                ),
                strategies: { churn: winback, buying_soon: { key: 'replenishment', name: 'Recuérdales reponer', status: 'active', on: true } },
            }),
        );
        expect(screen.getByText('Estamos importando la historia de tu tienda')).toBeTruthy();
        expect(screen.getByText(/Aparece cuando tengas 300 clientes con 2 o más compras; hoy tienes 120 \(faltan 180\)/)).toBeTruthy();
        // El motivo de la corrida no se repite cuando ya se dice con cifras.
        expect(screen.queryByText('Hay 120 clientes…')).toBeNull();
        expect(screen.getAllByText('Se calcula al terminar de importar la historia de tu tienda.').length).toBeGreaterThan(0);
        expect(screen.getByRole('button', { name: 'Prender «Recupera a quien dejó de comprar»' })).toBeTruthy();
        expect(screen.getByRole('link', { name: /«Recuérdales reponer» ya la usa/ }).getAttribute('href')).toBe('/w/ws_1/estrategias/replenishment');
    });

    it('un grupo sin predicciones no se puede crear y dice por qué; el que ya existe se abre (0.78.0)', async () => {
        await i18n.loadNamespaces('predictions');
        show(
            overview({
                presets: { high_value_at_risk: { ready: false, segment: null }, buying_soon: { ready: true, segment: 'sg_1' }, disengaged: { ready: true, segment: null } },
            }),
        );
        const buttons = screen.getAllByRole<HTMLButtonElement>('button', { name: 'Crear el grupo de clientes' });
        expect(buttons.map((b) => b.disabled)).toEqual([true, false]);
        expect(screen.getAllByText(/Todavía no hay predicciones para armar este grupo/)).toHaveLength(1);
        expect(screen.getByRole('link', { name: 'Abrir el grupo' }).getAttribute('href')).toBe('/w/ws_1/segmentos/sg_1');
    });
});
