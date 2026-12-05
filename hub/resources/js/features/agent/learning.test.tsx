import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { LearningSection } from './Learning';
import { statusBadge } from './logic';
import type { AgentLesson, AgentSettings, LessonsResponse } from './types';

/* «Lo que aprendió» (0.12.0): cómo aprende, si recuerda y las lecciones por aprobar y en uso. */

const workspace = {
    id: 'ws_1',
    name: 'Imagina La Web',
    slug: 'imagina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function lesson(patch: Partial<AgentLesson>): AgentLesson {
    return {
        id: 'agl_1',
        lesson: 'Si preguntan por envíos fuera de Colombia, aclara que solo enviamos dentro del país.',
        kind: 'behavior',
        status: 'active',
        source: 'edited',
        times: 1,
        example: null,
        conversation_id: null,
        created_at: '2026-12-01T15:00:00Z',
        updated_at: '2026-12-01T15:00:00Z',
        ...patch,
    };
}

function lessons(data: AgentLesson[]): LessonsResponse {
    return {
        learning: { mode: 'auto', memory: true, ask: true },
        max_active: 40,
        counts: { active: data.filter((l) => l.status === 'active').length, pending: data.filter((l) => l.status === 'pending').length, dismissed: 0 },
        data,
    };
}

const settings = { learning: { mode: 'auto', memory: true, ask: true } } as AgentSettings;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** La sección con el estado de los ajustes como en el estudio (los cambios esperan la barra de guardar). */
function Harness({ onChange }: { onChange: (s: AgentSettings) => void }) {
    const [s, setS] = useState<AgentSettings>(settings);
    return (
        <LearningSection
            s={s}
            set={(patch) => {
                const next = { ...s, ...patch };
                setS(next);
                onChange(next);
            }}
        />
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo que aprendió el agente', () => {
    it('muestra primero lo que espera aprobación, con de dónde salió, y lo aprueba', async () => {
        const pending = lesson({
            id: 'agl_2',
            lesson: 'El envío a Medellín vale $12.000.',
            kind: 'fact',
            status: 'pending',
            source: 'team_reply',
            times: 2,
            example: { customer: '¿Cuánto vale el envío a Medellín?', team: 'Vale $12.000 y llega en 2 días.' },
        });
        vi.spyOn(api, 'get').mockResolvedValue(lessons([pending, lesson({})]));
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: { ...pending, status: 'active' } });
        const user = userEvent.setup();
        render(wrap(<Harness onChange={() => undefined} />));

        const box = await screen.findByRole('heading', { name: 'Por aprobar (1)' });
        const card = box.closest('section') as HTMLElement;
        expect(within(card).getByText('El envío a Medellín vale $12.000.')).toBeTruthy();
        expect(within(card).getByText('Dato del negocio')).toBeTruthy();
        expect(within(card).getByText(/aprendida 2 veces/)).toBeTruthy();
        expect(within(card).getByText('Vale $12.000 y llega en 2 días.')).toBeTruthy();
        expect(screen.getByRole('heading', { name: 'En uso · 1 de 40' })).toBeTruthy();

        await user.click(within(card).getByRole('button', { name: 'Aprobar' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/agent/lessons/agl_2', { status: 'active' }));
    });

    it('cambia el texto de una lección en uso y deja de usarla', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(lessons([lesson({})]));
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: lesson({}) });
        const user = userEvent.setup();
        render(wrap(<Harness onChange={() => undefined} />));

        await user.click(await screen.findByRole('button', { name: 'Cambiar' }));
        const box = screen.getByRole('textbox', { name: 'Lección' });
        await user.clear(box);
        await user.type(box, 'Solo enviamos dentro de Colombia.');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/agent/lessons/agl_1', { lesson: 'Solo enviamos dentro de Colombia.' }));

        await user.click(await screen.findByRole('button', { name: 'Dejar de usar' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/agent/lessons/agl_1', { status: 'dismissed' }));
    });

    it('sin lecciones explica cómo aprende; enseñarle algo lo guarda en uso', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(lessons([]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: lesson({ source: 'manual' }) });
        const user = userEvent.setup();
        render(wrap(<Harness onChange={() => undefined} />));

        expect(await screen.findByText('Todavía no aprendió nada')).toBeTruthy();
        const teach = screen.getByRole('button', { name: 'Enseñar' });
        expect((teach as HTMLButtonElement).disabled).toBe(true);
        await user.type(screen.getByRole('textbox', { name: 'Enséñale algo' }), 'No vuelvas a preguntar lo que ya respondieron.');
        await user.click(teach);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/lessons', { lesson: 'No vuelvas a preguntar lo que ya respondieron.' }));
    });

    it('el modo de aprender y la memoria van con los ajustes del estudio', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(lessons([]));
        const onChange = vi.fn();
        const user = userEvent.setup();
        render(wrap(<Harness onChange={onChange} />));

        await user.click(screen.getByRole('radio', { name: /Te pide aprobar/ }));
        expect(onChange).toHaveBeenLastCalledWith(expect.objectContaining({ learning: { mode: 'review', memory: true, ask: true } }));
        await user.click(screen.getByRole('switch', { name: /Recordar lo que dice cada persona/ }));
        expect(onChange).toHaveBeenLastCalledWith(expect.objectContaining({ learning: { mode: 'review', memory: false, ask: true } }));
    });

    it('un turno que no se envió porque la persona escribió otra vez se ve como neutro', () => {
        expect(statusBadge('superseded')).toBe('secondary');
        expect(i18n.getFixedT('es-CO')('agent.status.superseded')).toBe('Lo respondió el siguiente');
    });
});
