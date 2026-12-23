import { describe, expect, it } from 'vitest';
import { slotInHour } from './BookDialog';
import {
    actionsFor,
    addDays,
    addMonths,
    appointmentColor,
    applyFilters,
    cleanQuestions,
    clickMinutes,
    clockTime,
    colorFor,
    copyDay,
    dayRuns,
    dayStartUtc,
    DEFAULT_FILTERS,
    durationLabel,
    firstHour,
    fromOverrides,
    fromWeek,
    groupByDay,
    localDate,
    localToUtc,
    minutesOfDay,
    money,
    monthGrid,
    nextRange,
    openRanges,
    PALETTE,
    placeDay,
    questionWithoutOptions,
    servicesOf,
    shiftDate,
    shortTime,
    STATUS_FILTERS,
    statusGroup,
    statusTone,
    tally,
    toggle,
    toOverrides,
    toWeek,
    viewRange,
    weekStart,
    weekSummary,
    zoneCity,
} from './model';
import { emailMode, pageSettingsPayload, withEmailMode } from './pageModel';
import type { Appointment, AvailabilityRow, BookingSettings } from './types';

const appt = (over: Partial<Appointment>): Appointment => ({
    id: 'ap_1',
    status: 'booked',
    channel: 'page',
    starts_at: '2026-12-01T15:00:00Z',
    ends_at: '2026-12-01T16:00:00Z',
    service: { id: 'bs_1', name: 'Valoración', location: 'onsite', color: null },
    staff_id: null,
    contact: null,
    lead_id: null,
    calendar_synced: false,
    ...over,
});

const row = (over: Partial<AvailabilityRow>): AvailabilityRow => ({ id: 'ba_1', staff_id: null, weekday: 1, start: '09:00', end: '17:00', exceptions: [], ...over });

describe('zoneCity', () => {
    it('dice la ciudad como la página de reservas', () => {
        expect(['America/Bogota', 'America/Mexico_City', 'America/Caracas', 'America/New_York', 'UTC'].map(zoneCity)).toEqual(['Bogotá', 'Ciudad de México', 'Caracas', 'New York', 'UTC']);
    });
});

describe('fechas de la agenda', () => {
    it('calcula la semana ISO, los meses y el comienzo del día en cada zona', () => {
        expect(weekStart('2026-12-03')).toBe('2026-11-30');
        expect(weekStart('2026-11-30')).toBe('2026-11-30');
        expect(addDays('2026-12-31', 1)).toBe('2027-01-01');
        expect(addMonths('2026-12-15', 1)).toBe('2027-01-01');
        expect(addMonths('2026-03-31', -1)).toBe('2026-02-01');
        expect(dayStartUtc('2026-11-30', 'America/Bogota')).toBe('2026-11-30T05:00:00Z');
        expect(dayStartUtc('2026-11-30', 'America/Mexico_City')).toBe('2026-11-30T06:00:00Z');
        expect(localToUtc('2026-12-01', 9 * 60 + 30, 'America/Bogota')).toBe('2026-12-01T14:30:00Z');
        expect(localToUtc('2026-12-01', 9 * 60, 'America/Caracas')).toBe('2026-12-01T13:00:00Z');
    });

    it('arma el mes de lunes a domingo con los bordes de los meses vecinos', () => {
        const weeks = monthGrid('2026-12-15');
        expect(weeks).toHaveLength(5);
        expect(weeks[0]?.[0]).toBe('2026-11-30');
        expect(weeks.at(-1)?.at(-1)).toBe('2027-01-03');
        // Febrero de 2027 empieza lunes y termina domingo: cuatro semanas justas.
        expect(monthGrid('2027-02-10')).toHaveLength(4);
    });

    it('arma el rango de cada vista y lo que mueven «anterior» y «siguiente»', () => {
        const week = viewRange('week', '2026-12-03', 'America/Bogota');
        expect(week.days).toHaveLength(7);
        expect(week.from).toBe('2026-11-30T05:00:00Z');
        expect(week.to).toBe('2026-12-07T05:00:00Z');
        expect(viewRange('day', '2026-12-03', 'America/Bogota')).toMatchObject({ from: '2026-12-03T05:00:00Z', to: '2026-12-04T05:00:00Z' });
        const month = viewRange('month', '2026-12-15', 'America/Bogota');
        expect(month.days).toHaveLength(35);
        expect(month.from).toBe('2026-11-30T05:00:00Z');
        expect(month.to).toBe('2027-01-04T05:00:00Z');
        expect(viewRange('list', '2026-12-15', 'America/Bogota').days).toHaveLength(60);
        expect(shiftDate('day', '2026-12-31', 1)).toBe('2027-01-01');
        expect(shiftDate('week', '2026-12-03', -1)).toBe('2026-11-26');
        expect(shiftDate('month', '2026-12-15', 1)).toBe('2027-01-01');
    });

    it('agrupa por día local: las 11 p. m. de Bogotá son del mismo día', () => {
        const groups = groupByDay([appt({ id: 'b', starts_at: '2026-12-02T04:00:00Z' }), appt({ id: 'a', starts_at: '2026-12-01T15:00:00Z' })], 'America/Bogota');
        expect(Object.keys(groups)).toEqual(['2026-12-01']);
        expect((groups['2026-12-01'] ?? []).map((x) => x.id)).toEqual(['a', 'b']);
        expect(localDate('2026-12-02T04:00:00Z', 'America/Bogota')).toBe('2026-12-01');
    });

    it('escribe las horas cortas en 24 horas y las duraciones legibles', () => {
        expect(shortTime('2026-12-01T14:00:00Z', 'America/Bogota')).toBe('9:00');
        expect(shortTime('2026-12-01T20:30:00Z', 'America/Bogota')).toBe('15:30');
        expect(clockTime('2026-12-01T21:30:00Z', 'America/Bogota')).toBe('4:30');
        expect(clockTime('2026-12-01T13:05:00Z', 'America/Bogota')).toBe('8:05');
        expect(durationLabel(45)).toBe('45 min');
        expect(durationLabel(60)).toBe('1 h');
        expect(durationLabel(90)).toBe('1 h 30 min');
    });
});

