import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { describeNode } from './builder/describe';
import { type FlowSettings, SettingsPanel } from './builder/SettingsPanel';
import { triggerText } from './catalog';
import { asksFirst, asksWho, type EntryChoice, EntryDialog, EntryQuestions } from './EntryDialog';
import { triggerData } from './templateFit';
import type { AlreadyPage, AlreadyRow, FlowEntry, FlowOptions, Trigger, WatchOption } from './types';

/*
 * «Cuando algo no pasa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2): se elige qué no pasa y sus ajustes son una sola frase que se lee completa;
 * ahí mismo dice lo que la app ya hace con lo mismo. Antes de prenderla dice cuántos ya están así, y propone no tocarlos.
 */

const week = { mon: '08:00-18:00', tue: '08:00-18:00', wed: '08:00-18:00', thu: '08:00-18:00', fri: '08:00-18:00', sat: null, sun: null, closed_holidays: true };
const workspace = (patch: Partial<Workspace> = {}) =>
    ({
        id: 'ws_1',
        name: 'Negocio',
        locale: 'es-CO',
        currency: 'COP',
        country: 'CO',
        timezone: 'America/Bogota',
        settings: { business_hours: week },
        abilities: ['manageMarketing'],
        onboarding: { business: 'services' },
        ...patch,
    }) as unknown as Workspace;
const chat: WatchOption = {
    key: 'chat_unanswered', subject: 'chat', direction: 'after', units: ['minutes', 'hours', 'days'], min: 300, max: 2_592_000, default: { value: 30, unit: 'minutes' }, business_hours: true, data: [], like: null, available: true,
    choices: { channels: [{ value: 'cha_1', label: 'WhatsApp' }, { value: 'cha_2', label: 'Instagram' }], teams: [{ value: 'itm_1', label: 'Ventas' }] }, alongside: [], flows: [],
};
const visit: WatchOption = {
    key: 'appointment_unconfirmed', subject: 'appointment', direction: 'before', units: ['hours', 'days'], min: 3600, max: 1_209_600, default: { value: 24, unit: 'hours' }, business_hours: false, data: ['cita'], like: 'appointment.booked', available: true,
    choices: { services: [{ value: 'bks_1', label: 'Limpieza' }, { value: 'bks_2', label: 'Ortodoncia' }] },
};
const renews: WatchOption = { key: 'subscription_renews', subject: 'subscription', direction: 'before', units: ['days'], min: 86_400, max: 2_592_000, default: { value: 5, unit: 'days' }, business_hours: false, data: ['suscripcion'], like: null, available: true, choices: {} };
const parcel: WatchOption = { key: 'order_not_shipped', subject: 'order', direction: 'after', units: ['hours', 'days'], min: 3600, max: 2_592_000, default: { value: 2, unit: 'days' }, business_hours: true, data: ['pedido'], like: 'order.paid', available: true, choices: {} };
const options: FlowOptions = { nodes: [], events: ['order.paid'], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: [], watches: [chat, visit, renews, parcel] };
const watch = (patch: Record<string, unknown> = {}) => ({ type: 'watch', moment: 'chat_unanswered', for: { value: 30, unit: 'minutes' }, business_hours: true, settings: {}, ...patch }) as Trigger;

const inWorkspace = (children: React.ReactNode, ws = workspace()) => (
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace: ws, me: { user: { id: 'u' }, workspaces: [ws] } } as never}>{children}</WorkspaceContext.Provider>
        </MemoryRouter>
    </QueryClientProvider>
);

