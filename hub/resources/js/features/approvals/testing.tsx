import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import type { Ability, Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { ApprovalRequest, AskOptions, SeenCopy } from './types';

/* Lo que repiten las pruebas de las aprobaciones: el negocio, un pedido y lo que se ve de una campaña. */

export const ALL: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'manageWorkspace'];

export function show(ui: ReactNode, { abilities = ALL, at = '/' }: { abilities?: Ability[]; at?: string } = {}) {
    const workspace = { id: 'ws_1', name: 'Café La Montaña', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities, connections: {} } as unknown as Workspace;
    const me = { user: { id: 'usr_1', name: 'Camila Rojas', email: 'camila@cafe.co' }, workspaces: [workspace] } as unknown as Me;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={[at]}>
                        <Routes>
                            <Route path="/" element={ui} />
                            <Route path="/w/:ws/aprobar/:approvalId" element={ui} />
                            <Route path="*" element={<Where />} />
                        </Routes>
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

function Where() {
    const { pathname, search } = useLocation();
    return <p data-testid="where">{pathname + search}</p>;
}

export const options = (over: Partial<AskOptions> = {}): AskOptions => ({
    required: false, can_approve: true, only_these: false, can_email: true,
    people: [
        { id: 'usr_2', name: 'Pedro Páez', email: 'pedro@cafe.co', role: 'admin', agency: false },
        { id: 'usr_3', name: 'Marta Vélez', email: 'marta@agencia.co', role: 'marketing', agency: true },
    ],
    guests: [{ name: 'Laura Gómez', channel: 'email', contact: 'laura@ejemplo.com' }],
    campaigns: [{ id: 'cmp_1', name: 'Rebajas de enero', problem: null, closes_at: '2027-01-07T15:00:00Z', dated: true, reminder: true, waits_meta: false }],
    ...over,
});

export const copy = (over: Partial<SeenCopy> = {}): SeenCopy => ({
    id: 'aqi_1', campaign: { id: 'cmp_1', name: 'Rebajas de enero', status: 'draft' }, title: 'Hola Laura, llegaron las rebajas', channel: 'whatsapp',
    facts: [
        { key: 'people', label: 'A quién', value: 'Unas 1.240 personas', notes: ['Grupo «Clientes frecuentes».'] },
        { key: 'when', label: 'Cuándo', value: 'Jueves 7 de enero a las 10:00 a. m. (hora de Bogotá)', notes: [] },
        { key: 'cost', label: 'Cuánto cuesta', value: 'Unos $248.000', notes: [] },
    ],
    versions: [
        {
            key: 'A', weight: 1, name: null,
            message: { kind: 'whatsapp', header: { type: 'image', value: 'https://ejemplo.com/foto.jpg' }, text: 'Hola Laura, llegaron las *rebajas*', footer: 'Responde BAJA', buttons: [{ type: 'URL', text: 'Ver la tienda', to: 'https://www.ejemplo.com/tienda/' }] },
        },
    ],
    changes: [], fingerprint: 'f'.repeat(64), status: 'waiting', dated: true, due_at: '2027-01-07T15:00:00Z', answered_at: null, answered_name: null, answered_from: null, comment: null, outcome: null, outcome_note: null, changed: null, closed_at: null,
    ...over,
});

export const request = (over: Partial<ApprovalRequest> = {}): ApprovalRequest => ({
    id: 'apq_1', channel: 'email', on_approve: 'send', person: 'Laura Gómez', who: 'Laura', to_me: false, can_answer: false, asked_by: 'Camila Rojas', asked_at: '2027-01-04T15:00:00Z', sent_at: '2027-01-04T15:00:00Z', can_email: true,
    share: { link: 'https://growth.test/p/wpk_1/aprobar/clave', contact: 'laura@ejemplo.com', text: 'Hola, Laura. Te dejé lista una campaña: https://growth.test/p/wpk_1/aprobar/clave', whatsapp: null },
    items: [copy()],
    ...over,
});