describe('la rejilla por horas', () => {
    it('ubica las horas locales y redondea el toque a 15 minutos', () => {
        expect(minutesOfDay('2026-12-01T15:30:00Z', 'America/Bogota')).toBe(630);
        expect(clickMinutes(0)).toBe(0);
        expect(clickMinutes(47)).toBe(45);
        expect(clickMinutes(23)).toBe(15);
        expect(clickMinutes(10_000)).toBe(24 * 60 - 15);
        expect(slotInHour('2026-12-01T14:30:00Z', '2026-12-01T14:00:00Z')).toBe(true);
        expect(slotInHour('2026-12-01T15:00:00Z', '2026-12-01T14:00:00Z')).toBe(false);
        expect(slotInHour('2026-12-01T13:30:00Z', '2026-12-01T14:00:00Z')).toBe(false);
    });

    it('sombrea lo cerrado según el horario, las fechas especiales y la persona elegida', () => {
        const rows = [
            row({ weekday: 2, start: '14:00', end: '18:00' }),
            row({ id: 'ba_2', weekday: 2, start: '08:00', end: '12:00', exceptions: [{ date: '2026-12-08', closed: true }, { date: '2026-12-15', start: '10:00', end: '11:00' }, { date: '2026-12-15', start: '15:00', end: '16:00' }] }),
            row({ id: 'ba_3', staff_id: 'sf_1', weekday: 2, start: '07:00', end: '09:00' }),
        ];
        // Martes 1 de diciembre: el negocio y la persona juntos (7 a 12 y 14 a 18).
        expect(openRanges(rows, '2026-12-01')).toEqual([
            [420, 720],
            [840, 1080],
        ]);
        // Con filtro de persona, solo su horario propio; una persona sin horario usa el del negocio.
        expect(openRanges(rows, '2026-12-01', ['sf_1'])).toEqual([[420, 540]]);
        expect(openRanges(rows, '2026-12-01', ['sf_2'])).toEqual([
            [480, 720],
            [840, 1080],
        ]);
        // El 8 el negocio cierra, y con él la persona, salvo que tenga su propio horario ese día (0.78.0); el 15 tiene dos franjas especiales.
        expect(openRanges(rows, '2026-12-08')).toEqual([]);
        expect(openRanges(rows, '2026-12-08', ['sf_1'])).toEqual([]);
        const working = rows.map((r) => (r.staff_id === 'sf_1' ? { ...r, exceptions: [{ date: '2026-12-08', start: '10:00', end: '12:00' }] } : r));
        expect(openRanges(working, '2026-12-08', ['sf_1'])).toEqual([[600, 720]]);
        expect(openRanges(rows, '2026-12-15', ['sf_2'])).toEqual([
            [600, 660],
            [900, 960],
        ]);
    });

    it('abre la rejilla una hora antes de lo primero que hay: el horario o una cita temprana', () => {
        const rows = [row({ weekday: 2, start: '08:30', end: '17:00' })];
        expect(firstHour([], ['2026-12-01'], [], 'America/Bogota')).toBe(8);
        expect(firstHour(rows, ['2026-12-01'], [], 'America/Bogota')).toBe(7);
        expect(firstHour(rows, ['2026-12-01'], [{ starts_at: '2026-12-01T11:00:00Z' }], 'America/Bogota')).toBe(5);
    });

    it('pone cada cita en su hora y las que se cruzan lado a lado', () => {
        const a = appt({ id: 'ap_a', starts_at: '2026-12-01T14:00:00Z', ends_at: '2026-12-01T15:00:00Z' }); // 9:00–10:00
        const b = appt({ id: 'ap_b', starts_at: '2026-12-01T14:30:00Z', ends_at: '2026-12-01T15:30:00Z' }); // 9:30–10:30
        const c = appt({ id: 'ap_c', starts_at: '2026-12-01T15:00:00Z', ends_at: '2026-12-01T15:10:00Z' }); // 10:00–10:10
        const d = appt({ id: 'ap_d', starts_at: '2026-12-01T17:00:00Z', ends_at: '2026-12-01T18:00:00Z' }); // 12:00–1:00
        const placed = placeDay([d, b, c, a], 'America/Bogota');
        const by = Object.fromEntries(placed.map((p) => [p.appointment.id, p]));
        expect(by.ap_a).toMatchObject({ top: 540, height: 60, lane: 0, lanes: 2 });
        expect(by.ap_b).toMatchObject({ top: 570, height: 60, lane: 1, lanes: 2 });
        // La de las 10 cabe donde terminó la primera; una cita corta igual mide 20 minutos para poder tocarla.
        expect(by.ap_c).toMatchObject({ top: 600, height: 20, lane: 0, lanes: 2 });
        expect(by.ap_d).toMatchObject({ top: 720, height: 60, lane: 0, lanes: 1 });
    });
});

