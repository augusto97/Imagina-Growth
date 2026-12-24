import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { type FlowSettings, SettingsPanel } from './builder/SettingsPanel';
import { triggerText } from './catalog';
import { asksWho, type EntryChoice, EntryDialog } from './EntryDialog';
import { triggerData } from './templateFit';
import type { FlowEntry, FlowOptions, Trigger, WatchOption } from './types';

/*
 * «Cuando algo no pasa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2): se elige qué no pasa, cuánto tiempo y si cuenta el horario; antes de
 * prenderla dice cuántos ya están así, y propone no tocarlos.
 */

const workspace = { id: 'ws_1', name: 'Negocio', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['manageMarketing'], onboarding: { business: 'services' } } as unknown as Workspace;
const chat: WatchOption = { key: 'chat_unanswered', subject: 'chat', direction: 'after', units: ['minutes', 'hours', 'days'], min: 300, max: 2_592_000, default: { value: 30, unit: 'minutes' }, business_hours: true, data: [], like: null, available: true };
const visit: WatchOption = { key: 'appointment_unconfirmed', subject: 'appointment', direction: 'before', units: ['hours', 'days'], min: 3600, max: 1_209_600, default: { value: 24, unit: 'hours' }, business_hours: false, data: ['cita'], like: 'appointment.booked', available: true };
const options: FlowOptions = { nodes: [], events: ['order.paid'], templates: [], segments: [], flows: [], date_attributes: [], threshold_metrics: [], watches: [chat, visit] };
const watch = (patch: Record<string, unknown> = {}) => ({ type: 'watch', moment: 'chat_unanswered', for: { value: 30, unit: 'minutes' }, business_hours: true, settings: {}, ...patch }) as Trigger;

const inWorkspace = (children: React.ReactNode) => <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'u' }, workspaces: [workspace] } } as never}>{children}</WorkspaceContext.Provider>;

function Settings({ trigger, from = options, errors = {} }: { trigger: Trigger; from?: FlowOptions; errors?: Record<string, string> }) {
    const [value, setValue] = useState<FlowSettings>({ name: 'x', description: '', trigger, goal: null, reentry_policy: { mode: 'once' }, exclusions: [], holdout_pct: 0 });
    return inWorkspace(
        <>
            <SettingsPanel flowId="fl_1" value={value} options={from} readOnly={false} errors={errors} webhookUrl={null} onChange={setValue} />
            <output>{JSON.stringify([value.trigger, value.reentry_policy])}</output>
        </>,
    );
}
const saved = () => JSON.parse(screen.getByRole('status').textContent) as [Record<string, unknown>, { mode: string }];

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(cleanup);

describe('elegir lo que no pasa', () => {
    it('viene con su tiempo de siempre y vale cada vez; al volver a otro comienzo, una sola vez', () => {
        render(<Settings trigger={{ type: 'event', event: null, filters: [] }} />);
        const start = screen.getByLabelText('Cuándo empieza');
        fireEvent.change(start, { target: { value: 'watch' } });
        expect(saved()).toEqual([watch(), { mode: 'always' }]);
        fireEvent.change(screen.getByLabelText('Cuánto tiempo lleva'), { target: { value: '45' } });
        fireEvent.click(screen.getByRole('checkbox', { name: /Contar solo en tu horario/ }));
        expect(saved()[0]).toEqual(watch({ for: { value: 45, unit: 'minutes' }, business_hours: false }));
        fireEvent.change(start, { target: { value: 'manual' } });
        expect(saved()).toEqual([{ type: 'manual' }, { mode: 'once' }]);
    });

    it('cada cosa con lo suyo: una cita se cuenta hacia atrás y no pregunta por el horario', () => {
        render(<Settings trigger={watch()} />);
        fireEvent.change(screen.getByLabelText('Qué es lo que no pasa'), { target: { value: 'appointment_unconfirmed' } });
        expect(saved()[0]).toEqual({ type: 'watch', moment: 'appointment_unconfirmed', for: { value: 24, unit: 'hours' }, business_hours: false, settings: {} });
        expect(screen.getByLabelText('Cuánto falta')).toBeTruthy();
        expect(screen.queryByRole('checkbox', { name: /Contar solo en tu horario/ })).toBeNull();
        // Sin minutos: nadie avisa una cita con tres minutos.
        expect(within(screen.getByLabelText('Unidad')).queryByRole('option', { name: 'Minutos' })).toBeNull();
    });

    it('lo que el negocio no puede usar no se ofrece, y los errores salen en su campo', () => {
        render(<Settings trigger={watch()} from={{ ...options, watches: [chat, { ...visit, available: false }] }} errors={{ 'trigger.for': 'Pon un tiempo entre 5 minutos y 30 días.' }} />);
        expect(within(screen.getByLabelText('Qué es lo que no pasa')).getAllByRole('option').map((o) => o.textContent)).toEqual(['Nadie de tu equipo contesta un chat']);
        expect(screen.getByText('Pon un tiempo entre 5 minutos y 30 días.')).toBeTruthy();
    });

    it('se lee en una frase y sabe qué datos trae', () => {
        expect(triggerText(i18n.t, watch())).toBe('Nadie de tu equipo contesta un chat en 30 minutos');
        expect(triggerText(i18n.t, watch({ moment: 'appointment_unconfirmed', for: { value: 1, unit: 'days' } }))).toBe('Una cita sigue sin confirmar a 1 día de empezar');
        expect(triggerText(i18n.t, watch({ moment: null }))).toBe('Elige cuándo empieza');
        expect(triggerData(watch({ moment: 'appointment_unconfirmed' }), options)).toEqual(['cita']);
        expect(triggerData(watch(), options)).toEqual([]);
    });
});

describe('antes de prenderla', () => {
    const entry: FlowEntry = { waiting: null, threshold: null, watch: { already: 43 } };
    const open = (onConfirm: (choice: EntryChoice) => void) => {
        render(inWorkspace(<EntryDialog entry={entry} title="Antes de activar" confirmLabel="Activar" loading={false} onConfirm={onConfirm} onClose={() => undefined} />));
        return screen.getByRole('dialog');
    };

    it('dice cuántos ya están así y propone no tocarlos', () => {
        const confirm = vi.fn();
        const dialog = open(confirm);
        expect(dialog.textContent).toContain('43 ya están así hoy');
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /Solo lo que cumpla su tiempo desde ahora/ }).checked).toBe(true);
        fireEvent.click(within(dialog).getByRole('button', { name: 'Activar' }));
        expect(confirm).toHaveBeenLastCalledWith({ only_new: true });
        fireEvent.click(within(dialog).getByRole('radio', { name: /También los que ya están así/ }));
        fireEvent.click(within(dialog).getByRole('button', { name: 'Activar' }));
        expect(confirm).toHaveBeenLastCalledWith({ only_new: false });
    });

    it('sin nadie así no pregunta', () => {
        expect(asksWho(entry)).toBe(true);
        expect(asksWho({ waiting: null, threshold: null })).toBe(false);
        expect(asksWho({ waiting: null, threshold: null, watch: null })).toBe(false);
    });
});
