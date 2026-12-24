import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import i18n from '@/lib/i18n';
import { FormAnswers } from './FormAnswers';
import { SiteFormsCard } from './SiteFormsCard';
import type { FormAnswer } from './types';

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota' } }), useCan: () => false }));

const forms: FormAnswer[] = [
    { source: 'site', form: 'Cotización', at: '2026-12-20T15:00:00Z', answers: [{ question: '¿Qué tipo de inmueble es?', answer: 'Casa campestre' }] },
    { source: 'meta', form: 'Valoración', at: '2026-12-01T15:00:00Z', answers: [{ question: '¿Cuál es tu presupuesto?', answer: 'Más de 10 millones' }] },
];

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('lo que respondió en los formularios (0.75.0)', () => {
    it('muestra el último con la pregunta que vio la persona y los anteriores a un toque', () => {
        render(<FormAnswers forms={forms} />);
        expect(screen.getByText('¿Qué tipo de inmueble es?')).toBeTruthy();
        expect(screen.getByText('Casa campestre')).toBeTruthy();
        expect(screen.getByText(/Formulario del sitio · Cotización/)).toBeTruthy();
        expect(screen.queryByText('Más de 10 millones')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Ver 1 formulario anterior' }));
        expect(screen.getByText('Más de 10 millones')).toBeTruthy();
        expect(screen.getByText(/Anuncio de Facebook o Instagram · Valoración/)).toBeTruthy();
    });

    it('sin respuestas (o con un hub de antes) no ocupa espacio', () => {
        expect(render(<FormAnswers forms={[]} />).container.innerHTML).toBe('');
        expect(render(<FormAnswers forms={undefined} />).container.innerHTML).toBe('');
    });

    it('en Ajustes se elige por formulario qué no se guarda', async () => {
        const row = { id: 'sf_1', name: 'Cotización', site: 'tienda.co', questions: [{ key: 'tipo', label: '¿Qué tipo de inmueble es?' }, { key: 'metros', label: '¿Cuántos metros?' }], skip: ['metros'], last_at: null };
        const sent: { url: string; body: unknown }[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((url: string, init?: RequestInit) => {
                if (init?.method === 'PUT') sent.push({ url, body: JSON.parse(init.body as string) });
                return Promise.resolve(new Response(JSON.stringify({ data: init?.method === 'PUT' ? row : [row] }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
            }),
        );
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <SiteFormsCard />
            </QueryClientProvider>,
        );
        expect(await screen.findByText('1 no se guarda')).toBeTruthy();
        expect(screen.getByLabelText<HTMLInputElement>('¿Cuántos metros?').checked).toBe(false);
        fireEvent.click(screen.getByLabelText('¿Qué tipo de inmueble es?'));
        await waitFor(() => expect(sent).toHaveLength(1));
        expect(sent[0]?.url).toContain('/capture/site-forms/sf_1');
        expect(sent[0]?.body).toEqual({ skip: ['metros', 'tipo'] });
    });
});
