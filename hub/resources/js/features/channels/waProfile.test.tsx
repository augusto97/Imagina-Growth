import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ChannelAccount } from './api';
import WhatsAppProfileDialog from './dialogs/WhatsAppProfileDialog';
import { bodyFrom, cleanPrompts, formFrom, formProblems, hoursText, photoProblem, type WaProfileData, withHours } from './waProfile';

/* Perfil de WhatsApp Business y preguntas sugeridas (0.32.0, revisión de módulos C11). */

const limits = { about: 139, address: 256, description: 512, email: 128, websites: 2, website: 256, prompts: 4, prompt: 80, photo_bytes: 5 * 1024 * 1024, photo_min_side: 192 };

const data: WaProfileData = {
    profile: { about: 'Pinturas para tu casa', address: 'Cra. 23 #45-10', description: 'Vinilos y esmaltes.', email: '', websites: ['https://pinturas.test'], vertical: 'RETAIL', photo_url: null },
    prompts: ['¿Tienen domicilio?'],
    hours: { days: [1, 2, 3, 4, 5], start: '08:00', end: '18:00' },
    limits,
    verticals: ['OTHER', 'RETAIL'],
};

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const account = { id: 'cha_1', channel: 'whatsapp', provider: 'meta_cloud', display_name: 'Ventas', status: 'active' } as unknown as ChannelAccount;

const t = i18n.getFixedT('es-CO');

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('La lógica del perfil', () => {
    it('el formulario siempre tiene 2 webs y 4 preguntas; lo que se manda va sin vacías ni repetidas', () => {
        const form = formFrom(data);
        expect(form.websites).toEqual(['https://pinturas.test', '']);
        expect(form.prompts).toEqual(['¿Tienen domicilio?', '', '', '']);
        const body = bodyFrom({ ...form, prompts: ['  ¿Precio?  ', '¿precio?', '', '¿Domicilio  a  Pereira?'], websites: ['https://a.test', 'https://a.test'] }, limits);
        expect(body.prompts).toEqual(['¿Precio?', '¿Domicilio a Pereira?']);
        expect(body.websites).toEqual(['https://a.test']);
        expect(cleanPrompts(['1', '2', '3', '4', '5'])).toEqual(['1', '2', '3', '4']);
        // Una categoría que no ofrecemos queda como «sin cambiar».
        expect(formFrom({ ...data, profile: { ...data.profile, vertical: 'ONLINE_GAMBLING' } }).vertical).toBe('');
    });

    it('dice lo que WhatsApp no aceptaría antes de guardar', () => {
        const form = { ...formFrom(data), about: ' ', email: 'no-es-correo', websites: ['pinturas.test', ''], prompts: ['x'.repeat(81), '', '', ''] };
        expect(formProblems(form, limits)).toEqual({ about: 'required', email: 'email', 'websites.0': 'url', 'prompts.0': 'tooLong' });
        expect(formProblems(formFrom(data), limits)).toEqual({});
        expect(formProblems({ ...formFrom(data), about: 'a'.repeat(140) }, limits)).toEqual({ about: 'tooLong' });
    });

    it('el horario del negocio en palabras y al final de la descripción, sin repetirlo', () => {
        expect(hoursText(data.hours, t)).toBe('Horario: lunes a viernes de 8:00 a 18:00');
        expect(hoursText({ days: [1, 3, 5], start: '09:30', end: '13:00' }, t)).toBe('Horario: lunes, miércoles y viernes de 9:30 a 13:00');
        expect(hoursText({ days: [6, 7], start: '10:00', end: '14:00' }, t)).toBe('Horario: sábado y domingo de 10:00 a 14:00');
        expect(hoursText({ days: [1, 2, 3, 4, 5, 6, 7], start: '07:00', end: '22:00' }, t)).toBe('Horario: todos los días de 7:00 a 22:00');
        // Un horario por día (0.34.0, A11): cada franja con sus días.
        const perDay = { mon: '08:00-18:00', tue: '08:00-18:00', wed: '08:00-18:00', thu: '08:00-18:00', fri: '08:00-17:00', sat: '09:00-13:00', sun: null, closed_holidays: true };
        expect(hoursText(perDay, t)).toBe('Horario: lunes a jueves de 8:00 a 18:00; viernes de 8:00 a 17:00; sábado de 9:00 a 13:00');
        expect(hoursText({ ...perDay, mon: null, tue: null, wed: null, thu: null, fri: null, sat: null }, t)).toBeNull();
        expect(hoursText(null, t)).toBeNull();

        const line = 'Horario: lunes a viernes de 8:00 a 18:00';
        expect(withHours('Vinilos y esmaltes.', line, 512)).toBe(`Vinilos y esmaltes.\n${line}`);
        expect(withHours('Vinilos.\nHorario: sábados de 9 a 12', line, 512)).toBe(`Vinilos.\n${line}`);
        expect(withHours('', line, 512)).toBe(line);
        expect(withHours('x'.repeat(500), line, 512)).toBeNull();
    });

    it('la foto: JPG o PNG y hasta 5 MB', () => {
        expect(photoProblem({ type: 'image/png', size: 1000 }, limits)).toBeNull();
        expect(photoProblem({ type: 'image/gif', size: 1000 }, limits)).toBe('type');
        expect(photoProblem({ type: 'image/jpeg', size: 6 * 1024 * 1024 }, limits)).toBe('size');
    });
});

