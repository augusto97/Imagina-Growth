import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { MemoryRouter } from 'react-router';
import type { Site } from '@/api/types';
import i18n from '@/lib/i18n';
import { formatEstimate } from '@/lib/format';
import { SitesHealthNotice } from '@/features/sites/SiteHealth';
import base from '@/locales/es-CO.json';
import copilot from '@/locales/es-CO/copilot.json';
import intelligence from '@/locales/es-CO/intelligence.json';
import measurement from '@/locales/es-CO/measurement.json';
import { makeFormatters } from './format';
import { TRAFFIC_KPIS, trafficGap, trafficTileBlank } from './results';

/* Pulido de Resultados, Anuncios, Recomendaciones y Encuesta (0.33.0, revisión de módulos R13). */

afterEach(cleanup);

const SPACES = new RegExp('[' + String.fromCharCode(160, 8239) + ']', 'g');
const nbsp = (s: string) => s.replace(SPACES, ' ');

describe('estimados redondos', () => {
    it('dos cifras significativas y en corto, sin parecer exactos', () => {
        expect(nbsp(formatEstimate(2345678, 'COP', 'es-CO'))).toBe('$2,3 M');
        expect(nbsp(formatEstimate('87450.00', 'COP', 'es-CO'))).toBe('$87 k');
        expect(nbsp(formatEstimate(950, 'COP', 'es-CO'))).toBe('$950');
        expect(nbsp(formatEstimate(999999, 'COP', 'es-CO'))).toBe('$1 M');
        expect(nbsp(formatEstimate(2345678, 'MXN', 'es-MX'))).toBe('$2.3 M');
        expect(nbsp(formatEstimate(0, 'COP', 'es-CO'))).toBe('$0');
    });

    it('«unos» va delante en la pantalla y los formatos de Resultados lo tienen', () => {
        void i18n.changeLanguage('es-CO');
        const fmt = makeFormatters('es-CO', 'COP');
        expect(nbsp(i18n.t('common.about', { amount: fmt.estimate(2345678) }))).toBe('unos $2,3 M');
        expect(nbsp(i18n.t('analytics.summary.atStake', { amount: i18n.t('common.about', { amount: fmt.estimate('2345678.00') }) }))).toBe('unos $2,3 M en juego');
        expect(fmt.estimate(null)).toBe('—');
    });
});

describe('cifras de visitas sin dato', () => {
    it('sin visitas y sin seguimiento, las tres cifras dicen «—»; con seguimiento, solo las que dividen por visitas', () => {
        expect(trafficGap(0, true)).toBe('tracking');
        expect(trafficGap(null, false)).toBe('no_visits');
        expect(trafficGap(1200, true)).toBeNull();
        for (const key of TRAFFIC_KPIS) {
            expect(trafficTileBlank(key, 'tracking')).toBe(true);
        }
        expect(trafficTileBlank('sessions', 'no_visits')).toBe(false);
        expect(trafficTileBlank('conversion_rate', 'no_visits')).toBe(true);
        expect(trafficTileBlank('revenue', 'tracking')).toBe(false);
        expect(trafficTileBlank('conversion_rate', null)).toBe(false);
        void i18n.changeLanguage('es-CO');
        expect(i18n.t('analytics.noTracking')).toBe('Falta el seguimiento de la web');
    });
});

describe('la encuesta con el aviso de salud de la web', () => {
    it('dice que la encuesta tampoco aparece si no llegan visitas del navegador', () => {
        void i18n.changeLanguage('es-CO');
        const site = {
            id: 'sit_1',
            host: 'tienda.co',
            status: 'connected',
            health_status: { state: 'lagging', causes: [{ key: 'browser_missing' }] },
        } as unknown as Site;
        render(
            <MemoryRouter>
                <SitesHealthNotice sites={[site]} base="/w/ws_1" trackerKey="survey.trackerMissing" />
            </MemoryRouter>,
        );
        expect(screen.getByRole('status')).toHaveTextContent(/tienda\.co: lo más probable es que la encuesta tampoco aparezca/);
        expect(screen.getByRole('link', { name: /Ver qué hacer/ })).toHaveAttribute('href', '/w/ws_1/sitios/sit_1');
    });
});

describe('dos nombres para la IA: tu agente y la IA', () => {
    it('ni «analista» ni «copiloto» en los nombres que ve el negocio', () => {
        const shown = [base.nav.intelligence, base.nav.copilot, intelligence.intelligence.title, copilot.copilot.page.title, intelligence.intelligence.ask.pin];
        for (const text of shown) {
            expect(text).not.toMatch(/analista|copiloto/i);
        }
        expect(base.nav.copilot).toBe('Crear con IA');
        expect(base.nav.intelligence).toBe('Tus datos con IA');
    });

    it('Anuncios sin jerga: ni «Conversions API» ni «cookie» ni «destino»', () => {
        // Las ayudas de «Agregar con mis claves» nombran los campos como los muestra cada plataforma: esas sí quedan.
        const form = Object.entries(measurement.measurement.form).filter(([key]) => key !== 'groupHelp');
        const flat = JSON.stringify(measurement.measurement.endpoint) + JSON.stringify(measurement.measurement.quality) + JSON.stringify(form) + measurement.measurement.description;
        expect(flat).not.toMatch(/Conversions API|Measurement Protocol|Events API|cookie|destino/i);
        expect(measurement.measurement.status.skipped).toBe('No se envió');
    });
});
