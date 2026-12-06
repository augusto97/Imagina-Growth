import { describe, expect, it } from 'vitest';
import i18n, { loadAllTexts } from '@/lib/i18n';
import {
    ALWAYS,
    type AgentProcedure,
    changeText,
    conditionText,
    filterProcedures,
    isAlways,
    meterTone,
    moveSection,
    newSection,
    placeholdersIn,
    procedureKey,
    procedurePayload,
    procedureProblem,
    sectionsLength,
    sectionsPayload,
} from './procedures';

function procedure(patch: Partial<AgentProcedure>): AgentProcedure {
    return {
        id: 'apr_1',
        key: 'devoluciones',
        name: 'Devoluciones',
        trigger: 'El cliente quiere devolver un producto',
        steps: 'Pide el número de pedido.',
        cautions: null,
        handoff: null,
        tools: [],
        conditions: { ...ALWAYS },
        condition_text: '',
        status: 'active',
        origin: 'own',
        template_key: null,
        example: null,
        position: 0,
        uses_count: 0,
        last_used_at: null,
        reviewed: true,
        placeholders: [],
        published: true,
        live: true,
        pending: null,
        stats: { chats: 0, handoffs: 0, orders: 0, revenue: '0.00' },
        updated_at: null,
        ...patch,
    };
}

describe('procedimientos', () => {
    it('encuentra lo que falta completar entre corchetes, sin repetir', () => {
        expect(placeholdersIn('Devuelve en [30] días a [dirección] o [30]')).toEqual(['[30]', '[dirección]']);
        expect(placeholdersIn('Sin nada que completar')).toEqual([]);
    });

    it('arma la clave a partir del nombre como el hub', () => {
        expect(procedureKey('Pedido que no llegó')).toBe('pedido_que_no_llego');
        expect(procedureKey('¡¡!!')).toBe('procedimiento');
    });

    it('dice por qué no se puede guardar todavía', () => {
        const ok = { name: 'Devoluciones', trigger: 'Cuando devuelven', steps: 'Pide el pedido' };
        expect(procedureProblem(ok)).toBeNull();
        expect(procedureProblem({ ...ok, name: ' ' })).toBe('name');
        expect(procedureProblem({ ...ok, trigger: '' })).toBe('trigger');
        expect(procedureProblem({ ...ok, steps: '' })).toBe('steps');
        expect(procedureProblem({ ...ok, cautions: 'x'.repeat(601) })).toBe('tooLong');
    });

    it('manda los textos recortados y lo vacío como null', () => {
        expect(procedurePayload({ name: ' Devoluciones ', trigger: ' a ', steps: ' b ', cautions: '  ', handoff: 'c', example: '' })).toEqual({
            name: 'Devoluciones',
            trigger: 'a',
            steps: 'b',
            cautions: null,
            handoff: 'c',
            example: null,
            tools: [],
            conditions: ALWAYS,
        });
    });

    it('filtra por texto sin tildes y por estado', () => {
        const list = [
            procedure({ id: 'a', name: 'Devoluciones' }),
            procedure({ id: 'b', name: 'Pedido que no llegó', key: 'pedido', status: 'off', pending: 'changed' }),
        ];
        expect(filterProcedures(list, 'llego', 'all').map((p) => p.id)).toEqual(['b']);
        expect(filterProcedures(list, '', 'active').map((p) => p.id)).toEqual(['a']);
        expect(filterProcedures(list, '', 'off').map((p) => p.id)).toEqual(['b']);
        expect(filterProcedures(list, '', 'pending').map((p) => p.id)).toEqual(['b']);
    });
});

describe('condiciones', () => {
    it('siempre no dice nada; lo condicionado se dice en palabras', async () => {
        await loadAllTexts();
        const t = i18n.getFixedT('es-CO');
        expect(isAlways(ALWAYS)).toBe(true);
        expect(conditionText(t, ALWAYS)).toBe('');
        expect(conditionText(t, { hours: 'closed', channels: [], customer: 'any', source: 'any' })).toBe('Solo fuera del horario de atención');
        expect(conditionText(t, { hours: 'any', channels: ['whatsapp', 'instagram'], customer: 'new', source: 'ad' })).toBe(
            'Solo por WhatsApp, Instagram y con clientes nuevos y con quienes llegan de un anuncio',
        );
        expect(isAlways({ ...ALWAYS, source: 'ad' })).toBe(false);
    });
});

describe('instrucciones por secciones', () => {
    const sections = [
        { key: 'tono', title: 'Tono', body: ' Tutea. ', conditions: { ...ALWAYS } },
        { key: 's2', title: 'Vacía', body: '   ', conditions: { ...ALWAYS } },
        { key: 'ventas', title: ' Ventas ', body: 'Ofrece el combo.', conditions: { ...ALWAYS, hours: 'closed' as const } },
    ];

    it('cuenta solo el texto y marca el medidor cerca del tope y pasado', () => {
        expect(sectionsLength(sections)).toBe('Tutea.'.length + 'Ofrece el combo.'.length);
        expect(meterTone(100, 8000)).toBe('ok');
        expect(meterTone(6800, 8000)).toBe('near');
        expect(meterTone(8001, 8000)).toBe('over');
    });

    it('una sección nueva tiene clave única o la sugerida si no está', () => {
        expect(newSection(sections).key).toBe('s4');
        expect(newSection(sections, 'limites', 'Lo que no hace')).toMatchObject({ key: 'limites', title: 'Lo que no hace', body: '' });
        expect(newSection(sections, 'tono').key).toBe('s4');
    });

    it('mueve secciones sin salirse de la lista', () => {
        expect(moveSection(sections, 2, -1).map((s) => s.key)).toEqual(['tono', 'ventas', 's2']);
        expect(moveSection(sections, 0, -1).map((s) => s.key)).toEqual(['tono', 's2', 'ventas']);
    });

    it('guarda sin las vacías y con los textos recortados', () => {
        const out = sectionsPayload(sections);
        expect(out.map((s) => s.key)).toEqual(['tono', 'ventas']);
        expect(out[1]).toMatchObject({ title: 'Ventas', body: 'Ofrece el combo.', conditions: { hours: 'closed' } });
    });
});

describe('antes y después', () => {
    it('dice cada valor como texto', () => {
        expect(changeText(null)).toBe('');
        expect(changeText('Hola')).toBe('Hola');
        expect(changeText(['a', 'b'])).toBe('a, b');
        expect(changeText({ tone: 'warm', emojis: true, length: 'short' }, ['tone', 'emojis'])).toBe('tone: warm · emojis: true');
    });
});
