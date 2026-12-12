import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { WaTemplate } from './api';
import { asksCallPermission, buttonTypes, emptyForm, formErrors, formFromTemplate, newButton, usesCalling } from './templates';
import { WaTemplateEditor } from './WaTemplateEditor';

/* Plantillas de WhatsApp con el botón «Llamar por WhatsApp» y «Pedir permiso para llamar» (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2). */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageMarketing'], settings: {}, calls: { enabled: true } } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const template = (components: WaTemplate['components']): WaTemplate => ({
    id: 'wat_1', account_id: 'cha_1', name: 'llamanos', language: 'es', category: 'MARKETING', status: 'APPROVED', quality: null, rejected_reason: null, synced_at: null, components,
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica', () => {
    it('el botón de llamar solo se ofrece con las llamadas activas (o si la plantilla ya lo tenía)', () => {
        expect(buttonTypes(false)).not.toContain('VOICE_CALL');
        expect(buttonTypes(true)).toContain('VOICE_CALL');
        expect(buttonTypes(false, 'VOICE_CALL')).toContain('VOICE_CALL');
        expect(newButton('VOICE_CALL')).toMatchObject({ type: 'VOICE_CALL', ttl_days: 7 });
        expect(newButton()).not.toHaveProperty('ttl_days');
    });

    it('valida como el hub: un solo botón de llamar, texto corto y el permiso sin otros botones ni de autenticación', () => {
        const base = { ...emptyForm('cha_1'), name: 'llamanos', body: { text: '¿Hablamos?', examples: [] } };
        const voice = { ...newButton('VOICE_CALL'), text: 'Llamar por WhatsApp' };
        expect(formErrors({ ...base, buttons: [voice] }, true)).toEqual({});
        expect(formErrors({ ...base, buttons: [voice, voice] }, true)).toEqual({ buttons: 'channels.wa.errors.oneVoiceCall' });
        expect(formErrors({ ...base, buttons: [{ ...voice, text: 'a'.repeat(21) }] }, true)).toEqual({ 'buttons.0.text': 'channels.wa.errors.voiceCallLong' });
        expect(formErrors({ ...base, call_permission: true }, true)).toEqual({});
        expect(formErrors({ ...base, call_permission: true, buttons: [voice] }, true)).toEqual({ buttons: 'channels.wa.errors.permissionNoButtons' });
        expect(formErrors({ ...base, call_permission: true, category: 'AUTHENTICATION' }, true)).toEqual({ call_permission: 'channels.wa.errors.permissionCategory' });
        expect(usesCalling({ buttons: [voice] })).toBe(true);
        expect(usesCalling({ buttons: [], call_permission: true })).toBe(true);
        expect(usesCalling({ buttons: [] })).toBe(false);
    });

    it('lee de Meta el botón (en minúsculas o mayúsculas, con sus días) y el permiso', () => {
        const voice = formFromTemplate(template([{ type: 'BODY', text: '¿Hablamos?' }, { type: 'BUTTONS', buttons: [{ type: 'voice_call', text: 'Llamar', ttl_minutes: 20160 }] }]), 'https://go.test');
        expect(voice.buttons[0]).toMatchObject({ type: 'VOICE_CALL', text: 'Llamar', ttl_days: 14 });
        expect(voice.call_permission).toBe(false);
        const asks = template([{ type: 'BODY', text: '¿Te podemos llamar?' }, { type: 'CALL_PERMISSION_REQUEST' }]);
        expect(formFromTemplate(asks, 'https://go.test').call_permission).toBe(true);
        expect(asksCallPermission(asks)).toBe(true);
        expect(asksCallPermission(template([{ type: 'BODY', text: 'Hola' }, { type: 'call_permission_request' }]))).toBe(true);
        expect(asksCallPermission(template([{ type: 'BODY', text: 'Hola' }]))).toBe(false);
    });
});

describe('el editor', () => {
    const renderEditor = (calls: boolean, tpl: WaTemplate | null = null) => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
        return render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <WaTemplateEditor open account="cha_1" template={tpl} linksBase="https://go.test" calls={calls} onClose={() => undefined} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
    };

    it('con las llamadas activas: agrega «Llamar por WhatsApp» con sus días y lo manda a Meta', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: template([]) });
        renderEditor(true);

        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'llamanos' } });
        fireEvent.change(screen.getByLabelText('Mensaje'), { target: { value: '¿Hablamos por WhatsApp?' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar botón' }));
        fireEvent.change(screen.getByRole('combobox', { name: 'Botones' }), { target: { value: 'VOICE_CALL' } });
        expect(screen.getByRole<HTMLInputElement>('textbox', { name: 'Texto del botón' }).value).toBe('Llamar por WhatsApp');
        fireEvent.change(screen.getByRole('combobox', { name: 'El botón sirve durante' }), { target: { value: '14' } });
        // En la vista previa se ve el botón.
        expect(within(screen.getByLabelText('Vista previa')).getByText('Llamar por WhatsApp')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Enviar a revisión' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/wa-templates', expect.objectContaining({ name: 'llamanos', buttons: [expect.objectContaining({ type: 'VOICE_CALL', text: 'Llamar por WhatsApp', ttl_days: 14 })] }));
    });

    it('«Pedir permiso para llamar» quita los otros botones y Meta pone el suyo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: template([]) });
        renderEditor(true);

        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'te_llamamos' } });
        fireEvent.change(screen.getByLabelText('Mensaje'), { target: { value: '¿Te podemos llamar para ayudarte?' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar botón' }));
        fireEvent.click(screen.getByRole('checkbox', { name: 'Pedir permiso para llamar' }));
        expect(screen.queryByRole('button', { name: 'Agregar botón' })).toBeNull();
        expect(screen.queryByRole('combobox', { name: 'Botones' })).toBeNull();
        expect(screen.getByText('Con el permiso para llamar, Meta pone su botón: no se agregan otros.')).toBeInTheDocument();
        expect(within(screen.getByLabelText('Vista previa')).getByText('Aceptar llamadas')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Enviar a revisión' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/wa-templates', expect.objectContaining({ call_permission: true, buttons: [] }));
    });

    it('sin las llamadas activas no ofrece nada de llamadas', () => {
        renderEditor(false);
        fireEvent.click(screen.getByRole('button', { name: 'Agregar botón' }));
        const options = within(screen.getByRole('combobox', { name: 'Botones' })).getAllByRole('option').map((o) => o.textContent);
        expect(options).not.toContain('Llamar por WhatsApp');
        expect(screen.queryByRole('checkbox', { name: 'Pedir permiso para llamar' })).toBeNull();
    });

    it('al editar una que ya pide permiso, lo conserva', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data: template([]) });
        renderEditor(true, template([{ type: 'BODY', text: '¿Te podemos llamar?' }, { type: 'call_permission_request' }]));

        expect(screen.getByRole<HTMLInputElement>('checkbox', { name: 'Pedir permiso para llamar' }).checked).toBe(true);
        fireEvent.click(screen.getByRole('button', { name: 'Enviar a revisión' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/wa-templates/wat_1', expect.objectContaining({ call_permission: true }));
    });
});
