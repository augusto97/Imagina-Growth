import { cleanup, render } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { itemVisible, navContext, toolItems } from '@/components/layout/nav';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { UsedBy } from '../ToolsCatalog';
import type { StrategyGoal, StrategyKey, StrategySummary } from '../types';
import { cardFor, sampleAmount, STORE_ONLY_CARDS, STRATEGY_SCENES, storyFor, strategyScene, strategyVariant, TOOL_SCENES, toolScene, toolVariant } from './scenes';
import { StrategyShowcase, ToolShowcase } from './Showcase';

/*
 * La vista previa de Estrategias (0.26.1): cada estrategia del hub y cada herramienta tiene una maqueta que se pinta sin
 * textos faltantes, y a un negocio de servicios nunca se le muestran carritos, pedidos ni precios de productos.
 */

afterEach(cleanup);

/** Las estrategias del hub, leídas del registro (así una nueva sin escena propia también se prueba con la de su objetivo). */
const REGISTRY = readFileSync(resolve(__dirname, '../../../../../app/Domain/Strategies/StrategyRegistry.php'), 'utf8');
const STRATEGIES = [...REGISTRY.matchAll(/new StrategyDefinition\('([a-z_]+)', '([a-z_]+)', '(store|services|both)'/g)].map((m) => ({
    // Una clave nueva del hub que esta versión aún no conoce también se prueba (cae a la escena de su objetivo).
    key: (m[1] ?? '') as StrategyKey,
    goal: (m[2] ?? '') as StrategyGoal,
    business_types: (m[3] === 'both' ? ['store', 'services'] : [m[3]]) as StrategySummary['business_types'],
}));

function workspace(type: 'store' | 'services', currency = 'COP'): Workspace {
    return {
        id: 'ws_1',
        name: 'Tienda Café',
        currency,
        locale: 'es-CO',
        business_type: type,
        abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'],
        modules: null,
        capabilities: null,
    } as unknown as Workspace;
}

function renderIn(ws: Workspace, node: ReactNode) {
    return render(
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace: ws } as never}>{node}</WorkspaceContext.Provider>
        </MemoryRouter>,
    );
}

const STORE_PARTS = '[data-part="cart"], [data-part="price"], [data-part="order"]';
/** Palabras de tienda que un negocio de servicios no debe leer en una vista previa. */
const STORE_WORDS = /carrito|pedido|compra/i;

describe('qué escena lleva cada estrategia y cada herramienta', () => {
    it('el registro del hub trae las estrategias y cada una tiene escena (propia o la de su objetivo)', () => {
        expect(STRATEGIES.length).toBeGreaterThanOrEqual(45);
        for (const s of STRATEGIES) {
            expect(strategyScene(s.key, s.goal).scene, s.key).toBeTruthy();
        }
        // Las que conoce esta versión tienen la suya; una clave desconocida cae a la de su objetivo, nunca a un hueco.
        for (const key of Object.keys(STRATEGY_SCENES)) {
            expect(STRATEGIES.some((s) => s.key === key), `${key} ya no está en el hub`).toBe(true);
        }
        expect(strategyScene('nueva_estrategia', 'capture')).toEqual({ scene: 'popup', place: 'web' });
        expect(strategyScene('nueva_estrategia', 'reputation').scene).toBe('reviews');
    });

    it('cada herramienta de Estrategias tiene su escena; una nueva usa la de su grupo', () => {
        const tools = toolItems();
        expect(tools.length).toBeGreaterThan(10);
        for (const tool of tools) {
            expect(TOOL_SCENES[tool.key], tool.key).toBeDefined();
        }
        expect(toolScene('nueva', 'capture')).toEqual({ scene: 'popup', place: 'web' });
        expect(toolScene('nueva', 'sell').scene).toBe('recommend');
        // Popups y formularios muestra la ruleta; Recomendados, productos; Puntos, el panel de recompensas.
        expect(toolScene('onsite').scene).toBe('wheel');
        expect(toolScene('recommendations').scene).toBe('recommend');
        expect(toolScene('loyalty').scene).toBe('rewards');
    });

    it('cada historia de mensaje tiene sus textos (lo que pasa, cuándo y el mensaje)', () => {
        for (const spec of Object.values(STRATEGY_SCENES)) {
            for (const variant of ['store', 'services'] as const) {
                const story = storyFor(spec, variant);
                if (!story) continue;
                for (const part of ['trigger', 'when', 'message']) {
                    expect(i18n.exists(`strategies.showcase.stories.${story}.${part}`), `${story}.${part}`).toBe(true);
                }
                for (let b = 1; spec.card === 'buttons' && b <= (spec.buttons ?? 1); b++) {
                    expect(i18n.exists(`strategies.showcase.stories.${story}.b${b}`), `${story}.b${b}`).toBe(true);
                }
            }
        }
    });

    it('la historia sin el cupón también tiene sus textos, y sin descuento no se pinta el cupón (0.84.0, N7)', () => {
        for (const [key, spec] of Object.entries(STRATEGY_SCENES)) {
            if (!spec.plainStory) continue;
            expect(storyFor(spec, 'store', 0), key).toBe(spec.plainStory);
            for (const part of ['trigger', 'when', 'message']) {
                expect(i18n.exists(`strategies.showcase.stories.${spec.plainStory}.${part}`), `${spec.plainStory}.${part}`).toBe(true);
            }
        }
        expect(cardFor(strategyScene('winback', 'sell_again'), 'store', 0)).toBe('none');
        expect(cardFor(strategyScene('winback', 'sell_again'), 'store')).toBe('coupon');
        // Cada tarjeta de cupón dice su código.
        for (const spec of Object.values(STRATEGY_SCENES)) {
            if (spec.card === 'coupon') expect(i18n.exists(`strategies.showcase.stories.${spec.story}.code`), spec.story).toBe(true);
        }
    });

    it('tienda o servicios: la estrategia de un tipo se ve de ese tipo; la de los dos, según el negocio', () => {
        expect(strategyVariant({ business_types: ['store'] }, { store: false })).toBe('store');
        expect(strategyVariant({ business_types: ['services'] }, { store: true })).toBe('services');
        expect(strategyVariant({ business_types: ['store', 'services'] }, { store: true })).toBe('store');
        expect(strategyVariant({ business_types: ['store', 'services'] }, { store: false })).toBe('services');
        expect(toolVariant({ audience: 'store' }, { store: false })).toBe('store');
        expect(toolVariant({}, { store: false })).toBe('services');
        // En servicios, lo de tienda pegado al mensaje (carrito, pago, producto) no se pinta.
        for (const card of STORE_ONLY_CARDS) {
            expect(cardFor({ scene: 'message', place: 'whatsapp', card }, 'services')).toBe('none');
            expect(cardFor({ scene: 'message', place: 'whatsapp', card }, 'store')).toBe(card);
        }
        expect(storyFor(STRATEGY_SCENES.ai_reactivate, 'services')).toBe('ai_reactivate_services');
    });

    it('los montos de ejemplo van en la moneda del negocio', () => {
        expect(sampleAmount(89900, 'COP')).toBe(89900);
        expect(sampleAmount(89900, 'MXN')).toBe(450);
        expect(sampleAmount(89900, 'USD')).toBe(22);
    });
});

