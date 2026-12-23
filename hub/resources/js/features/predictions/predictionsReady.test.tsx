import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import texts from '@/locales/es-CO/predictions.json';
import { MODEL_KEYS, type ModelRun, type PredictionStrategy, type PredictionsOverview, type Readiness, pendingNotice, predictionsKey, readinessText, strategyAction } from './api';
import { PredictionsPage } from './PredictionsPage';

/* Predicciones desde el primer día (0.33.0, R12): cuándo estará lista cada una y la estrategia que las usa. */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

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

const winback: PredictionStrategy = { key: 'winback', name: 'Recupera a quien dejó de comprar', promise: 'Le escribimos a quien dejó de comprar.', status: 'available', on: false };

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
        for (const k of ['activate', 'setup', 'view', 'on']) for (const s of ['', 'Label']) expect(has(`predictions.strategy.${k}${s}`)).toBe(true);
        for (const k of ['activated', 'failed']) expect(has(`predictions.strategy.${k}`)).toBe(true);
        for (const k of ['importingTitle', 'importing', 'soonTitle', 'soon', 'runningTitle', 'running']) expect(has(`predictions.pending.${k}`)).toBe(true);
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
        abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'viewAllContacts', 'useInbox'],
        requires_two_factor: false,
    } as unknown as Workspace;
    const user = { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false };

    /** Una tienda con predicciones: 4 en riesgo, 3 que se pasaron de su fecha y 3 que comprarían en 30 días. */
    const ready = (over: Partial<PredictionsOverview> = {}) =>
        overview({
            coverage: { contacts: 1579, customers: 1200, with_clv: 0, with_churn: 1041, with_next_order: 11, with_affinity: 0 },
            distributions: { churn: { high: 4 }, p_alive: [], next_order: { overdue: 3, next_7: 1, next_30: 2, later: 5 }, clv_total: '0' },
            at_risk: {
                count: 4,
                revenue: '640056000',
                top: [
                    { id: 'ct_1', name: 'Lucía Gómez', revenue: '2450000', orders: 5, last_order_at: null, p_alive: null },
                    { id: 'ct_2', name: null, revenue: '1200000', orders: 1, last_order_at: null, p_alive: null },
                ],
            },
            models: MODEL_KEYS.map((k) => run(k, k === 'churn' ? { status: 'heuristic', trained_at: '2026-12-20T08:40:00Z' } : k === 'clv' ? { ready: { when: 'service' } } : { status: 'completed', trained_at: '2026-12-20T08:40:00Z' })),
            ...over,
        });

    function show(data: PredictionsOverview, admin = false) {
        const qc = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } });
        qc.setQueryData(predictionsKey('ws_1'), data);
        const me = { user: { ...user, is_platform_admin: admin }, workspaces: [workspace], require_two_factor: false };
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

    it('arriba van las cifras que existen; sin valor futuro no hay un guion ni «$0» (0.84.0)', async () => {
        await i18n.loadNamespaces('predictions');
        show(ready());
        const strip = screen.getByText('En riesgo de irse').closest('dl');
        expect(strip).not.toBeNull();
        const figures = within(strip as HTMLElement);
        expect(figures.getByText('Te han comprado $640.056.000')).toBeTruthy();
        expect(figures.getByText('Ya les tocaba volver')).toBeTruthy();
        expect(figures.getByText('Comprarían en 30 días')).toBeTruthy();
        expect(figures.queryByText('Valor futuro')).toBeNull();
        expect(screen.queryByText('—')).toBeNull();
        // Quien no ve nombres tiene la fila igual, sin el nombre.
        expect(screen.getByRole('link', { name: /Lucía Gómez/ }).getAttribute('href')).toBe('/w/ws_1/contactos/ct_1');
        expect(screen.getByRole('link', { name: /tu rol no ve nombres/ })).toBeTruthy();
    });

    it('cada estrategia se ofrece una sola vez, con un botón corto, y hoy se les puede escribir uno por uno (0.84.0)', async () => {
        await i18n.loadNamespaces('predictions');
        const replenishment: PredictionStrategy = { key: 'replenishment', name: 'Recuérdales reponer', promise: 'Le recordamos antes de que se le acabe.', status: 'active', on: true };
        show(ready({ strategies: { churn: winback, high_value_at_risk: winback, edno: replenishment, buying_soon: replenishment } }));
        expect(screen.getAllByRole('button', { name: 'Prender «Recupera a quien dejó de comprar»' }).map((b) => b.textContent)).toEqual(['Prender']);
        expect(screen.getByText('Le escribimos a quien dejó de comprar.')).toBeTruthy();
        const on = screen.getAllByRole('link', { name: 'Prendida: ver «Recuérdales reponer»' });
        expect(on.map((a) => a.getAttribute('href'))).toEqual(['/w/ws_1/estrategias/replenishment']);
        expect(screen.getByRole('link', { name: 'Abrir la lista de tus mejores clientes que se están yendo' }).getAttribute('href')).toBe('/w/ws_1/hoy/tienda?lista=vip_risk');
        expect(screen.getByRole('link', { name: 'Abrir la lista de a quién le toca volver a comprar' }).getAttribute('href')).toBe('/w/ws_1/hoy/tienda?lista=next_purchase');
    });

    it('la que da un cupón dice de cuánto es antes de prenderla, y se puede quitar (0.84.0, N6)', async () => {
        await i18n.loadNamespaces('predictions');
        const person = userEvent.setup();
        const discount = { percent: 15, label: 'un cupón del 15 %', expires_in_days: 7, removable: true, editable: true, to: null };
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        show(ready({ strategies: { churn: { ...winback, discount } } }));
        await person.click(screen.getByRole('button', { name: 'Prender «Recupera a quien dejó de comprar»' }));
        const dialog = await screen.findByRole('dialog', { name: '¿Prender «Recupera a quien dejó de comprar»?' });
        expect(within(dialog).getByLabelText('Porcentaje de descuento')).toHaveValue(15);
        await person.click(within(dialog).getByRole('switch', { name: 'Dar un cupón de descuento' }));
        await person.click(within(dialog).getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/strategies/winback/activate', { discount: 0 }));
    });

    it('mientras se calculan lo dice arriba y no deja pedirlas otra vez (0.84.0, R17)', async () => {
        await i18n.loadNamespaces('predictions');
        show(ready({ running: 'train' }));
        expect(screen.getByText('Calculando tus predicciones')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Recalcular ahora' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Aprender otra vez de todas tus compras ahora', hidden: true })).toBeDisabled();
    });

    it('«Aprender otra vez» vive en la lista de cálculos y dice si ya se estaban calculando (0.84.0, R17)', async () => {
        await i18n.loadNamespaces('predictions');
        const person = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(ready({ running: 'train' }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ queued: false });
        show(ready());
        await person.click(screen.getByText('Todo lo que calculamos de cada cliente'));
        await person.click(screen.getByRole('button', { name: 'Aprender otra vez de todas tus compras ahora' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/predictions/run', { train: true });
        await waitFor(() => expect(useToasts.getState().toasts.map((x) => x.title)).toContain('Ya se están calculando. Esta pantalla se pone al día sola.'));
        expect(await screen.findByText('Calculando tus predicciones')).toBeTruthy();
    });

    it('sin el servicio completo no se ofrece «Aprender otra vez», y solo quien administra la plataforma va a encenderlo (0.84.0)', async () => {
        await i18n.loadNamespaces('predictions');
        show(ready({ ml_configured: false }));
        expect(screen.queryByRole('button', { name: /Aprender otra vez/, hidden: true })).toBeNull();
        expect(screen.getByText(/que enciende quien administra la plataforma/)).toBeTruthy();
        expect(screen.queryByText('Ver cómo encenderlo')).toBeNull();
        // No es una falla: el valor futuro sale «Sin calcular».
        expect(screen.queryByText('No se pudo')).toBeNull();
        cleanup();
        show(ready({ ml_configured: false }), true);
        expect(screen.getByText('Ver cómo encenderlo').getAttribute('href')).toBe('/w/ws_1/plataforma?pestana=doctor');
    });

    it('la lista de cálculos escribe las cifras con su separador y nada técnico (0.84.0)', async () => {
        await i18n.loadNamespaces('predictions');
        show(ready({ models: MODEL_KEYS.map((k) => run(k, { status: 'completed', trained_at: '2026-12-20T08:40:00Z', metrics: { transitions: 1440, contacts: 1579 } })) }));
        expect(screen.getByText('Sale de 1.440 compras seguidas de tus clientes.')).toBeTruthy();
        expect(screen.getAllByText(/1\.579 personas/).length).toBeGreaterThan(0);
        expect(screen.getByText(/1\.041 de 1\.200 clientes con predicción/)).toBeTruthy();
    });

    it('un cálculo que falló lo dice en palabras, sin el motivo técnico (0.84.0)', async () => {
        await i18n.loadNamespaces('predictions');
        show(ready({ models: MODEL_KEYS.map((k) => run(k, k === 'affinity' ? { status: 'failed', ready: { when: 'at', at: '2099-01-01T00:00:00Z' } } : { status: 'completed' })) }));
        expect(screen.getByText('No se pudo calcular. Lo intentamos otra vez sin que hagas nada.')).toBeTruthy();
    });

    it('si la última vez no se pudo, siguen las anteriores con su fecha y el aviso (0.84.0, R17)', async () => {
        await i18n.loadNamespaces('predictions');
        show(
            overview({
                coverage: { contacts: 10, customers: 10, with_clv: 10, with_churn: 10, with_next_order: 10, with_affinity: 0 },
                distributions: { churn: { high: 2 }, p_alive: [], next_order: { overdue: 0, next_7: 0, next_30: 0, later: 0 }, clv_total: '5000000' },
                models: MODEL_KEYS.map((k) => (k === 'clv' ? run(k, { status: 'completed', trained_at: '2026-12-13T14:00:00Z', failed_at: '2026-12-20T14:00:00Z' }) : run(k, { ready: { when: 'soon' } }))),
            }),
        );
        expect(screen.getAllByText('$5.000.000').length).toBeGreaterThan(0);
        expect(screen.getByText(/El 20 de dic de 2026 no se pudo actualizar: estas son las de antes/)).toBeTruthy();
    });

    it('sin nada calculado dice cuándo estará cada una y ofrece prender la estrategia que la usa', async () => {
        await i18n.loadNamespaces('predictions');
        show(
            overview({
                schedule: { importing: true, imported_at: null, next_nightly_at: '', next_training_at: '' },
                models: MODEL_KEYS.map((k) =>
                    k === 'edno' ? run(k, { status: 'insufficient_data', reason: 'Hay 120 clientes…', ready: { when: 'more_data', need: 300, have: 120 } }) : run(k, { ready: { when: 'after_import' } }),
                ),
                strategies: { churn: winback, buying_soon: { key: 'replenishment', name: 'Recuérdales reponer', promise: 'Le recordamos antes de que se le acabe.', status: 'active', on: true } },
            }),
        );
        expect(screen.getByText('Estamos importando la historia de tu tienda')).toBeTruthy();
        expect(screen.getByText(/Aparece cuando tengas 300 clientes con 2 o más compras; hoy tienes 120 \(faltan 180\)/)).toBeTruthy();
        // El motivo de la corrida no se repite cuando ya se dice con cifras.
        expect(screen.queryByText('Hay 120 clientes…')).toBeNull();
        expect(screen.getAllByText('Se calcula al terminar de importar la historia de tu tienda.').length).toBeGreaterThan(0);
        expect(screen.getByRole('button', { name: 'Prender «Recupera a quien dejó de comprar»' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Prendida: ver «Recuérdales reponer»' }).getAttribute('href')).toBe('/w/ws_1/estrategias/replenishment');
        // Sin nada calculado, el botón de calcular va en el bloque que lo explica y no se repite arriba.
        expect(screen.queryByRole('button', { name: 'Recalcular ahora' })).toBeNull();
    });

    it('un grupo sin predicciones dice por qué y no pone un botón apagado; el que ya existe se abre (0.78.0, 0.84.0)', async () => {
        await i18n.loadNamespaces('predictions');
        show(
            ready({
                presets: { high_value_at_risk: { ready: false, segment: null }, buying_soon: { ready: true, segment: 'sg_1' }, disengaged: { ready: true, segment: null } },
            }),
        );
        expect(screen.getAllByRole<HTMLButtonElement>('button', { name: /^Crear el grupo/ }).map((b) => [b.getAttribute('aria-label'), b.disabled])).toEqual([['Crear el grupo «Sin interacción»', false]]);
        expect(screen.getAllByText(/Todavía no hay predicciones para armar este grupo/)).toHaveLength(1);
        expect(screen.getByRole('link', { name: 'Abrir el grupo «Compran pronto»' }).getAttribute('href')).toBe('/w/ws_1/segmentos/sg_1');
    });
});
