import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/segments.json';
import { ExampleCard } from './OneByOneList';
import { ROW_STATES, TEMPLATE_MAX, WHY_REASONS, canSendRow, countByState, maxLength, oneByOnePath, rowState, whyKey, type OneByOneItem } from './oneByOne';

/* «Escribirles uno por uno» (0.27.0, K4): la lógica pura de la lista. */

function item(over: Partial<OneByOneItem> = {}): OneByOneItem {
    return {
        contact: { id: 'ct_1', name: 'Ana' },
        last_message: null,
        reach: { mode: 'text', channel: 'whatsapp', reason: null },
        policy: { status: 'allow', reason: null, until: null },
        facts: { orders_count: 2, last_order_at: null, expected_next_order_at: null, churn_band: null, rfm_segment: null },
        sent: null,
        ...over,
    };
}

describe('rowState', () => {
    it('dice si se le puede escribir, más tarde, no se puede o ya le escribiste', () => {
        expect(rowState(item())).toBe('ready');
        expect(rowState(item({ policy: { status: 'defer', reason: 'sunday', until: '2026-12-14T13:00:00Z' } }))).toBe('later');
        expect(rowState(item({ policy: { status: 'deny', reason: 'no_consent', until: null } }))).toBe('blocked');
        expect(rowState(item({ reach: { mode: 'none', channel: null, reason: 'no_template' }, policy: { status: 'deny', reason: 'no_template', until: null } }))).toBe('blocked');
        // Ya le escribiste gana: no se le vuelve a ofrecer enviar.
        expect(rowState(item({ sent: { at: '2026-12-10T15:00:00Z', channel: 'whatsapp' } }))).toBe('sent');
    });

    it('cuenta por estado para los filtros', () => {
        const counts = countByState([item(), item({ policy: { status: 'deny', reason: 'no_consent', until: null } }), item({ sent: { at: null, channel: null } })]);
        expect(counts).toEqual({ ready: 1, later: 0, blocked: 1, sent: 1 });
        expect(ROW_STATES).toEqual(['ready', 'later', 'blocked', 'sent']);
    });
});

describe('whyKey', () => {
    it('da el motivo del camino o de la política, y «other» si no lo conoce', () => {
        expect(whyKey(item())).toBeNull();
        expect(whyKey(item({ reach: { mode: 'none', channel: null, reason: 'no_template' }, policy: { status: 'deny', reason: 'no_template', until: null } }))).toBe('segments.oneByOne.why.no_template');
        expect(whyKey(item({ policy: { status: 'defer', reason: 'outside_hours', until: null } }))).toBe('segments.oneByOne.why.outside_hours');
        expect(whyKey(item({ policy: { status: 'deny', reason: 'algo_nuevo', until: null } }))).toBe('segments.oneByOne.why.other');
    });

    it('tiene texto para cada motivo conocido', () => {
        const why = texts.segments.oneByOne.why as Record<string, string>;
        for (const reason of [...WHY_REASONS, 'other']) {
            expect(why[reason], reason).toBeTruthy();
        }
    });
});

describe('canSendRow', () => {
    it('solo con texto, dentro del largo y si se le puede escribir ahora', () => {
        expect(canSendRow(item(), 'Hola Ana')).toBe(true);
        expect(canSendRow(item(), '   ')).toBe(false);
        expect(canSendRow(item(), 'x'.repeat(1001))).toBe(false);
        expect(canSendRow(item({ policy: { status: 'defer', reason: 'sunday', until: null } }), 'Hola')).toBe(false);
        expect(canSendRow(item({ sent: { at: null, channel: 'whatsapp' } }), 'Hola')).toBe(false);
    });

    it('la plantilla de WhatsApp va hasta 400 caracteres', () => {
        expect(maxLength('template')).toBe(TEMPLATE_MAX);
        expect(maxLength('text')).toBe(1000);
        const template = item({ reach: { mode: 'template', channel: 'whatsapp', reason: null } });
        expect(canSendRow(template, 'x'.repeat(400))).toBe(true);
        expect(canSendRow(template, 'x'.repeat(401))).toBe(false);
    });
});

it('arma la ruta de la lista de un grupo', () => {
    expect(oneByOnePath('ws_1', 'sg_9')).toBe('/w/ws_1/segmentos/sg_9/uno-por-uno');
});

describe('la persona de ejemplo', () => {
    afterEach(cleanup);

    it('muestra el mensaje sugerido, sin botones que no se pueden tocar (0.84.0)', () => {
        render(<ExampleCard example={{ name: 'Andrea Ruiz', facts: 'Preguntó hace 3 días', message: 'Hola, Andrea: ¿te ayudo con tu pedido?' }} />);
        expect(screen.getByText('Hola, Andrea: ¿te ayudo con tu pedido?')).toBeInTheDocument();
        expect(screen.queryAllByRole('button', { hidden: true })).toEqual([]);
    });
});
