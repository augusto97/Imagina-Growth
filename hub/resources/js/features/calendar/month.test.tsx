import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { CampaignSummary } from '@/features/campaigns/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { KIND_STYLE, momentKind } from './kinds';
import { agenda, calendarView, campaignDay, clampMonth, localDay, monthBounds, monthEvents, monthGrid, shiftMonth, spanStart, weekdayNames } from './month';
import { MonthView } from './MonthView';
import type { CalendarMoment } from './types';

/*
 * El calendario por mes (0.34.0, revisión de módulos M13): la cuadrícula de lunes a domingo, las fechas comerciales, el día
 * ideal para enviar y las campañas del negocio en su día local. Fechas fijas: nada depende de la hora en que corre.
 */

const TZ = 'America/Bogota';

function moment(over: Partial<CalendarMoment> = {}): CalendarMoment {
    return {
        key: 'navidad',
        year: 2026,
        name: 'Navidad',
        date: '2026-12-24',
        ends: '2026-12-25',
        send_on: '2026-12-18',
        notice_from: '2026-11-24',
        days_left: 13,
        ideas: [],
        overridden: false,
        campaign: {
            for: 'store',
            channel: 'whatsapp',
            template_key: 'wa_gal_promotion',
            template_name: 'Promoción',
            subject: null,
            segment_key: null,
            segment_name: null,
        },
        campaign_id: null,
        ...over,
    };
}

function campaign(over: Partial<CampaignSummary> = {}): CampaignSummary {
    return {
        id: 'cmp_1',
        name: 'Prima de diciembre',
        channel: 'whatsapp',
        status: 'scheduled',
        send_mode: 'scheduled',
        send_at: '2026-12-15T14:00:00Z',
        started_at: null,
        finished_at: null,
        holdout_pct: 0,
        is_ab: false,
        winner_variant: null,
        recipients_estimate: null,
        cost_estimate_usd: null,
        created_at: null,
        updated_at: null,
        ...over,
    };
}

afterEach(cleanup);

describe('la cuadrícula del mes', () => {
    it('va de lunes a domingo y completa la semana con los meses vecinos', () => {
        const weeks = monthGrid('2026-12');
        // El 1 de diciembre de 2026 es martes: la primera semana empieza el lunes 30 de noviembre.
        expect(weeks[0]?.[0]).toEqual({ date: '2026-11-30', day: 30, outside: true });
        expect(weeks[0]?.[1]).toEqual({ date: '2026-12-01', day: 1, outside: false });
        expect(weeks.at(-1)?.at(-1)).toEqual({ date: '2027-01-03', day: 3, outside: true });
        expect(weeks).toHaveLength(5);
        expect(weeks.every((w) => w.length === 7)).toBe(true);
    });

    it('un mes que empieza en lunes no agrega días del anterior; febrero de 2027 tiene 4 semanas', () => {
        expect(monthGrid('2027-02')[0]?.[0]).toEqual({ date: '2027-02-01', day: 1, outside: false });
        expect(monthGrid('2027-02')).toHaveLength(4);
        expect(monthGrid('2026-03')).toHaveLength(6);
    });

    it('se mueve de mes cruzando el año', () => {
        expect(shiftMonth('2026-12', 1)).toBe('2027-01');
        expect(shiftMonth('2027-01', -1)).toBe('2026-12');
        expect(shiftMonth('2026-01', -13)).toBe('2024-12');
    });

    it('los días de la semana en el idioma del negocio, del lunes al domingo', () => {
        const days = weekdayNames('es-CO');
        expect(days).toHaveLength(7);
        expect(days[0]?.toLowerCase()).toContain('lun');
        expect(days[6]?.toLowerCase()).toContain('dom');
    });

    it('la vista de la URL: «mes» o la lista', () => {
        expect(calendarView('mes')).toBe('mes');
        expect(calendarView(null)).toBe('lista');
        expect(calendarView('semana')).toBe('lista');
    });
});