describe('las maquetas se pintan', () => {
    it('el cupón de la maqueta es el que se da, no otro (0.84.0, N7)', () => {
        const store = (key: StrategyKey, goal: StrategyGoal, percent?: number | null) => {
            const { container, unmount } = renderIn(workspace('store'), <StrategyShowcase strategy={{ key, goal, business_types: ['store'] }} size="large" percent={percent} />);
            const text = container.textContent;
            unmount();
            return text;
        };
        // Los de fábrica: el de clientes dormidos da 15 %; el de cumpleaños y el del aniversario, 10 %.
        expect(store('winback', 'sell_again')).toContain('15 % de descuento');
        expect(store('birthday', 'loyalty')).toContain('10 % de descuento');
        expect(store('birthday', 'loyalty')).toContain('CUMPLE10');
        expect(store('first_purchase_anniversary', 'loyalty')).toContain('GRACIAS10');
        // El que eligió la persona y, sin él, ni cupón ni regalo.
        expect(store('winback', 'sell_again', 25)).toContain('VUELVE25');
        expect(store('winback', 'sell_again', 0)).not.toMatch(/descuento|regalo|cupón/);
        expect(store('welcome_popup', 'capture')).toContain('10 % en tu primera compra');
        expect(store('welcome_popup', 'capture', 0)).toContain('Entérate antes que nadie');
        expect(store('welcome_popup', 'capture', null)).toContain('Un regalo para tu primera compra');
    });

    it('en un negocio de servicios la ventana ofrece ayuda, no una guía que nadie manda (0.84.0, N7)', () => {
        const { container } = renderIn(workspace('services'), <StrategyShowcase strategy={{ key: 'welcome_popup', goal: 'capture', business_types: ['store', 'services'] }} size="large" />);
        expect(container.textContent).toContain('¿Te ayudamos?');
        expect(container.textContent).not.toMatch(/guía|descuento/i);
    });

    it('cada estrategia, en tienda y en servicios, sin textos faltantes; en servicios, sin carrito, pedido ni precios', () => {
        for (const type of ['store', 'services'] as const) {
            for (const s of STRATEGIES) {
                // Un negocio de servicios no ve las estrategias solo de tienda en el catálogo.
                if (type === 'services' && !s.business_types.includes('services')) continue;
                const { container, unmount } = renderIn(workspace(type), <StrategyShowcase strategy={s} size="large" />);
                const stage = container.querySelector('[data-scene]');
                expect(stage, s.key).not.toBeNull();
                expect(stage?.getAttribute('aria-hidden'), s.key).toBe('true');
                expect(container.textContent, s.key).not.toMatch(/strategies\.showcase/);
                expect(container.querySelector('figcaption')?.textContent, s.key).toMatch(/^Así /);
                if (stage?.getAttribute('data-variant') === 'services') {
                    expect(container.querySelectorAll(STORE_PARTS).length, `${s.key} (servicios)`).toBe(0);
                    expect(container.textContent, `${s.key} (servicios)`).not.toMatch(STORE_WORDS);
                }
                unmount();
            }
        }
    });

    it('las estrategias de los dos tipos cambian a servicios en un negocio sin tienda', () => {
        const both = STRATEGIES.filter((s) => s.business_types.length === 2);
        expect(both.length).toBeGreaterThan(3);
        for (const s of both) {
            const { container, unmount } = renderIn(workspace('services'), <StrategyShowcase strategy={s} />);
            expect(container.querySelector('[data-scene]')?.getAttribute('data-variant'), s.key).toBe('services');
            expect(container.querySelectorAll(STORE_PARTS).length, s.key).toBe(0);
            expect(container.textContent, s.key).not.toMatch(STORE_WORDS);
            unmount();
        }
        // La de tienda sí lleva su carrito con el precio.
        const cart = renderIn(workspace('store'), <StrategyShowcase strategy={{ key: 'abandoned_cart', goal: 'recover_sales', business_types: ['store'] }} />);
        expect(cart.container.querySelector('[data-part="cart"]')).not.toBeNull();
        expect(cart.container.textContent).toContain('$');
    });

    it('cada herramienta, en tienda y en servicios; en servicios, sin lo de tienda', () => {
        for (const type of ['store', 'services'] as const) {
            const ws = workspace(type);
            const ctx = navContext(ws);
            for (const item of toolItems().filter((i) => itemVisible(i, ctx))) {
                const { container, unmount } = renderIn(ws, <ToolShowcase item={item} />);
                const stage = container.querySelector('[data-scene]');
                expect(stage, item.key).not.toBeNull();
                expect(container.textContent, item.key).not.toMatch(/strategies\.showcase/);
                if (type === 'services') {
                    expect(stage?.getAttribute('data-variant'), item.key).toBe('services');
                    expect(container.querySelectorAll(STORE_PARTS).length, item.key).toBe(0);
                    expect(container.textContent, item.key).not.toMatch(STORE_WORDS);
                }
                unmount();
            }
        }
    });

    it('Popups y formularios muestra cómo lo ve el visitante en la web, con su pie', () => {
        const onsite = toolItems().find((i) => i.key === 'onsite');
        if (!onsite) throw new Error('onsite');
        const { container } = renderIn(workspace('store'), <ToolShowcase item={onsite} size="large" />);
        expect(container.querySelector('[data-scene="wheel"]')).not.toBeNull();
        expect(container.textContent).toContain('En tu web');
        expect(container.querySelector('figcaption')?.textContent).toBe('Así lo ven tus visitantes en tu web.');
    });

    it('los montos salen en la moneda del negocio', () => {
        const { container } = renderIn(workspace('store', 'MXN'), <StrategyShowcase strategy={{ key: 'abandoned_cart', goal: 'recover_sales', business_types: ['store'] }} />);
        expect(container.querySelector('[data-part="cart"]')?.textContent).toMatch(/1[.,]?100/);
    });
});