function Settings({ trigger, from = options, errors = {}, problems = [], ws, readOnly = false }: { trigger: Trigger; from?: FlowOptions; errors?: Record<string, string>; problems?: string[]; ws?: Workspace; readOnly?: boolean }) {
    const [value, setValue] = useState<FlowSettings>({ name: 'x', description: '', trigger, goal: null, reentry_policy: { mode: 'once' }, exclusions: [], holdout_pct: 0 });
    return inWorkspace(
        <>
            <SettingsPanel flowId="fl_1" value={value} options={from} readOnly={readOnly} errors={errors} problems={problems} webhookUrl={null} onChange={setValue} />
            <output>{JSON.stringify([value.trigger, value.reentry_policy])}</output>
        </>,
        ws,
    );
}
const saved = () => JSON.parse(document.querySelector('output')?.textContent ?? '') as [Record<string, unknown>, { mode: string }];
/** La frase como se lee: lo escrito y lo elegido en cada control. */
const sentence = () => {
    // Con un menú abierto, lo demás queda oculto para el lector de pantalla.
    const box = screen.getByRole('group', { name: 'Cuándo empieza, en una frase', hidden: true });
    const read = (node: Node): string => {
        if (node instanceof HTMLInputElement) return `${node.value} `;
        if (node instanceof HTMLSelectElement) return node.selectedOptions[0]?.textContent ?? '';
        return node.childNodes.length === 0 ? (node.textContent ?? '') : [...node.childNodes].map(read).join('');
    };
    return read(box);
};
const pick = (button: RegExp, option: string) => {
    fireEvent.keyDown(screen.getByRole('button', { name: button }), { key: 'Enter' });
    fireEvent.click(screen.getByRole('menuitemcheckbox', { name: option }));
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('elegir lo que no pasa', () => {
    it('va en la misma lista, cada cosa con su nombre, y vale cada vez; al volver a otro comienzo, una sola vez', () => {
        render(<Settings trigger={{ type: 'event', event: null, filters: [] }} />);
        const start = screen.getByLabelText('Cuándo empieza');
        const group = within(start).getByRole('group', { name: 'Cuando algo no pasa' });
        expect(within(group).getAllByRole('option').map((o) => o.textContent)).toEqual(['Nadie de tu equipo contesta un chat', 'Una cita sigue sin confirmar', 'Una suscripción está por renovarse', 'Un pedido pagado no ha salido']);
        fireEvent.change(start, { target: { value: 'watch:chat_unanswered' } });
        expect(saved()).toEqual([watch(), { mode: 'always' }]);
        fireEvent.change(screen.getByLabelText('Cuánto tiempo'), { target: { value: '45' } });
        fireEvent.change(screen.getByLabelText('Qué horas cuentan'), { target: { value: 'no' } });
        expect(saved()[0]).toEqual(watch({ for: { value: 45, unit: 'minutes' }, business_hours: false }));
        // De un momento a otro no se cambia lo que ya eligió sobre volver a entrar.
        fireEvent.change(screen.getByLabelText('¿Puede volver a entrar?'), { target: { value: 'every_days' } });
        fireEvent.change(start, { target: { value: 'watch:appointment_unconfirmed' } });
        expect(saved()).toEqual([watch({ moment: 'appointment_unconfirmed', for: { value: 24, unit: 'hours' }, business_hours: false }), { mode: 'every_days', days: 30 }]);
        fireEvent.change(start, { target: { value: 'manual' } });
        expect(saved()).toEqual([{ type: 'manual' }, { mode: 'once' }]);
    });

    it('la frase se lee completa y se cambia ahí mismo', () => {
        render(<Settings trigger={watch()} />);
        expect(sentence()).toBe('Cuando nadie de tu equipo le responde a un cliente en 30 minutos, contando solo tu horario, en todos los canales, en los chats de todo tu equipo.');
        pick(/^En qué canales/, 'WhatsApp');
        // El menú sigue abierto: se marcan varios de una vez.
        fireEvent.click(screen.getByRole('menuitemcheckbox', { name: 'Instagram' }));
        expect(saved()[0].settings).toEqual({ channels: ['cha_1', 'cha_2'] });
        expect(sentence()).toContain('en WhatsApp o Instagram,');
        fireEvent.click(screen.getByRole('menuitemcheckbox', { name: 'Todos los canales' }));
        expect(saved()[0].settings).toEqual({ channels: [] });
        expect(screen.getByRole('menuitemcheckbox', { name: 'Todos los canales' }).getAttribute('aria-checked')).toBe('true');
    });

    it('cada cosa con lo suyo: una cita se cuenta hacia atrás, con sus servicios y sin preguntar por el horario', () => {
        render(<Settings trigger={watch({ moment: 'appointment_unconfirmed', for: { value: 24, unit: 'hours' }, business_hours: false })} />);
        expect(sentence()).toBe('Cuando una cita de cualquier servicio sigue sin confirmar a 24 horas de empezar.');
        expect(screen.queryByLabelText('Qué horas cuentan')).toBeNull();
        // Sin minutos: nadie avisa una cita con tres minutos.
        expect(within(screen.getByLabelText('Minutos, horas o días')).getAllByRole('option').map((o) => o.textContent)).toEqual(['horas', 'días']);
        pick(/^De qué servicios/, 'Ortodoncia');
        expect(sentence()).toBe('Cuando una cita de Ortodoncia sigue sin confirmar a 24 horas de empezar.');
    });

    it('sin nada que elegir no lo pregunta: un solo canal y ningún equipo', () => {
        const alone = { ...chat, choices: { channels: [{ value: 'cha_1', label: 'WhatsApp' }], teams: [] } };
        render(<Settings trigger={watch()} from={{ ...options, watches: [alone] }} />);
        expect(sentence()).toBe('Cuando nadie de tu equipo le responde a un cliente en 30 minutos, contando solo tu horario.');
    });

    it('la cantidad se puede borrar para escribir otra, y fuera del tope lo dice', () => {
        render(<Settings trigger={watch()} />);
        const amount = screen.getByLabelText<HTMLInputElement>('Cuánto tiempo');
        fireEvent.change(amount, { target: { value: '' } });
        expect(amount.value).toBe('');
        expect(saved()[0].for).toEqual({ value: 30, unit: 'minutes' });
        fireEvent.change(amount, { target: { value: '2' } });
        expect(screen.getByText('Pon un tiempo entre 5 minutos y 30 días.')).toBeTruthy();
        expect(amount.getAttribute('aria-invalid')).toBe('true');
        fireEvent.change(amount, { target: { value: '20' } });
        expect(screen.queryByText('Pon un tiempo entre 5 minutos y 30 días.')).toBeNull();
    });

    it('dice qué horario cuenta, dónde cambiarlo y qué pasa si no lo ha puesto o si lo cuenta en días', () => {
        const { unmount } = render(<Settings trigger={watch()} />);
        expect(screen.getByText(/Tu horario: lunes a viernes de 8:00 a 18:00. Festivos, cerrado./)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Cambiarlo' }).getAttribute('href')).toBe('/w/ws_1/ajustes#horario');
        fireEvent.change(screen.getByLabelText('Minutos, horas o días'), { target: { value: 'days' } });
        expect(sentence()).not.toContain('contando');
        expect(screen.getByText(/Los días se cuentan completos/)).toBeTruthy();
        unmount();
        render(<Settings trigger={watch()} ws={workspace({ settings: {} })} />);
        expect(screen.getByText(/Todavía no has puesto tu horario de atención. Contamos este: lunes a viernes de 8:00 a 18:00. Festivos, cerrado./)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ponerlo' })).toBeTruthy();
        cleanup();
        // Guardado sin ningún día abierto: el servidor cuenta todas las horas (`WatchClockTest`).
        render(<Settings trigger={watch()} ws={workspace({ settings: { business_hours: { mon: null, tue: null, wed: null, thu: null, fri: null, sat: null, sun: null } } })} />);
        expect(screen.getByText(/Tu horario no tiene ningún día abierto: cuentan todas las horas./)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Cambiarlo' })).toBeTruthy();
    });

    it('lo que el negocio no puede usar no se ofrece; si ya estaba elegido, sigue y lo dice', () => {
        const without = { ...options, watches: [chat, { ...visit, available: false }] };
        const { unmount } = render(<Settings trigger={watch()} from={without} errors={{ 'trigger.for': 'Pon otro tiempo.' }} />);
        expect(within(screen.getByRole('group', { name: 'Cuando algo no pasa' })).getAllByRole('option')).toHaveLength(1);
        expect(screen.getByText('Pon otro tiempo.')).toBeTruthy();
        unmount();
        render(<Settings trigger={watch({ moment: 'appointment_unconfirmed', for: { value: 24, unit: 'hours' } })} from={without} />);
        expect(screen.getByRole<HTMLOptionElement>('option', { name: 'Una cita sigue sin confirmar (hoy no lo usas)' }).selected).toBe(true);
        expect(screen.getByText(/Tu negocio todavía no usa esto/)).toBeTruthy();
    });

    it('un negocio que no puede usar ninguno no ve el grupo', () => {
        render(<Settings trigger={{ type: 'manual' }} from={{ ...options, watches: [{ ...chat, available: false }] }} />);
        expect(screen.queryByRole('group', { name: 'Cuando algo no pasa' })).toBeNull();
    });

    it('un equipo que ya no existe se dice en la frase y se quita desde ahí', () => {
        render(<Settings trigger={watch({ settings: { teams: ['itm_9'] } })} problems={['El equipo que elegiste ya no existe.']} />);
        expect(sentence()).toContain('en los chats de algo que ya no existe');
        expect(screen.getByText('El equipo que elegiste ya no existe.')).toBeTruthy();
        pick(/^De qué equipos/, 'Ya no existe: quítalo');
        expect(saved()[0].settings).toEqual({ teams: [] });
    });

    it('nada repetido: dice lo que la app ya hace con lo mismo y las otras que se ocupan de eso, sin contarse a sí misma', () => {
        const busy = {
            ...chat,
            alongside: [{ text: '«Tiempo máximo para responder» está encendido.', action: 'Cambiarlo', path: 'bandeja?tab=ajustes#atencion' }, { text: 'Otra cosa que ya pasa.', action: null, path: null }],
            flows: [{ id: 'fl_1', name: 'Esta misma' }, { id: 'fl_2', name: 'Chats olvidados' }],
        };
        render(<Settings trigger={watch({ business_hours: false })} from={{ ...options, watches: [busy] }} />);
        const note = screen.getByText('Ten en cuenta').closest<HTMLElement>('[role="status"]');
        if (!note) throw new Error('falta el aviso');
        expect(within(note).getAllByRole('listitem').map((l) => l.textContent.trim())).toEqual([
            '«Tiempo máximo para responder» está encendido. Cambiarlo',
            'Otra cosa que ya pasa.',
            '«Chats olvidados» ya está activa y se ocupa de lo mismo. Verla',
        ]);
        expect(within(note).getByRole('link', { name: 'Cambiarlo' }).getAttribute('href')).toBe('/w/ws_1/bandeja?tab=ajustes#atencion');
        expect(within(note).getByRole('link', { name: 'Verla' }).getAttribute('href')).toBe('/w/ws_1/flujos/fl_2');
    });

    it('una copia de otro negocio que quedó mirando todo lo dice hasta que se elija o se deje así', () => {
        render(<Settings trigger={watch({ settings: { channels: [], teams: [] }, dropped: ['channels', 'teams'] })} />);
        expect(screen.getByText(/era de otro negocio: los canales y los equipos/)).toBeTruthy();
        pick(/^En qué canales/, 'Instagram');
        expect(saved()[0]).toMatchObject({ settings: { channels: ['cha_2'], teams: [] }, dropped: ['teams'] });
        fireEvent.click(screen.getByText('Dejarla así'));
        expect(saved()[0]).not.toHaveProperty('dropped');
        expect(screen.queryByText('Esta copia mira todo')).toBeNull();
    });

    it('en México, avisar una renovación con menos de cinco días se advierte', () => {
        const soon = watch({ moment: 'subscription_renews', for: { value: 3, unit: 'days' }, business_hours: false });
        const { unmount } = render(<Settings trigger={soon} />);
        expect(screen.queryByText('En México son mínimo 5 días')).toBeNull();
        unmount();
        render(<Settings trigger={soon} ws={workspace({ country: 'MX' })} />);
        expect(screen.getByText('En México son mínimo 5 días')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Cuánto tiempo'), { target: { value: '5' } });
        expect(screen.queryByText('En México son mínimo 5 días')).toBeNull();
    });

    it('quien solo puede mirar lee la frase completa, sin controles', () => {
        render(<Settings trigger={watch({ settings: { channels: ['cha_2'], teams: [] } })} readOnly />);
        const box = screen.getByRole('group', { name: 'Cuándo empieza, en una frase' });
        expect(box.textContent).toBe('Cuando nadie de tu equipo le responde a un cliente en 30 minutos, contando solo tu horario, en Instagram, en los chats de todo tu equipo.');
        expect(within(box).queryAllByRole('button')).toHaveLength(0);
        expect(within(box).queryAllByRole('combobox')).toHaveLength(0);
    });

    it('en la lista y en el recorrido se lee la misma frase, y sabe qué datos trae', () => {
        const some = watch({ settings: { channels: ['cha_1'], teams: ['itm_1'] } });
        expect(triggerText(i18n.t, some, options)).toBe('Cuando nadie de tu equipo le responde a un cliente en 30 minutos, contando solo tu horario, en WhatsApp, en los chats de Ventas');
        expect(triggerText(i18n.t, watch({ moment: 'appointment_unconfirmed', for: { value: 1, unit: 'days' }, business_hours: false, settings: { services: ['bks_1'] } }), options)).toBe('Cuando una cita de Limpieza sigue sin confirmar a 1 día de empezar');
        expect(triggerText(i18n.t, watch({ moment: 'order_not_shipped', for: { value: 2, unit: 'days' }, settings: { cod: true } }), options)).toBe('Cuando un pedido pagado lleva 2 días sin salir, también los de contraentrega');
        expect(triggerText(i18n.t, watch({ moment: null }))).toBe('Elige cuándo empieza');
        // En el lienzo, lo principal arriba y lo demás en el renglón de apoyo.
        const node = describeNode(i18n.t, { id: 'trigger', type: 'trigger', config: {} }, { options, trigger: some, goal: null });
        expect(node.summary).toBe('Cuando nadie de tu equipo le responde a un cliente en 30 minutos');
        expect(node.details.slice(0, 3)).toEqual(['contando solo tu horario', 'en WhatsApp', 'en los chats de Ventas']);
        expect(triggerData(watch({ moment: 'appointment_unconfirmed' }), options)).toEqual(['cita']);
        expect(triggerData(watch(), options)).toEqual([]);
    });
});

describe('antes de prenderla', () => {
    const entry: FlowEntry = { waiting: null, threshold: null, watch: { already: 43 } };
    const row = (n: number, patch: Partial<AlreadyRow> = {}): AlreadyRow => ({ id: `cv_${n}`, contact: { id: `ct_${n}`, name: `Cliente ${n}` }, since: new Date(Date.now() - 3 * 3_600_000).toISOString(), what: 'WhatsApp', amount: null, currency: null, path: `bandeja/cv_${n}`, ...patch });
    let pages: AlreadyPage[] = [];
    const open = (onConfirm: (choice: EntryChoice) => void = () => undefined, from = entry, onClose: () => void = () => undefined) => {
        vi.spyOn(api, 'get').mockImplementation(((path: string) => {
            const page = pages[Number(new URL(path, 'https://x.test').searchParams.get('page')) - 1];
            return page ? Promise.resolve(page) : Promise.reject(new Error(`sin respuesta para ${path}`));
        }) as typeof api.get);
        render(inWorkspace(<EntryDialog flowId="fl_1" entry={from} title="Antes de activar" confirmLabel="Activar" loading={false} onConfirm={onConfirm} onClose={onClose} />));
        return screen.getByRole('dialog');
    };

    it('dice cuántos ya están así y propone no tocarlos', () => {
        const confirm = vi.fn();
        const dialog = open(confirm);
        expect(dialog.textContent).toContain('43 ya están así');
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /Solo los que cumplan desde ahora/ }).checked).toBe(true);
        fireEvent.click(within(dialog).getByRole('button', { name: 'Activar' }));
        expect(confirm).toHaveBeenLastCalledWith({ only_new: true });
        fireEvent.click(within(dialog).getByRole('radio', { name: /También estos 43/ }));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Activar' }));
        expect(confirm).toHaveBeenLastCalledWith({ only_new: false });
    });

    it('se ven uno por uno, desde cuándo, y cada uno se abre aparte sin perder este paso', async () => {
        const meta = { total: 43, page: 1, last_page: 2, moment: 'chat_unanswered', direction: 'after' as const };
        pages = [{ data: [row(1), row(2, { contact: null, path: null }), row(3, { what: 'Pedido 1052', amount: '89000.00', currency: 'COP' })], meta }, { data: [row(26)], meta: { ...meta, page: 2 } }];
        const dialog = open();
        // No se piden hasta que se abren.
        expect(api.get).not.toHaveBeenCalled();
        const fold = within(dialog).getByText('Ver quiénes son').closest('details') as HTMLDetailsElement;
        fold.open = true;
        fireEvent(fold, new Event('toggle'));
        const link = await within(dialog).findByRole('link', { name: 'Cliente 1' });
        expect(link.getAttribute('href')).toBe('/w/ws_1/bandeja/cv_1');
        expect(link.getAttribute('target')).toBe('_blank');
        expect(within(dialog).getAllByText('hace 3 horas')).toHaveLength(3);
        // Alguien que esta persona no puede ver se cuenta, sin nombre ni enlace.
        expect(within(dialog).getByText('Alguien que no puedes ver').closest('a')).toBeNull();
        expect(within(dialog).getByText(/Pedido 1052 · \$\s?89.000/)).toBeTruthy();
        expect(within(dialog).getByRole('link', { name: 'Abrir los que esperan respuesta en la bandeja' }).getAttribute('href')).toBe('/w/ws_1/bandeja?vista=por-atender');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Siguiente' }));
        expect(await within(dialog).findByRole('link', { name: 'Cliente 26' })).toBeTruthy();
        expect(within(dialog).getByText('Página 2 de 2')).toBeTruthy();
    });

    it('una copia de otro negocio lo dice antes de prenderla y lleva a elegir', () => {
        const close = vi.fn();
        const confirm = vi.fn();
        const dialog = open(confirm, { waiting: null, threshold: null, watch: { already: 0, dropped: ['channels'] } }, close);
        expect(dialog.textContent).toContain('Venía de otro negocio y quedó mirando todo: los canales.');
        expect(within(dialog).queryByRole('radio')).toBeNull();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Activar' }));
        expect(confirm).toHaveBeenLastCalledWith({});
        const choose = within(dialog).getByRole('link', { name: 'Elegir' });
        expect(choose.getAttribute('href')).toBe('/w/ws_1/flujos/fl_1?paso=trigger');
        fireEvent.click(choose);
        expect(close).toHaveBeenCalled();
    });

    it('si Meta todavía revisa sus mensajes, no ofrece incluirlos: dice que se activa sola y qué hacer si los quiere', () => {
        const nothing = () => undefined;
        render(inWorkspace(<EntryQuestions flowId="fl_1" entry={entry} finish={false} onlyNew alone onFinish={nothing} onOnlyNew={nothing} onLeave={nothing} />));
        expect(screen.getByText('43 ya están así')).toBeTruthy();
        expect(screen.getByText(/Cuando los apruebe se activa sola/)).toBeTruthy();
        expect(screen.queryByRole('radio')).toBeNull();
    });

    it('sin nadie así no pregunta', () => {
        expect(asksWho(entry)).toBe(true);
        expect(asksFirst({ waiting: null, threshold: null })).toBe(false);
        expect(asksFirst({ waiting: null, threshold: null, watch: null })).toBe(false);
        expect(asksFirst({ waiting: null, threshold: null, watch: { already: 0, dropped: ['teams'] } })).toBe(true);
        expect(asksFirst({ waiting: { people: 2, since: null }, threshold: null })).toBe(true);
    });
});
