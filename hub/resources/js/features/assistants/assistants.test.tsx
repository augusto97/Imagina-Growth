import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it } from 'vitest';
import type { Ability, Me, PlanModule, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { AssistantConnect } from './AssistantConnect';
import { exampleKinds } from './examples';

/* Conectar Claude o ChatGPT (0.90.0): la misma dirección para los dos, los pasos de cada uno y qué pedirle según el rol. */

const OWNER: Ability[] = ['viewDashboards', 'viewAllContacts', 'useInbox', 'useLeads', 'manageInbox'];

function show(abilities: Ability[] = OWNER, extra: Partial<Workspace> = {}, inPlan = true) {
    const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', abilities, ...extra } as unknown as Workspace;
    render(
        <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
            <AssistantConnect url="https://hub.test/api/mcp" inPlan={inPlan} />
        </WorkspaceContext.Provider>,
    );
}

afterEach(cleanup);

describe('conectar Claude o ChatGPT', () => {
    it('trae la dirección y los pasos de Claude, y cambia a los de ChatGPT', async () => {
        show();
        expect(screen.getByLabelText('Dirección para conectarlo')).toHaveValue('https://hub.test/api/mcp');
        expect(screen.getByRole('radio', { name: 'Claude' })).toBeChecked();
        expect(screen.getByText(/Pégala, pulsa «Continue»/)).toBeInTheDocument();
        expect(screen.getAllByRole('link')).toHaveLength(1);

        await userEvent.click(screen.getByRole('radio', { name: 'ChatGPT' }));
        expect(screen.queryByText(/Pégala, pulsa «Continue»/)).toBeNull();
        expect(screen.getByText(/conector propio/)).toBeInTheDocument();
        expect(screen.getByText(/elige el negocio y aprueba/)).toBeInTheDocument();
        expect(screen.queryByRole('link')).toBeNull();
        expect(screen.getByLabelText('Dirección para conectarlo')).toHaveValue('https://hub.test/api/mcp');
    });

    it('dice qué hacer si no ve los leads porque se conectó antes', async () => {
        show();
        await userEvent.click(screen.getByText('Lo que suele fallar'));
        expect(screen.getByText('No ve los leads ni las tareas')).toBeVisible();
        expect(screen.getByText(/vuelve a conectarlo/)).toBeVisible();
    });

    it('sin el módulo en el plan lo dice', () => {
        show(OWNER, {}, false);
        expect(screen.getByText('Tu plan no lo incluye')).toBeInTheDocument();
    });

    it('los ejemplos son de lo que esa persona puede hacer', () => {
        show();
        expect(screen.getByText('Muéstrame los leads nuevos de hoy')).toBeInTheDocument();
        expect(screen.getByText('Pasa a Ana a Propuesta y ponle una tarea para el lunes')).toBeInTheDocument();
        expect(screen.getByText(/ventas de este mes/)).toBeInTheDocument();
        cleanup();
        show(['useInbox', 'useLeads']); // un asesor
        expect(screen.getByText('Muéstrame los leads nuevos de hoy')).toBeInTheDocument();
        expect(screen.queryByText(/ventas de este mes/)).toBeNull();
    });
});

describe('exampleKinds', () => {
    it('sale del rol y del plan', () => {
        const ws = (abilities: Ability[], modules?: PlanModule[]) => ({ abilities, modules });
        expect(exampleKinds(ws(OWNER))).toEqual(['leads', 'sales', 'setup', 'agent']);
        expect(exampleKinds(ws(OWNER, ['mcp', 'inbox']))).toEqual(['sales', 'setup', 'agent']);
        expect(exampleKinds(ws(['viewDashboards'], ['services', 'mcp']))).toEqual(['sales', 'setup']);
        expect(exampleKinds(ws(['useInbox', 'useLeads'], ['services', 'mcp']))).toEqual(['leads', 'agent']);
    });
});