describe('«La usan…» en la pestaña Herramientas (E21)', () => {
    const one = [{ key: 'reviews', name: 'Pide reseñas' }];
    const many = Array.from({ length: 28 }, (_, i) => ({ key: `s${i}`, name: `Estrategia ${i}` }));

    it('nombra una o dos; con más, cuántas y dos de ejemplo', () => {
        const a = render(
            <MemoryRouter>
                <p>
                    <UsedBy used={one} base="/w/ws_1" />
                </p>
            </MemoryRouter>,
        );
        expect(a.container.textContent).toBe('La usa Pide reseñas.');
        a.unmount();

        const b = render(
            <MemoryRouter>
                <p>
                    <UsedBy used={[...one, { key: 'nps', name: 'Mide la satisfacción' }]} base="/w/ws_1" />
                </p>
            </MemoryRouter>,
        );
        expect(b.container.textContent).toBe('La usan Pide reseñas y Mide la satisfacción.');
        b.unmount();

        const c = render(
            <MemoryRouter>
                <p>
                    <UsedBy used={many} base="/w/ws_1" />
                </p>
            </MemoryRouter>,
        );
        expect(c.container.textContent).toBe('La usan 28 estrategias, como Estrategia 0 y Estrategia 1.');
        expect(c.container.querySelectorAll('a')).toHaveLength(2);
        expect(c.container.querySelector('a')).toHaveAttribute('href', '/w/ws_1/estrategias/s0');
        c.unmount();

        const d = render(<UsedBy used={[]} base="/w/ws_1" />);
        // Que ninguna la use no se dice (0.84.0): se repetía en casi todas las tarjetas.
        expect(d.container).toBeEmptyDOMElement();
    });
});