describe('colores, filtros y estados', () => {
    it('usa el color propio o uno fijo de la paleta para el mismo ID', () => {
        expect(colorFor('bs_1', '#123abc')).toBe('#123abc');
        expect(colorFor('bs_1', 'rojo')).toBe(colorFor('bs_1', null));
        expect(PALETTE).toContain(colorFor('bs_1', null));
        expect(colorFor(null, null)).toBe('#64748b');
        const a = appt({ staff_id: 'sf_1', service: { id: 'bs_1', name: 'X', location: 'onsite', color: '#ff0000' } });
        expect(appointmentColor(a, 'service', [])).toBe('#ff0000');
        expect(appointmentColor(a, 'staff', [{ id: 'sf_1', color: '#00ff00' }])).toBe('#00ff00');
    });

    it('filtra por persona, servicio y estado; de fábrica esconde las canceladas', () => {
        const items = [
            appt({ id: 'a', staff_id: 'sf_1' }),
            appt({ id: 'b', staff_id: null, status: 'confirmed', service: { id: 'bs_2', name: 'Y', location: 'online', color: null } }),
            appt({ id: 'c', status: 'cancelled' }),
        ];
        expect(applyFilters(items, DEFAULT_FILTERS).map((x) => x.id)).toEqual(['a', 'b']);
        expect(applyFilters(items, { ...DEFAULT_FILTERS, staff: ['sf_1'] }).map((x) => x.id)).toEqual(['a']);
        expect(applyFilters(items, { ...DEFAULT_FILTERS, staff: [''] }).map((x) => x.id)).toEqual(['b']);
        expect(applyFilters(items, { ...DEFAULT_FILTERS, services: ['bs_2'] }).map((x) => x.id)).toEqual(['b']);
        expect(applyFilters(items, { staff: [], services: [], statuses: ['cancelled'] }).map((x) => x.id)).toEqual(['c']);
        expect(toggle(['a'], 'b')).toEqual(['a', 'b']);
        expect(toggle(['a', 'b'], 'a')).toEqual(['b']);
    });

    it('agrupa los estados como los ve el negocio y cuenta lo que está a la vista', () => {
        expect(statusGroup('booked')).toBe('pending');
        expect(statusGroup('rescheduled')).toBe('pending');
        expect(statusGroup('no_show')).toBe('no_show');
        expect(STATUS_FILTERS).toEqual(['pending', 'confirmed', 'completed', 'no_show', 'cancelled']);
        expect(statusTone('confirmed')).toBe('info');
        expect(statusTone('rescheduled')).toBe('warning');
        expect(tally([appt({}), appt({ status: 'confirmed' }), appt({ status: 'cancelled' })])).toEqual({ total: 2, pending: 1, confirmed: 1, cancelled: 1 });
    });

    it('antes de empezar se confirma, reprograma o cancela; después se marca si asistió', () => {
        const now = new Date('2026-12-01T12:00:00Z');
        expect(actionsFor(appt({}), now)).toEqual(['confirm', 'reschedule', 'cancel']);
        expect(actionsFor(appt({ status: 'confirmed' }), now)).toEqual(['reschedule', 'cancel']);
        expect(actionsFor(appt({ starts_at: '2026-12-01T10:00:00Z' }), now)).toEqual(['complete', 'no-show']);
        expect(actionsFor(appt({ status: 'cancelled' }), now)).toEqual([]);
    });
});