describe('lo que pasa cada día', () => {
    it('una fecha comercial ocupa de su inicio a su fin y el día ideal para enviar va aparte', () => {
        const events = monthEvents('2026-12', [moment()], [], TZ);
        expect(events.get('2026-12-24')?.moments.map((m) => m.key)).toEqual(['navidad']);
        expect(events.get('2026-12-25')?.moments).toHaveLength(1);
        expect(events.get('2026-12-26')).toBeUndefined();
        expect(events.get('2026-12-18')?.sendDays.map((m) => m.key)).toEqual(['navidad']);
    });

    it('una temporada que empezó el mes anterior se escribe el primer día del mes y en su inicio', () => {
        const season = moment({ key: 'black_friday', date: '2026-11-27', ends: '2026-12-02' });
        expect(spanStart(season, '2026-11-27')).toBe(true);
        expect(spanStart(season, '2026-11-28')).toBe(false);
        expect(spanStart(season, '2026-12-01')).toBe(true);
        expect(spanStart(season, '2026-12-02')).toBe(false);
        // Los días de noviembre que completan la semana no llevan nada en diciembre.
        expect(monthEvents('2026-12', [season], [], TZ).get('2026-11-30')).toBeUndefined();
    });

    it('cada campaña va en su día local: la que sale a las 9 p. m. en Bogotá es de ese día, no del siguiente en UTC', () => {
        const late = campaign({ id: 'cmp_late', send_at: '2026-12-16T02:00:00Z' });
        expect(localDay('2026-12-16T02:00:00Z', TZ)).toBe('2026-12-15');
        expect(campaignDay(late, TZ)).toBe('2026-12-15');
        // Si ya empezó, cuenta cuándo empezó.
        expect(campaignDay(campaign({ status: 'sent', send_at: null, started_at: '2026-12-02T15:00:00Z' }), TZ)).toBe('2026-12-02');
        expect(campaignDay(campaign({ status: 'draft', send_at: null }), TZ)).toBeNull();
        const events = monthEvents(
            '2026-12',
            [],
            [late, campaign({ id: 'cmp_cancel', status: 'cancelled' }), campaign({ id: 'cmp_jan', send_at: '2027-01-05T14:00:00Z' })],
            TZ,
        );
        expect(events.get('2026-12-15')?.campaigns.map((c) => c.id)).toEqual(['cmp_late']);
        expect([...events.keys()]).toEqual(['2026-12-15']);
    });

    it('la agenda va en orden de fecha', () => {
        const events = monthEvents('2026-12', [moment()], [campaign()], TZ);
        expect(agenda(events).map((d) => d.date)).toEqual(['2026-12-15', '2026-12-18', '2026-12-24', '2026-12-25']);
    });

    it('se mueve desde la primera campaña hasta la última fecha que llegó, siempre con el mes actual', () => {
        const bounds = monthBounds(
            '2026-12-11',
            [moment(), moment({ key: 'dia_madre', year: 2027, date: '2027-05-09', ends: '2027-05-09', send_on: '2027-05-04' })],
            [campaign({ status: 'sent', send_at: null, started_at: '2026-10-02T15:00:00Z' })],
            TZ,
        );
        expect(bounds).toEqual({ min: '2026-10', max: '2027-05' });
        expect(monthBounds('2026-12-11', [], [], TZ)).toEqual({ min: '2026-12', max: '2026-12' });
        expect(clampMonth('2027-03', '2026-12-11', bounds)).toBe('2027-03');
        expect(clampMonth('2030-01', '2026-12-11', bounds)).toBe('2027-05');
        expect(clampMonth('2020-01', '2026-12-11', bounds)).toBe('2026-10');
        expect(clampMonth('2027-13', '2026-12-11', bounds)).toBe('2026-12');
        expect(clampMonth(null, '2026-12-11', bounds)).toBe('2026-12');
    });
});

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: TZ,
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    requires_two_factor: false,
} as unknown as Workspace;

