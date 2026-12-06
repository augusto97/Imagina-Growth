import { describe, expect, it } from 'vitest';
import { settingsPayload } from './logic';
import { defaultReview, normalizeReview, reviewFigures, reviewPayload, reviewProblems, reviewsSomething, topicTitle } from './reviewer';
import type { AgentSettings } from './types';

/* El revisor en temas delicados (0.22.0, docs/diseno/acciones-revisor.md §3.3). */

const HOLD = 'Déjame revisarlo con el equipo y ya te respondo.';

describe('revisor', () => {
    it('de fábrica: apagado, los cuatro temas, 15 minutos, pasar al equipo y avisar al cliente', () => {
        expect(defaultReview(HOLD)).toEqual({
            enabled: false,
            topics: { complaint: true, refund: true, legal: true, health: true },
            custom: [],
            timeout_minutes: 15,
            on_timeout: 'handoff',
            hold_message: true,
            hold_text: HOLD,
        });
        expect(normalizeReview(undefined, HOLD)).toEqual(defaultReview(HOLD));
    });

    it('lee lo que manda el hub (temas como mapa o como lista) y corrige lo que no vale', () => {
        const r = normalizeReview({ enabled: true, topics: ['refund'], custom: [{ key: 'garantia', title: 'Garantías', description: 'Cambios por garantía' }], timeout_minutes: 7, on_timeout: 'send', hold_message: false, hold_text: null }, HOLD);
        expect(r.topics).toEqual({ complaint: false, refund: true, legal: false, health: false });
        expect(r.timeout_minutes).toBe(15);
        expect(r.on_timeout).toBe('send');
        expect(r.hold_message).toBe(false);
        expect(r.hold_text).toBe(HOLD);
        expect(r.custom).toEqual([{ key: 'garantia', title: 'Garantías', description: 'Cambios por garantía' }]);
        expect(normalizeReview({ topics: { legal: false } }, HOLD).topics.legal).toBe(false);
        // Mientras se escribe, el aviso puede quedar vacío (no vuelve solo al de fábrica).
        expect(normalizeReview({ hold_text: '' }, HOLD).hold_text).toBe('');
    });

    it('guarda los temas propios con su clave, sin filas vacías y sin repetir las de fábrica', () => {
        const r = {
            ...defaultReview(HOLD),
            custom: [
                { key: 'garantia', title: ' Garantías ', description: '' },
                { key: '', title: 'Reembolso', description: 'Otra vez' },
                { key: '', title: 'Envíos al exterior', description: '' },
                { key: '', title: '', description: '' },
            ],
        };
        expect(reviewPayload(r).custom).toEqual([
            { key: 'garantia', title: 'Garantías', description: '' },
            { key: 'reembolso', title: 'Reembolso', description: 'Otra vez' },
            { key: 'envios_al_exterior', title: 'Envíos al exterior', description: '' },
        ]);
        // «refund» es de fábrica; un tema propio no puede usar esa clave.
        expect(reviewPayload({ ...r, custom: [{ key: 'refund', title: 'Refund', description: '' }] }).custom[0]?.key).toBe('refund_2');
    });

    it('dice lo que el hub no va a aceptar', () => {
        const r = {
            ...defaultReview(HOLD),
            hold_text: ' ',
            custom: [
                { key: '', title: '', description: 'Sin título' },
                { key: '', title: 'x'.repeat(41), description: 'y'.repeat(201) },
            ],
        };
        expect(reviewProblems(r)).toEqual({
            'custom.0.title': { key: 'required' },
            'custom.1.title': { key: 'tooLong', values: { max: 40 } },
            'custom.1.description': { key: 'tooLong', values: { max: 200 } },
            hold_text: { key: 'required' },
        });
        const eleven = Array.from({ length: 11 }, (_, i) => ({ key: '', title: `Tema ${String(i)}`, description: '' }));
        expect(reviewProblems({ ...defaultReview(HOLD), custom: eleven }).custom).toEqual({ key: 'tooMany', values: { max: 10 } });
        expect(reviewProblems(defaultReview(HOLD))).toEqual({});
    });

    it('revisa algo solo si está prendido y con algún tema', () => {
        expect(reviewsSomething(defaultReview(HOLD))).toBe(false);
        const on = { ...defaultReview(HOLD), enabled: true };
        expect(reviewsSomething(on)).toBe(true);
        expect(reviewsSomething({ ...on, topics: { complaint: false, refund: false, legal: false, health: false } })).toBe(false);
        expect(reviewsSomething({ ...on, topics: { complaint: false, refund: false, legal: false, health: false }, custom: [{ key: 'x', title: 'Garantías', description: '' }] })).toBe(true);
    });

    it('el nombre de un tema y las cifras del desempeño', () => {
        const custom = [{ key: 'garantia', title: 'Garantías' }];
        expect(topicTitle('refund', custom, (t) => `«${t}»`)).toBe('«refund»');
        expect(topicTitle('garantia', custom, (t) => t)).toBe('Garantías');
        expect(topicTitle('borrado', custom, (t) => t)).toBe('borrado');
        expect(reviewFigures({ ok: 1 } as never)).toBeNull();
        expect(reviewFigures({ requested: 10, approved: 6, edited: 2, discarded: 1, expired: 1, median_minutes: 4 })).toEqual({
            requested: 10,
            approved: 6,
            edited: 2,
            discarded: 1,
            expired: 1,
            median: 4,
            approvedRate: 0.6,
        });
    });

    it('se guarda con el resto de los ajustes, y no se manda si el hub no lo conoce', () => {
        const s = { skills: {}, personality: { greeting: null }, discount_rules: { enabled: false }, handoff_rules: {}, attention: {}, follow_up: {}, learning: {} } as unknown as AgentSettings;
        expect('review' in settingsPayload(s)).toBe(false);
        const withReview = settingsPayload({ ...s, review: { ...defaultReview(HOLD), enabled: true, custom: [{ key: '', title: 'Garantías', description: '' }] } });
        expect(withReview.review?.enabled).toBe(true);
        expect(withReview.review?.custom).toEqual([{ key: 'garantias', title: 'Garantías', description: '' }]);
    });
});