describe('horarios de la semana y fechas especiales', () => {
    const rows: AvailabilityRow[] = [
        row({ id: 'ba_1', weekday: 1, start: '14:00', end: '18:00' }),
        row({ id: 'ba_2', weekday: 1, start: '08:00', end: '12:00', exceptions: [{ date: '2026-12-24', closed: true }] }),
        row({ id: 'ba_3', staff_id: 'sf_1', weekday: 2, start: '09:00', end: '12:00' }),
    ];

    it('convierte filas en semana y de vuelta, con varias franjas por día', () => {
        const { week, exceptions } = toWeek(rows, null);
        expect(week[0]).toEqual({
            weekday: 1,
            open: true,
            ranges: [
                { start: '08:00', end: '12:00' },
                { start: '14:00', end: '18:00' },
            ],
        });
        expect(week[1]?.open).toBe(false);
        expect(exceptions).toEqual([{ date: '2026-12-24', closed: true }]);
        expect(fromWeek(week).rows).toEqual([
            { weekday: 1, start: '08:00', end: '12:00' },
            { weekday: 1, start: '14:00', end: '18:00' },
        ]);
        expect(toWeek(rows, 'sf_1').week[1]?.ranges).toEqual([{ start: '09:00', end: '12:00' }]);
    });

    it('rechaza franjas al revés o que se cruzan', () => {
        expect(fromWeek([{ weekday: 3, open: true, ranges: [{ start: '12:00', end: '09:00' }] }]).error).toEqual({ weekday: 3, message: 'order' });
        expect(
            fromWeek([
                {
                    weekday: 3,
                    open: true,
                    ranges: [
                        { start: '08:00', end: '12:00' },
                        { start: '11:00', end: '13:00' },
                    ],
                },
            ]).error,
        ).toEqual({ weekday: 3, message: 'overlap' });
    });

    it('propone la franja siguiente, copia un día a otros y resume la semana', () => {
        expect(nextRange([])).toEqual({ start: '09:00', end: '17:00' });
        expect(nextRange([{ start: '08:00', end: '12:00' }])).toEqual({ start: '13:00', end: '16:00' });
        const { week } = toWeek(rows, null);
        const copied = copyDay(week, 1, [1, 2, 3, 4, 5]);
        expect(copied.filter((d) => d.open).map((d) => d.weekday)).toEqual([1, 2, 3, 4, 5]);
        expect(copied[2]?.ranges).toEqual(week[0]?.ranges);
        expect(copied[2]?.ranges).not.toBe(week[0]?.ranges);
        expect(weekSummary(copied)).toEqual({ days: [1, 2, 3, 4, 5], same: week[0]?.ranges });
        expect(dayRuns([1, 2, 3, 4, 5, 7])).toEqual([
            [1, 5],
            [7, 7],
        ]);
        expect(dayRuns([6, 1, 2])).toEqual([
            [1, 2],
            [6, 6],
        ]);
    });

    it('agrupa las fechas especiales por día y las devuelve validadas', () => {
        const overrides = toOverrides([
            { date: '2026-12-31', start: '15:00', end: '17:00' },
            { date: '2026-12-24', closed: true },
            { date: '2026-12-31', start: '08:00', end: '12:00' },
        ]);
        expect(overrides).toEqual([
            { date: '2026-12-24', closed: true, ranges: [] },
            {
                date: '2026-12-31',
                closed: false,
                ranges: [
                    { start: '08:00', end: '12:00' },
                    { start: '15:00', end: '17:00' },
                ],
            },
        ]);
        expect(fromOverrides(overrides)).toEqual({
            exceptions: [
                { date: '2026-12-24', closed: true },
                { date: '2026-12-31', start: '08:00', end: '12:00' },
                { date: '2026-12-31', start: '15:00', end: '17:00' },
            ],
            error: null,
        });
        expect(fromOverrides([{ date: '2027-01-02', closed: false, ranges: [] }]).error).toEqual({ date: '2027-01-02', message: 'empty' });
        expect(fromOverrides([{ date: '2027-01-02', closed: false, ranges: [{ start: '10:00', end: '09:00' }] }]).error).toEqual({ date: '2027-01-02', message: 'order' });
    });

    it('sabe qué servicios atiende cada persona', () => {
        const services = [
            { id: 'bs_1', staff_ids: [], active: true },
            { id: 'bs_2', staff_ids: ['sf_2'], active: true },
            { id: 'bs_3', staff_ids: ['sf_1'], active: false },
        ];
        expect(servicesOf('sf_1', services)).toEqual(['bs_1']);
        expect(servicesOf('sf_2', services)).toEqual(['bs_1', 'bs_2']);
    });
});

