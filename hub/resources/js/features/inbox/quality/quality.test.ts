import { describe, expect, it } from 'vitest';
import { METRICS_PARAMS, periodFrom, withPeriod } from '../metricsPeriod';
import { type QualityView, TEAM_VIEW, viewFrom, withView } from './quality';

/* Lo que «Métricas» guarda en la dirección (0.88.0): al volver de un chat, todo sigue como estaba. */

const at = (query: string) => new URLSearchParams(query);

describe('el periodo en la dirección', () => {
    it('va y vuelve, y sin uno que sirva son los últimos 30 días', () => {
        for (const period of [{ days: 7 }, { days: 30 }, { days: 90 }, { from: '2026-12-01', to: '2026-12-15' }]) {
            expect(periodFrom(withPeriod(at('tab=metricas&ver=calidad&dias=90'), period))).toEqual(period);
        }
        expect(withPeriod(at('tab=metricas&desde=2026-12-01&hasta=2026-12-15'), { days: 30 }).toString()).toBe('tab=metricas');
        for (const bad of ['', 'dias=12', 'dias=abc', 'desde=2026-12-15&hasta=2026-12-01', 'desde=2026-12-01', 'desde=2020-01-01&hasta=2026-12-01', 'desde=ayer&hasta=hoy']) {
            expect(periodFrom(at(bad))).toEqual({ days: 30 });
        }
    });
});

describe('qué se ve en la dirección', () => {
    it('va y vuelve sin tocar lo demás', () => {
        const views: QualityView[] = [TEAM_VIEW, { person: 'usr_1', topic: 'act_1', low: false, list: null }, { person: 'usr_1', topic: null, low: true, list: 'chats' }, { person: 'usr_1', topic: null, low: false, list: 'comments' }];
        for (const view of views) {
            const params = withView(at('tab=metricas&ver=calidad&dias=7&persona=usr_9&sobre=act_9&bajas=1&lista=chats'), view);
            expect(viewFrom(params)).toEqual(view);
            expect([params.get('tab'), params.get('ver'), params.get('dias')]).toEqual(['metricas', 'calidad', '7']);
        }
    });

    it('un enlace mal copiado abre a todo el equipo', () => {
        expect(viewFrom(at('persona=../../otro&sobre=x&bajas=no&lista=nada'))).toEqual(TEAM_VIEW);
    });

    it('al pasar a otra pestaña se quita todo lo que «Métricas» dejó', () => {
        const all = withPeriod(withView(at('tab=metricas&ver=calidad'), { person: 'usr_1', topic: 'act_1', low: true, list: 'chats' }), { from: '2026-12-01', to: '2026-12-15' });
        all.set('dias', '7');
        for (const name of METRICS_PARAMS) all.delete(name);
        expect(all.toString()).toBe('tab=metricas');
    });
});
