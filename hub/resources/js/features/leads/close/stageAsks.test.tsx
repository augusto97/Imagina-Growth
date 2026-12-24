import { cleanup, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { LeadCard } from '../LeadCard';
import type { LeadRow } from '../types';
import { LeadNow } from './LeadNow';
import { StageAsksCard } from './StageAsksCard';
import { StageAsksDialog } from './StageAsksDialog';
import { answers, open } from './testing';
import type { AskSettings, Asks } from './types';

/* Los datos que pide cada etapa en Ajustes, y lo que dice cada tarjeta sin abrirla (0.92.0). */

const settings = (more: Partial<AskSettings> = {}): AskSettings => ({
    can_manage: true,
    max: 2,
    fields: [
        { key: 'value', label: 'Valor', custom: false },
        { key: 'budget', label: 'Presupuesto', custom: false },
        { key: 'city', label: 'Ciudad', custom: false },
        { key: 'custom.metros', label: 'Metros', custom: true },
    ],
    pipelines: [
        {
            id: 'lpl_1',
            name: 'Ventas',
            is_default: true,
            stages: [
                { key: 'new', label: 'Nuevo', kind: 'open', asks: [] },
                { key: 'offer', label: 'Propuesta', kind: 'open', asks: [{ field: 'budget', must: true }] },
                { key: 'won', label: 'Ganado', kind: 'won', asks: [] },
            ],
            suggested: { won: [{ field: 'value', must: true }] },
        },
    ],
    ...more,
});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('en Ajustes', () => {
    it('dice qué pide cada etapa y se usa lo recomendado con un toque, que se puede deshacer', async () => {
        const blank = settings();
        blank.pipelines.forEach((p) => p.stages.forEach((s) => (s.asks = [])));
        answers({ 'leads/asks': blank });
        const put = vi.spyOn(api, 'put').mockResolvedValue(blank);
        const user = open(<StageAsksCard />);
        expect(await screen.findAllByText('No pide nada')).toHaveLength(3);
        expect(screen.getByText('Ganado: Valor.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Usar lo que recomendamos' }));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/leads/pipelines/lpl_1/asks', { stages: { won: [{ field: 'value', must: true }] } });
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        useToasts.getState().toasts[0]?.action?.onClick();
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/leads/pipelines/lpl_1/asks', { stages: { won: [] } }));
    });

    it('cada dato tiene tres estados y hay un tope', async () => {
        answers({ 'leads/asks': settings() });
        const put = vi.spyOn(api, 'put').mockResolvedValue(settings());
        const close = vi.fn();
        const user = open(<StageAsksDialog pipeline="lpl_1" stage={{ key: 'offer', label: 'Propuesta' }} onClose={close} />);
        const state = (label: string) => screen.findByRole('radiogroup', { name: `¿Se pide ${label}?` });
        expect(within(await state('Presupuesto')).getByRole('radio', { name: 'Obligatorio' })).toBeChecked();
        await user.click(within(await state('Metros')).getByRole('radio', { name: 'Si lo sabe' }));
        // Con dos llegó al tope: el tercero no se prende y se dice por qué.
        await user.click(within(await state('Ciudad')).getByRole('radio', { name: 'Obligatorio' }));
        expect(screen.getByText('Una etapa pide hasta 2 datos. Quita uno para agregar otro.')).toBeInTheDocument();
        expect(within(await state('Ciudad')).getByRole('radio', { name: 'No' })).toBeChecked();
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/leads/pipelines/lpl_1/asks', {
            stages: {
                offer: [
                    { field: 'budget', must: true },
                    { field: 'custom.metros', must: false },
                ],
            },
        });
        await waitFor(() => expect(close).toHaveBeenCalled());
    });

    it('quien no administra el embudo lo ve sin botones', async () => {
        answers({ 'leads/asks': settings({ can_manage: false }) });
        open(<StageAsksCard />);
        expect(await screen.findByText('Presupuesto')).toBeInTheDocument();
        expect(await screen.findByText('Los cambia quien administra el embudo.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Cambiar/ })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Usar lo que recomendamos' })).toBeNull();
    });
});

const row = (more: Partial<LeadRow> = {}): LeadRow =>
    ({ id: 'ld_1', stage: 'offer', contact: { id: 'ct_1', name: 'Andrea Ruiz', city: null }, service: 'Diseño', value: '100000', currency: 'COP', owner: null, score: 40, temperature: 'warm', origin: 'form', channel: null, created_at: '2027-11-01T10:00:00Z', first_response_at: '2027-11-01T10:05:00Z', last_activity_at: null, won_at: null, lost_at: null, ...more }) as unknown as LeadRow;
const card = (more: Partial<LeadRow>) => open(<LeadCard lead={row(more)} now={Date.parse('2027-11-02T10:00:00Z')} onOpen={() => undefined} />);

describe('en la tarjeta', () => {
    it('dice en qué quedó, qué le falta y si se está enfriando', () => {
        card({ status: { kind: 'we_send', text: 'Quedamos de enviarle la propuesta hoy', quote: 'hoy le mando la propuesta', tone: 'today' }, missing: ['Presupuesto', 'Ciudad'] });
        expect(screen.getByTestId('lead-status')).toHaveTextContent('Quedamos de enviarle la propuesta hoy');
        expect(screen.getByTestId('lead-missing')).toHaveTextContent('Le falta: Presupuesto y Ciudad');
        expect(screen.queryByTestId('lead-idle')).toBeNull();
    });

    it('sin nada pendiente lo señala; sin nada que decir no ocupa lugar', () => {
        card({ idle: true });
        expect(screen.getByTestId('lead-idle')).toHaveTextContent('Sin próximo paso');
        cleanup();
        // Sobra si ya dice algo más urgente: que nadie le ha respondido o que se está enfriando.
        card({ idle: true, first_response_at: null });
        expect(screen.queryByTestId('lead-idle')).toBeNull();
        cleanup();
        card({ idle: true, status: { kind: 'silence', text: 'Le escribiste hace 10 días y no ha contestado', quote: null, tone: 'cold' } });
        expect(screen.queryByTestId('lead-idle')).toBeNull();
        cleanup();
        card({});
        for (const id of ['lead-status', 'lead-missing', 'lead-idle']) expect(screen.queryByTestId(id)).toBeNull();
    });
});

describe('en la ficha y al lado del chat', () => {
    const asks: Asks = { stage: 'offer', label: 'Propuesta', kind: 'open', fields: [{ key: 'budget', label: 'Presupuesto', type: 'text', options: [], must: true, value: null, at: null, quote: null, from: null }] };

    it('«Completar» abre lo que falta, y la frase de donde salió se ve debajo', async () => {
        const complete = vi.fn();
        const user = open(<LeadNow lead={{ status: { kind: 'thinking', text: 'Lo está pensando', quote: 'déjeme lo pienso', tone: null }, asks }} name="Andrea Ruiz" onComplete={complete} />);
        expect(screen.getByText('«déjeme lo pienso»')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Completar lo que le falta a Andrea Ruiz' }));
        expect(complete).toHaveBeenCalledWith(asks);
    });

    it('al lado del chat no repite que falta contestarle', () => {
        open(<LeadNow lead={{ status: { kind: 'waiting', text: 'Espera tu respuesta hace 2 h', quote: null, tone: 'today' } }} name="Andrea Ruiz" inChat />);
        expect(screen.queryByTestId('lead-status')).toBeNull();
    });
});
