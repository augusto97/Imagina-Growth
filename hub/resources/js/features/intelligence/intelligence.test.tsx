import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import i18n from '@/lib/i18n';
import texts from '@/locales/es-CO/intelligence.json';
import { Markdown, SourceBadge } from './components';
import { EXAMPLE_KEYS, askOffNotice, budgetShare, chartUnit, examplesFor, parseMarkdown } from './logic';

type Tree = { [key: string]: string | Tree };

function has(path: string): boolean {
    let node: string | Tree = texts;
    for (const part of path.split('.')) {
        if (typeof node !== 'object' || !(part in node)) return false;
        node = node[part] as string | Tree;
    }
    return typeof node === 'string';
}

/** Funciones de config/igr-ai.php y motivos de AiUnavailable. */
const FEATURES = [
    'weekly_analyst',
    'ask_data',
    'assistant',
    'copilot',
    'content',
    'sales_agent',
    'inbound_classifier',
    'review_moderator',
    'profile_summary',
    'review_summary',
    'monthly_report',
    'lead_qualifier',
    'lead_brief',
    'lead_followup',
    'lead_funnel',
    'reactivation',
    'agent_memory',
    'agent_learning',
    'agent_questions',
    'agent_frictions',
    'quote_items',
    'chat_says',
    'chat_incidents',
    'agent_knowledge_review',
    'agent_trainer',
    'agent_knowledge_check',
    'agent_setup',
    'agent_procedure_draft',
    'agent_test_judge',
    'agent_test_suggest',
    'conversation_quality',
    'conversation_trends',
    'inbox_rewrite',
    'inbox_recap',
    'contact_fields',
    'comment_reply',
    'comment_auto',
    'review_reply',
    'qa_polish',
    'chat_task_reader',
    'close_outcome',
    'case_intake',
    'case_answer',
];
const REASONS = ['numbers', 'disabled', 'budget', 'provider', 'refusal', 'invalid'];

describe('Inteligencia: lógica', () => {
    it('el markdown de los informes solo arma párrafos, listas y negritas, nunca HTML', () => {
        const blocks = parseMarkdown('Vendiste **$4.200.000**.\n\n**Por qué**\n\nNo hay datos.\n\n- uno\n- <b>dos</b>');
        expect(blocks).toHaveLength(4);
        expect(blocks[0]?.lines[0]).toEqual([
            { text: 'Vendiste ', bold: false },
            { text: '$4.200.000', bold: true },
            { text: '.', bold: false },
        ]);
        expect(blocks[3]?.kind).toBe('list');
        render(<Markdown body={'- <b>dos</b>'} />);
        expect(screen.getByText('<b>dos</b>')).toBeTruthy();
    });

    it('el uso del presupuesto queda entre 0 y 1 y las unidades se traducen a las de los gráficos', () => {
        expect(budgetShare(5, 25)).toBe(0.2);
        expect(budgetShare(40, 25)).toBe(1);
        expect(budgetShare(3, 0)).toBe(0);
        expect(chartUnit('percent')).toBe('ratio');
        expect(chartUnit('money')).toBe('money');
        expect(chartUnit(undefined)).toBe('count');
    });

    it('los ejemplos de «Pregúntale» cambian con el tipo de negocio y cada uno tiene su texto', () => {
        expect(examplesFor({ store: true }).kind).toBe('store');
        expect(examplesFor({ store: false }).kind).toBe('services');
        const examples = (texts as unknown as { intelligence: { ask: { examplesBy: Record<string, Record<string, string>> } } }).intelligence.ask.examplesBy;
        for (const kind of ['store', 'services'] as const) {
            expect(EXAMPLE_KEYS[kind].length).toBeGreaterThanOrEqual(3);
            for (const key of EXAMPLE_KEYS[kind]) {
                expect(examples[kind]?.[key]).toBeTypeOf('string');
            }
        }
    });
});

describe('«Pregúntale» sin IA (0.59.0)', () => {
    it('dice el motivo antes de preguntar y la salida según quién lo ve', () => {
        expect(askOffNotice(undefined, true)).toBeNull();
        expect(askOffNotice({ available: true, reason: null }, true)).toBeNull();
        // Apagada: quien administra la plataforma la enciende; los demás la piden.
        expect(askOffNotice({ available: false, reason: 'disabled' }, true)).toEqual({
            reason: 'disabled',
            body: 'intelligence.ask.off.bodyAdmin',
            action: { to: 'plataforma?pestana=ajustes&seccion=ai', label: 'intelligence.ask.off.turnOn' },
        });
        expect(askOffNotice({ available: false, reason: 'disabled' }, false)?.action).toBeNull();
        // Sin el motivo (un hub anterior) cuenta como apagada; fuera del plan o sin cupo, al plan.
        expect(askOffNotice({ available: false }, false)?.reason).toBe('disabled');
        expect(askOffNotice({ available: false, reason: 'budget' }, false)).toMatchObject({ body: 'intelligence.ask.off.body_budget', action: { to: 'facturacion' } });
        for (const reason of ['disabled', 'plan', 'budget'] as const) {
            const notice = askOffNotice({ available: false, reason }, false);
            expect(has(`intelligence.ask.off.title_${reason}`)).toBe(true);
            expect(notice && has(notice.body)).toBe(true);
        }
    });
});

describe('Inteligencia: textos', () => {
    it('tiene texto para cada función de IA y cada motivo de respaldo', () => {
        const missing = [...FEATURES.map((f) => `intelligence.features.${f}`), ...REASONS.map((r) => `intelligence.fallback.${r}`)].filter((k) => !has(k));
        expect(missing).toEqual([]);
    });

    it('todo texto generado se marca: con IA o sin IA', () => {
        void i18n.changeLanguage('es-CO');
        render(
            <TooltipProvider>
                <SourceBadge source="ai" />
                <SourceBadge source="fallback" reason="numbers" />
            </TooltipProvider>,
        );
        expect(screen.getByText('Escrito con IA')).toBeTruthy();
        expect(screen.getByText('Sin IA')).toBeTruthy();
    });
});

describe('valores de dimensión en las respuestas (0.61.0)', () => {
    it('el canal y el dispositivo usan su nombre de Analítica; lo vacío es «Sin dato»', async () => {
        const { dimensionValue } = await import('./logic');
        expect(dimensionValue('channel', 'unknown')).toEqual({ key: 'analytics.channel.unknown', fallback: 'unknown' });
        expect(dimensionValue('channel', null)).toEqual({ key: 'analytics.channel.unknown', fallback: '' });
        expect(dimensionValue('device', 'mobile')).toEqual({ key: 'analytics.device.mobile', fallback: 'mobile' });
        expect(dimensionValue('city', '')).toEqual({ key: 'intelligence.ask.noValue', fallback: '—' });
        expect(dimensionValue('city', ' Medellín ')).toEqual({ text: 'Medellín' });
        expect(dimensionValue('payment_method', 'PSE')).toEqual({ text: 'PSE' });
        expect(i18n.t('analytics.channel.unknown')).toBe('Sin canal');
        expect(texts.intelligence.ask.noValue).toBe('Sin dato');
    });
});