function wrap(children: ReactNode, abilities: Ability[]) {
    const ws: Workspace = { ...workspace, abilities };
    const me = {
        user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
        workspaces: [ws],
        require_two_factor: false,
    };
    return (
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: ws, me }}>{children}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

describe('MonthView', () => {
    const bounds = { min: '2026-12', max: '2027-01' };

    it('muestra las fechas, el día para enviar y las campañas, con enlace a cada campaña', () => {
        render(
            wrap(
                <MonthView
                    month="2026-12"
                    today="2026-12-11"
                    bounds={bounds}
                    moments={[moment({ campaign_id: 'cmp_nav' })]}
                    campaigns={[campaign()]}
                    onMonth={() => undefined}
                />,
                ['viewWorkspace', 'manageMarketing'],
            ),
        );
        expect(screen.getByRole('heading', { name: /diciembre de 2026/i })).toBeTruthy();
        const grid = screen.getByTestId('month-grid');
        expect(within(grid).getAllByRole('row')).toHaveLength(6);
        expect(within(grid).getByText('Navidad')).toBeTruthy();
        expect(
            within(grid)
                .getByRole('link', { name: /Enviar: Navidad/ })
                .getAttribute('href'),
        ).toBe('/w/ws_1/campanas/cmp_nav');
        expect(
            within(grid)
                .getByRole('link', { name: /Prima de diciembre/ })
                .getAttribute('href'),
        ).toBe('/w/ws_1/campanas/cmp_1');
        // Hoy se marca para el lector de pantalla.
        expect(grid.querySelector('[aria-current="date"]')?.textContent).toContain('11');
        // La agenda (celular) dice lo mismo, día por día y con el estado de la campaña.
        const list = screen.getByTestId('month-agenda');
        expect(within(list).getAllByRole('listitem').length).toBeGreaterThanOrEqual(3);
        expect(within(list).getByText('Programada')).toBeTruthy();
    });

    it('sin campaña creada, quien maneja el marketing la crea desde el día para enviar; quien solo ve, no', () => {
        const { unmount } = render(
            wrap(<MonthView month="2026-12" today="2026-12-11" bounds={bounds} moments={[moment()]} campaigns={[]} onMonth={() => undefined} />, [
                'viewWorkspace',
                'manageMarketing',
            ]),
        );
        expect(screen.getAllByRole('button', { name: 'Crear la campaña de Navidad' }).length).toBeGreaterThan(0);
        unmount();
        render(
            wrap(<MonthView month="2026-12" today="2026-12-11" bounds={bounds} moments={[moment()]} campaigns={[]} onMonth={() => undefined} />, [
                'viewWorkspace',
            ]),
        );
        expect(screen.queryByRole('button', { name: 'Crear la campaña de Navidad' })).toBeNull();
        expect(screen.getAllByText('Enviar: Navidad').length).toBeGreaterThan(0);
    });

    it('marca los festivos y los domingos como días sin envíos de marketing, con el nombre del festivo', () => {
        render(
            wrap(
                <MonthView
                    month="2026-12"
                    today="2026-12-11"
                    bounds={bounds}
                    moments={[]}
                    campaigns={[]}
                    holidays={[{ date: '2026-12-08', name: 'Inmaculada Concepción' }, { date: '2027-01-01', name: 'Año Nuevo' }]}
                    onMonth={() => undefined}
                />,
                ['viewWorkspace'],
            ),
        );
        const grid = screen.getByTestId('month-grid');
        expect(within(grid).getByTitle('Inmaculada Concepción: festivo, sin envíos de marketing')).toBeTruthy();
        // El 8 (festivo) y los 4 domingos de diciembre; el 1 de enero queda fuera del mes.
        expect(within(grid).getAllByText('Sin envíos de marketing')).toHaveLength(5);
        expect(within(grid).queryByText('Año Nuevo')).toBeNull();
        // En el celular, el festivo sale en la agenda aunque ese día no haya nada más (0.81.0).
        const list = screen.getByTestId('month-agenda');
        expect(within(list).getAllByRole('listitem')).toHaveLength(1);
        expect(within(list).getByText('Inmaculada Concepción: festivo, sin envíos de marketing')).toBeTruthy();
    });

    it('una temporada pinta sus días con el color de su ficha y el domingo sigue rayado (0.84.0)', () => {
        render(
            wrap(
                <MonthView
                    month="2026-12"
                    today="2026-12-11"
                    bounds={bounds}
                    moments={[moment({ key: 'vacaciones_fin_ano', name: 'Vacaciones de fin de año', date: '2026-12-15', ends: '2026-12-31' })]}
                    campaigns={[]}
                    holidays={[{ date: '2026-12-25', name: 'Navidad' }]}
                    onMonth={() => undefined}
                />,
                ['viewWorkspace'],
            ),
        );
        const day = (n: RegExp): HTMLElement => within(screen.getByTestId('month-grid')).getByRole('gridcell', { name: n });
        expect(momentKind('vacaciones_fin_ano')).toBe('season');
        const color = KIND_STYLE.season.days;
        for (const n of [/20 de diciembre/, /25 de diciembre/]) {
            expect(day(n)).toHaveClass(color);
            expect(day(n).className).toContain('repeating-linear-gradient');
        }
        expect(day(/22 de diciembre/)).toHaveClass(color);
        expect(day(/22 de diciembre/).className).not.toContain('repeating-linear-gradient');
        expect(day(/13 de diciembre/)).not.toHaveClass(color);
    });

    it('en el celular, lo que cae en domingo avisa que ese día no sale marketing (0.81.0)', () => {
        const sunday = campaign({ send_at: '2026-12-20T15:00:00Z' });
        const view = (holidays?: { date: string; name: string }[]) =>
            wrap(<MonthView month="2026-12" today="2026-12-11" bounds={bounds} moments={[]} campaigns={[sunday]} holidays={holidays} onMonth={() => undefined} />, ['viewWorkspace']);
        const { rerender } = render(view([]));
        expect(within(screen.getByTestId('month-agenda')).getByText('Domingo: sin envíos de marketing')).toBeTruthy();
        // En un país sin calendario de festivos cargado no se afirma nada.
        rerender(view());
        expect(within(screen.getByTestId('month-agenda')).queryByText('Domingo: sin envíos de marketing')).toBeNull();
    });

    it('se mueve de mes dentro de los límites y vuelve al actual', async () => {
        const onMonth = vi.fn();
        const { rerender } = render(
            wrap(<MonthView month="2026-12" today="2026-12-11" bounds={bounds} moments={[]} campaigns={[]} onMonth={onMonth} />, ['viewWorkspace']),
        );
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Mes anterior' }).disabled).toBe(true);
        expect(screen.queryByRole('button', { name: 'Volver a este mes' })).toBeNull();
        expect(screen.getByText('Este mes no hay fechas comerciales ni campañas.')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Mes siguiente' }));
        expect(onMonth).toHaveBeenCalledWith('2027-01');
        rerender(wrap(<MonthView month="2027-01" today="2026-12-11" bounds={bounds} moments={[]} campaigns={[]} onMonth={onMonth} />, ['viewWorkspace']));
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Mes siguiente' }).disabled).toBe(true);
        await userEvent.click(screen.getByRole('button', { name: 'Volver a este mes' }));
        expect(onMonth).toHaveBeenLastCalledWith('2026-12');
    });

    it('un día con muchas cosas dice cuántas más hay', () => {
        const many = Array.from({ length: 5 }, (_, i) => campaign({ id: `cmp_${i}`, name: `Campaña ${i}` }));
        render(
            wrap(<MonthView month="2026-12" today="2026-12-11" bounds={bounds} moments={[]} campaigns={many} onMonth={() => undefined} />, ['viewWorkspace']),
        );
        expect(within(screen.getByTestId('month-grid')).getByText('+2 más')).toBeTruthy();
        // En la agenda van todas.
        expect(within(screen.getByTestId('month-agenda')).getAllByRole('link')).toHaveLength(5);
    });
});
