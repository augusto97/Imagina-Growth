import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { partScope } from './agents';
import { ATTEND_PARTS, settingsPayload } from './logic';
import { defaultOrganize, normalizeOrganize, organizeChangeText, organizeLines, organizePayload, organizeParts, organizeProblems, organizesSomething } from './organize';
import { OrganizePart, SandboxOrganizeNotes } from './Organize';
import type { AgentSettings, OrganizeSettings } from './types';

/* «Ordenar el chat» (0.24.0, inteligencia.md §6.19): etiquetas, campos del contacto, nota interna y cerrar. */

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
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
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const base = { skills: {}, personality: { greeting: null }, discount_rules: { enabled: false }, handoff_rules: {}, attention: {}, follow_up: {}, learning: {}, default_mode: 'auto' } as unknown as AgentSettings;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** La parte con su propio estado, como en el estudio. */
function Harness({ initial, onChange }: { initial: AgentSettings; onChange: (s: AgentSettings) => void }) {
    const [s, setS] = useState(initial);
    return (
        <OrganizePart
            s={s}
            set={(patch) => {
                const next = { ...s, ...patch };
                setS(next);
                onChange(next);
            }}
        />
    );
}

beforeAll(async () => {
    await loadAllTexts();
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('ordenar el chat: la lógica', () => {
    it('de fábrica todo apagado; lee lo que manda el hub y respeta lo que se está escribiendo', () => {
        expect(normalizeOrganize(undefined)).toEqual(defaultOrganize());
        expect(organizesSomething(defaultOrganize())).toBe(false);
        const o = normalizeOrganize({ labels: { enabled: true, list: [{ name: 'Mayorista ', when: 'Compra por cajas' }, 'x'] }, fields: { enabled: true }, notes: { enabled: 'si' }, close: { enabled: true, when: 'Se despidió' }, stage: { enabled: true } });
        expect(o.labels.list).toEqual([{ name: 'Mayorista ', when: 'Compra por cajas' }]);
        expect(o.notes.enabled).toBe(false);
        expect(o.close.when).toBe('Se despidió');
        expect(organizeParts(o)).toEqual(['labels', 'fields', 'close', 'stage']);
        expect(organizesSomething({ ...defaultOrganize(), stage: { enabled: true } })).toBe(true);
    });

    it('al guardar quita filas vacías y repetidas y limpia los textos', () => {
        const o: OrganizeSettings = {
            labels: {
                enabled: true,
                list: [
                    { name: '  Mayorista  ', when: ' por cajas ' },
                    { name: 'mayorista', when: '' },
                    { name: '', when: '' },
                    { name: 'Reclamo', when: '' },
                ],
            },
            fields: { enabled: false },
            notes: { enabled: true, when: '   ' },
            close: { enabled: false, when: ' Se despidió ' },
            stage: { enabled: true },
        };
        expect(organizePayload(o)).toEqual({
            labels: {
                enabled: true,
                list: [
                    { name: 'Mayorista', when: 'por cajas' },
                    { name: 'Reclamo', when: '' },
                ],
            },
            fields: { enabled: false },
            notes: { enabled: true, when: null },
            close: { enabled: false, when: 'Se despidió' },
            stage: { enabled: true },
        });
    });

    it('dice lo que el hub no va a aceptar', () => {
        const empty = { ...defaultOrganize(), labels: { enabled: true, list: [{ name: '', when: '' }] } };
        expect(organizeProblems(empty)['labels.list']?.key).toBe('noLabels');
        const bad = {
            ...defaultOrganize(),
            labels: {
                enabled: true,
                list: [
                    { name: 'x'.repeat(33), when: '' },
                    { name: '', when: 'Cuando pregunta' },
                    { name: 'Reclamo', when: '' },
                    { name: 'reclamo', when: '' },
                ],
            },
            close: { enabled: true, when: 'y'.repeat(301) },
        };
        const p = organizeProblems(bad);
        expect(p['labels.list.0.name']?.key).toBe('tooLong');
        expect(p['labels.list.1.name']?.key).toBe('required');
        expect(p['labels.list.3.name']?.key).toBe('repeated');
        expect(p['close.when']?.key).toBe('tooLong');
        expect(organizeProblems({ ...defaultOrganize(), labels: { enabled: true, list: Array.from({ length: 21 }, (_, i) => ({ name: `E${String(i)}`, when: '' })) } })['labels.list']?.key).toBe('tooMany');
    });

    it('va en los ajustes solo si llegó, y es una parte compartida de «Cómo atiende»', () => {
        expect('organize' in settingsPayload(base)).toBe(false);
        const payload = settingsPayload({ ...base, organize: { ...defaultOrganize(), close: { enabled: true, when: ' Pagó ' } } });
        expect(payload.organize?.close).toEqual({ enabled: true, when: 'Pagó' });
        expect(ATTEND_PARTS).toContain('ordenar');
        expect(partScope('atiende', 'ordenar')).toBe('shared');
    });

    it('lo que ordenó (o habría ordenado) en una línea por cosa', () => {
        const t = i18n.t.bind(i18n);
        expect(
            organizeLines(
                [
                    { kind: 'label', label: 'Mayorista' },
                    { kind: 'label', label: 'Reclamo' },
                    { kind: 'field', key: 'talla', label: 'Talla', value: 'M' },
                    { kind: 'field', key: 'mascota', label: 'Tiene mascota', value: true },
                    { kind: 'note', text: 'Quiere factura a nombre de la empresa.' },
                    { kind: 'close', reason: 'Recibió el enlace de pago y se despidió.', skipped: 'not_replied' },
                ],
                t,
            ),
        ).toEqual([
            'Etiquetas: Mayorista, Reclamo',
            'Talla: M',
            'Tiene mascota: Sí',
            'Nota para el equipo: Quiere factura a nombre de la empresa.',
            'No cerraría el chat: la respuesta no salió o pasó el chat a tu equipo',
        ]);
        expect(organizeLines([{ kind: 'close', reason: 'Se despidió.' }], t)).toEqual(['Cerraría el chat: Se despidió.']);
        // Con cómo terminó, de la lista del negocio (0.88.0).
        expect(organizeLines([{ kind: 'close', reason: 'Se despidió.', result: 'Vendido' }, { kind: 'close', result: 'Muy caro' }], t)).toEqual(['Cerraría el chat como «Vendido»: Se despidió.', 'Cerraría el chat como «Muy caro»']);
        // Con algo pendiente con el cliente no se cierra (0.87.0).
        expect(organizeLines([{ kind: 'close', skipped: 'waiting_team' }, { kind: 'close', skipped: 'waiting_order' }], t)).toEqual([
            'No cerraría el chat: espera la respuesta de tu equipo a lo que le preguntó',
            'No cerraría el chat: quedó de avisarle algo de su pedido',
        ]);
        expect(
            organizeLines(
                [
                    { kind: 'stage', from: 'contacted', to: 'qualified', label: 'Calificado', reason: 'Dijo qué necesita y su presupuesto.' },
                    { kind: 'stage', from: 'qualified', to: 'proposal' },
                    { kind: 'stage', from: 'contacted', to: 'qualified', label: 'Calificado', skipped: 'moved' },
                    { kind: 'stage', from: 'contacted', to: 'qualified', label: 'Calificado', skipped: 'no_lead' },
                ],
                t,
            ),
        ).toEqual([
            'Pasaría el lead a «Calificado»: Dijo qué necesita y su presupuesto.',
            'Pasaría el lead a «proposal»',
            'No pasó el lead a «Calificado»: alguien ya lo había movido',
            'No pasó el lead a «Calificado»: la persona no está en el embudo',
        ]);
        expect(organizeLines(undefined, t)).toEqual([]);
    });

    it('«Ver cambios» lo dice en frases', () => {
        const t = i18n.t.bind(i18n);
        expect(organizeChangeText(t, { labels: { enabled: true, list: [{ name: 'Mayorista', when: 'por cajas' }] }, close: { enabled: false, when: null } })).toBe('Poner etiquetas: Mayorista (por cajas)\nCerrar el chat: Apagado');
        expect(organizeChangeText(t, null)).toBe('Nada');
        expect(organizeChangeText(t, { stage: { enabled: true } })).toBe('Mover la etapa del lead: Prendido');
    });
});

describe('ordenar el chat en el estudio', () => {
    it('prende las etiquetas con una fila lista y avisa si no hay campos para la IA', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [], can_manage: true, max: 50, types: [] });
        const changes = vi.fn<(s: AgentSettings) => void>();
        render(wrap(<Harness initial={base} onChange={changes} />));

        expect(screen.getByText(/Solo lo hace cuando responde solo/)).toBeInTheDocument();
        await user.click(screen.getByRole('switch', { name: 'Que ponga etiquetas' }));
        expect(screen.getByText('Escribe al menos una etiqueta que pueda poner la IA.')).toBeInTheDocument();
        await user.type(screen.getByLabelText('Etiqueta'), 'Mayorista');
        await user.type(screen.getByLabelText('Cuándo ponerla'), 'Compra por cajas');
        expect(changes.mock.lastCall?.[0].organize?.labels).toEqual({ enabled: true, list: [{ name: 'Mayorista', when: 'Compra por cajas' }] });

        expect(await screen.findByText(/Ningún campo está marcado para la IA/)).toBeInTheDocument();
        await user.click(screen.getByRole('switch', { name: 'Que cierre el chat cuando termine' }));
        expect(screen.getByText('Si el cliente vuelve a escribir, el chat se abre solo.')).toBeInTheDocument();

        await user.click(screen.getByRole('switch', { name: 'Que pase al lead a la etapa siguiente' }));
        expect(changes.mock.lastCall?.[0].organize?.stage).toEqual({ enabled: true });
        expect(screen.getByRole('link', { name: 'Ir a Leads' })).toHaveAttribute('href', expect.stringMatching(/\/leads$/));
    });

    it('muestra los campos que la IA puede llenar y avisa si solo sugiere', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [
                { id: 'cf_1', key: 'talla', label: 'Talla', type: 'text', options: null, sensitive: false, ai_fill: true, ai_hint: null },
                { id: 'cf_2', key: 'alergias', label: 'Alergias', type: 'text', options: null, sensitive: true, ai_fill: false, ai_hint: null },
            ],
            can_manage: true,
            max: 50,
            types: [],
        });
        render(wrap(<Harness initial={{ ...base, default_mode: 'assist' }} onChange={() => undefined} />));
        expect(await screen.findByText('Talla')).toBeInTheDocument();
        expect(screen.queryByText('Alergias')).toBeNull();
        expect(screen.getByText(/Ahora el agente solo sugiere respuestas/)).toBeInTheDocument();
    });

    it('«Pruébalo» dice lo que habría ordenado', () => {
        render(wrap(<SandboxOrganizeNotes ops={[{ kind: 'label', label: 'Mayorista' }, { kind: 'close', reason: 'Se despidió.' }]} />));
        expect(screen.getByText('Así habría ordenado el chat (en la prueba no se aplica)')).toBeInTheDocument();
        expect(screen.getByText('Etiquetas: Mayorista')).toBeInTheDocument();
        expect(screen.getByText('Cerraría el chat: Se despidió.')).toBeInTheDocument();
    });
});
