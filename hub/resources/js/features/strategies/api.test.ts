import { describe, expect, it } from 'vitest';
import type { Ability } from '@/api/types';
import { ApiError } from '@/lib/api';
import { activationProblem, blockingRequirements, byGoal, canActivate, canManage, forYou, inlineInputs, isOn, missingInputs, nextFix } from './api';
import type { StrategyCatalog, StrategyRequirement, StrategySummary } from './types';

const requirement = (key: StrategyRequirement['key'], met: boolean, required = true): StrategyRequirement => ({
    key,
    met,
    required,
    label: key,
    hint: met ? null : `falta ${key}`,
    action: null,
    to: met ? null : 'canales',
});

const strategy = (overrides: Partial<StrategySummary> = {}): StrategySummary => ({
    key: 'abandoned_cart',
    goal: 'recover_sales',
    audience: 'store',
    business_types: ['store'],
    verticals: 'all',
    relevant: true,
    recommended: false,
    recommended_rank: null,
    available: true,
    unavailable_reason: null,
    name: 'Recupera carritos abandonados',
    promise: '…',
    status: 'available',
    problems: [],
    modules: [],
    plans: [],
    requirements: [],
    abilities: ['manageMarketing'],
    potential: null,
    result: null,
    manage_to: null,
    activated_at: null,
    paused_at: null,
    ...overrides,
});

describe('estrategias', () => {
    it('prendida es activa o en atención; se puede activar si no está prendida ni fuera del plan', () => {
        expect(isOn('active')).toBe(true);
        expect(isOn('attention')).toBe(true);
        expect(isOn('waiting')).toBe(true);
        expect(isOn('paused')).toBe(false);
        expect(canActivate(strategy({ status: 'paused' }))).toBe(true);
        expect(canActivate(strategy({ status: 'not_in_plan' }))).toBe(false);
        expect(canActivate(strategy({ status: 'active' }))).toBe(false);
        expect(canActivate(strategy({ status: 'coming_soon', available: false, unavailable_reason: 'Próximamente' }))).toBe(false);
    });

    it('«Recomendadas para ti» sigue el orden del servidor y omite claves que no vinieron', () => {
        const data = [strategy({ key: 'abandoned_cart' }), strategy({ key: 'service_lead' }), strategy({ key: 'renewal' })];
        expect(forYou({ for_you: ['renewal', 'quote_followup', 'service_lead'], data }).map((s) => s.key)).toEqual(['renewal', 'service_lead']);
    });

    it('solo quien tiene todos los permisos de la estrategia la cambia', () => {
        const marketing: Ability[] = ['viewDashboards', 'manageMarketing'];
        expect(canManage(strategy(), marketing)).toBe(true);
        expect(canManage(strategy({ abilities: ['manageMarketing', 'manageInbox'] }), marketing)).toBe(false);
    });

    it('lo que bloquea son los requisitos obligatorios que faltan, en su orden; los opcionales solo avisan', () => {
        const s = strategy({ requirements: [requirement('store', true), requirement('wa_templates', false, false), requirement('channel', false), requirement('history', false)] });
        expect(blockingRequirements(s).map((r) => r.key)).toEqual(['channel', 'history']);
        expect(nextFix(s)?.key).toBe('channel');
        expect(nextFix(strategy())).toBeNull();
    });

    it('agrupa por objetivo en su orden, con las que le sirven al negocio primero', () => {
        const catalog: Pick<StrategyCatalog, 'goals' | 'data'> = {
            goals: [
                { key: 'recover_sales', name: 'Recuperar ventas', description: '' },
                { key: 'ads', name: 'Anuncios', description: '' },
                { key: 'services', name: 'Servicios', description: '' },
            ],
            data: [
                strategy({ key: 'service_lead', goal: 'services', relevant: false }),
                strategy({ key: 'abandoned_cart' }),
                strategy({ key: 'renewal', goal: 'services', relevant: true }),
            ],
        };
        expect(byGoal(catalog).map((g) => [g.goal, g.items.map((i) => i.key)])).toEqual([
            ['recover_sales', ['abandoned_cart']],
            ['services', ['renewal', 'service_lead']],
        ]);
    });

    it('lee el motivo de una activación rechazada', () => {
        const needs = new ApiError(422, 'needs_setup', 'Falta', {}, { error: 'needs_setup', message: 'Falta', requirements: [requirement('store', false)], issues: {}, to: 'sitios?conectar=1' });
        const plan = new ApiError(402, 'plan_required', 'Plan', {}, { error: 'plan_required', module: 'loyalty', modules: ['loyalty'], plans: [{ id: 'tienda_crece', name: 'Crece' }], message: 'Plan' });
        expect(activationProblem(needs)).toMatchObject({ kind: 'needs_setup', body: { to: 'sitios?conectar=1' } });
        expect(activationProblem(plan)).toMatchObject({ kind: 'plan_required', body: { module: 'loyalty' } });
        expect(activationProblem(new ApiError(422, 'coming_soon', 'Próximamente', {}, { error: 'coming_soon', message: 'Próximamente', requirements: [], issues: {}, to: null }))).toMatchObject({ kind: 'needs_setup' });
        expect(activationProblem(new Error('x'))).toBeNull();
    });
});

describe('datos que se escriben antes de prender (0.59.0)', () => {
    it('«Prender» espera a que se escriba el número o el enlace obligatorio', () => {
        const strategy = { requirements: [requirement('wa_number', false), requirement('google_url', false, false)] };
        expect(inlineInputs(strategy)).toEqual(['wa_number', 'google_review_url']);
        expect(missingInputs(strategy, {})).toEqual(['wa_number']);
        expect(missingInputs(strategy, { wa_number: '   ' })).toEqual(['wa_number']);
        expect(missingInputs(strategy, { wa_number: '+57 300 123 4567' })).toEqual([]);
        expect(missingInputs({ requirements: [requirement('wa_number', true)] }, {})).toEqual([]);
    });
});
