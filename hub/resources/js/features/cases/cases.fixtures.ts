import type { CaseBrief, CaseDetail, CaseEvent, CaseRow, CaseSettings, CaseSettingsData } from './types';

/* Datos de ejemplo para las pruebas de los casos (0.91.0): uno de una tienda, abierto hace unos días. */

export function aRow(over: Partial<CaseRow> = {}): CaseRow {
    return {
        id: 'case_1',
        number: 1042,
        kind: 'claim',
        status: 'reviewing',
        waiting_on: null,
        check_on: null,
        title: 'El bolso llegó con la correa rota',
        via: 'chat',
        contact: { id: 'ct_1', name: 'Ana Rojas', phone: '+573001234567', can_open: true },
        owner: { id: 'usr_1', name: 'Luisa Ortiz', here: true },
        team: null,
        received_at: '2026-12-21T15:00:00+00:00',
        due_at: '2027-01-15T04:59:59+00:00',
        due_on: '2027-01-14',
        tone: 'ok',
        left: 13,
        resolved_at: null,
        took: null,
        on_time: null,
        rating: null,
        reopened: 0,
        news: null,
        order: '2210',
        reference: null,
        steps: null,
        ...over,
    };
}

export function aBrief(over: Partial<CaseBrief> = {}): CaseBrief {
    return { ...aRow(), reopen_until: null, ...over };
}

export function anEvent(over: { kind: CaseEvent['kind'] } & Record<string, unknown>): CaseEvent {
    return { id: 'cev_1', actor: 'team', by: 'Luisa Ortiz', mine: false, visible: true, at: '2026-12-21T15:00:00+00:00', body: null, files: [], sent: null, ...over } as unknown as CaseEvent;
}

export function aDetail(over: Partial<CaseDetail> = {}): CaseDetail {
    return {
        ...aRow(),
        subject: 'El bolso llegó con la correa rota',
        what: 'Compré el bolso negro el 15 y llegó con la correa rota. Quiero que me lo cambien.',
        theirs: false,
        reads: false,
        by: 'Luisa Ortiz',
        known: true,
        sender: null,
        email: 'ana@example.com',
        days: 15,
        first_due_on: null,
        checklist: [],
        answer: null,
        cancel_reason: null,
        cancelled_at: null,
        reopen_until: null,
        about: { type: 'order', id: 'ord_1', number: '2210', status: 'completed', total: '185000.00', currency: 'COP', at: '2026-12-15T15:00:00+00:00' },
        reference: null,
        parent: null,
        next: [],
        conversation_id: 'conv_1',
        history: [anEvent({ kind: 'opened' })],
        version: 'cev_1',
        news_at: null,
        route: { via: 'chat', channel: 'whatsapp', account: 'Bolsos Sol', away: false, missing: [], to: null },
        link: 'https://growth.test/caso/abc',
        policy: 'Cambios hasta 30 días después de la compra.',
        limits: { files: 5, fileMb: 10, totalMb: 24, types: ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'] },
        ...over,
    };
}

/** Los ajustes de una tienda en Colombia que no ha cambiado nada, con menos pasos. */
export function someSettings(over: Partial<CaseSettingsData> = {}, own: Partial<CaseSettings> = {}): CaseSettingsData {
    const rule = { on: true, days: 15 };
    return {
        settings: {
            kinds: { request: rule, complaint: rule, claim: rule, return: rule, warranty: rule, suggestion: rule },
            owner: null,
            team: null,
            steps: { return: ['Recibimos el producto', 'Lo revisamos'], warranty: ['Recibimos el producto', 'Lo arreglamos o lo cambiamos'] },
            quiet: true,
            menu: false,
            ...own,
        },
        country: 'CO',
        legal: 15,
        limits: { days: 60, steps: 8, step: 80 },
        alone: true,
        ...over,
    };
}