describe('El diálogo', () => {
    const renderDialog = () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        return render(
            <QueryClientProvider client={client}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <WhatsAppProfileDialog account={account} onClose={() => undefined} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
    };

    it('lee el perfil, agrega el horario, escribe las preguntas y guarda en WhatsApp', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data });
        const put = vi.spyOn(api, 'put').mockResolvedValue({ data });
        renderDialog();

        const about = await screen.findByLabelText('Frase corta (lo que aparece debajo del nombre)');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/whatsapp-profile', expect.anything());
        expect((about as HTMLInputElement).value).toBe('Pinturas para tu casa');
        expect(screen.getByText('21/139')).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Agregar el horario de tu negocio' }));
        expect(screen.getByLabelText<HTMLTextAreaElement>('Descripción del negocio').value).toBe('Vinilos y esmaltes.\nHorario: lunes a viernes de 8:00 a 18:00');

        fireEvent.change(screen.getByLabelText('Pregunta 2'), { target: { value: '¿Cuánto cuesta el galón?' } });
        expect(screen.getByLabelText('Así las ve tu cliente').textContent).toContain('¿Cuánto cuesta el galón?');

        fireEvent.click(screen.getByRole('button', { name: 'Guardar en WhatsApp' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/whatsapp-profile', {
            about: 'Pinturas para tu casa',
            address: 'Cra. 23 #45-10',
            description: 'Vinilos y esmaltes.\nHorario: lunes a viernes de 8:00 a 18:00',
            email: '',
            websites: ['https://pinturas.test'],
            vertical: 'RETAIL',
            prompts: ['¿Tienen domicilio?', '¿Cuánto cuesta el galón?'],
        });
    });

    it('no llama a WhatsApp con una frase vacía o una web sin https y dice por qué', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data });
        const put = vi.spyOn(api, 'put');
        renderDialog();
        fireEvent.change(await screen.findByLabelText('Frase corta (lo que aparece debajo del nombre)'), { target: { value: '' } });
        fireEvent.change(screen.getByLabelText('Sitio web 2'), { target: { value: 'tienda.test' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar en WhatsApp' }));
        expect(await screen.findByText('Escribe una frase corta sobre tu negocio.')).toBeTruthy();
        expect(screen.getByText('Escribe la dirección completa, con https://')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();
    });

    it('sin horario del negocio, dice dónde definirlo', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: { ...data, hours: null } });
        renderDialog();
        expect(await screen.findByText(/Define el horario en Configuración › Tu negocio/)).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Agregar el horario de tu negocio' }).disabled).toBe(true);
    });
});