describe('servicios y página de reservas', () => {
    it('limpia las preguntas propias antes de guardarlas', () => {
        const cleaned = cleanQuestions([
            { id: 'q1', label: '  ¿Primera vez? ', type: 'select', required: true, options: [' Sí ', '', 'No'] },
            { label: '   ', type: 'text', required: false, options: [] },
            { label: 'Comentario', type: 'textarea', required: false, options: ['sobra'] },
        ]);
        expect(cleaned).toEqual([
            { id: 'q1', label: '¿Primera vez?', type: 'select', required: true, options: ['Sí', 'No'] },
            { label: 'Comentario', type: 'textarea', required: false, options: [] },
        ]);
        expect(questionWithoutOptions([{ label: 'Sede', type: 'select', required: false, options: [' '] }])).toBe(0);
        expect(questionWithoutOptions(cleaned)).toBe(-1);
    });

    it('el correo se pide de tres formas: no, opcional u obligatorio', () => {
        expect(emailMode({ ask_email: false, require_email: false })).toBe('off');
        expect(emailMode({ ask_email: true, require_email: false })).toBe('optional');
        expect(emailMode({ ask_email: true, require_email: true })).toBe('required');
        expect(emailMode({ ask_email: false, require_email: true })).toBe('required');
        expect(withEmailMode({ ask_email: true, require_email: true }, 'off')).toEqual({ ask_email: false, require_email: false });
        expect(withEmailMode({ ask_email: false, require_email: false }, 'required')).toEqual({ ask_email: true, require_email: true });
    });

    it('prepara los ajustes de la página: textos limpios, color y dirección válidos y sin imágenes', () => {
        const settings: BookingSettings = {
            enabled: true,
            page_title: '  Agenda tu cita ',
            intro: '   ',
            color: '#2563EB',
            logo: 'logo-abc.png',
            cover: null,
            show_price: true,
            show_duration: false,
            require_phone: true,
            ask_notes: true,
            notes_label: '',
            policy: null,
            success_message: '¡Te esperamos!',
            redirect_url: 'http://inseguro.co',
            ask_email: true,
            require_email: false,
            consent_channels: ['whatsapp', 'email'],
            whatsapp_templates: {},
            auto_no_show: false,
            reminder_hours: [24, 0, 2],
        };
        const payload = pageSettingsPayload(settings);
        expect(payload).toMatchObject({ page_title: 'Agenda tu cita', intro: null, color: '#2563eb', notes_label: null, redirect_url: null, consent_channels: ['email', 'whatsapp'], reminder_hours: [24, 2] });
        expect(payload).not.toHaveProperty('logo');
        expect(pageSettingsPayload({ ...settings, color: '#12', redirect_url: 'https://gracias.co/listo' })).toMatchObject({ color: null, redirect_url: 'https://gracias.co/listo' });
    });
});

it('formatea precios en pesos sin decimales', () => {
    expect(money('80000.00', 'COP').replace(/\s/g, ' ')).toBe('$80.000');
    expect(money(null, 'COP')).toBe('—');
});
