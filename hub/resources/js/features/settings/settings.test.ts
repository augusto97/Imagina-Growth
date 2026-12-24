import { describe, expect, it } from 'vitest';
import type { VerticalProfile } from '@/features/verticals/types';
import { DEFAULT_HOURS, businessTypeEdit, footerLine, hoursFromSettings, settingsSections, verticalsFor } from './logic';

const profile = (key: VerticalProfile['key'], business_type: VerticalProfile['business_type']) => ({ key, business_type }) as VerticalProfile;

describe('Tu negocio', () => {
    it('lee el horario de atención guardado (por día o el de antes) o usa el de siempre', () => {
        expect(hoursFromSettings({})).toEqual({ hours: DEFAULT_HOURS, defined: false });
        expect(hoursFromSettings(null).defined).toBe(false);
        // El de antes (una franja para todos los días) se lee como un horario por día, con los festivos cerrados.
        expect(hoursFromSettings({ business_hours: { days: [6, 1, 1, 9], start: '09:00', end: '13:00' } })).toEqual({
            hours: { mon: '09:00-13:00', tue: null, wed: null, thu: null, fri: null, sat: '09:00-13:00', sun: null, closed_holidays: true },
            defined: true,
        });
        expect(hoursFromSettings({ business_hours: { days: [2], start: 'mañana' } }).hours.tue).toBe('08:00-18:00');
        // Por día: una franja que cierra antes de abrir es un día cerrado.
        const perDay = hoursFromSettings({ business_hours: { ...DEFAULT_HOURS, sat: '09:00-13:00', sun: '18:00-09:00', closed_holidays: false } });
        expect(perDay.hours).toEqual({ ...DEFAULT_HOURS, sat: '09:00-13:00', sun: null, closed_holidays: false });
    });

    it('ofrece las actividades que van con el tipo de negocio', () => {
        const all = [profile('store', 'store'), profile('health', 'services'), profile('b2b', 'services')];
        expect(verticalsFor(all, 'store').map((p) => p.key)).toEqual(['store']);
        expect(verticalsFor(all, 'services').map((p) => p.key)).toEqual(['health', 'b2b']);
        expect(verticalsFor(all, 'both')).toHaveLength(3);
    });
});

describe('«A qué te dedicas» (0.59.0)', () => {
    it('confirmar la actividad sugerida se puede guardar, pero no dice que algo cambia', () => {
        const suggested = { type: 'store' as const, vertical: 'store', confirmed: false };
        expect(businessTypeEdit({ type: 'store', vertical: 'store' }, suggested)).toEqual({ canSave: true, showChanges: false });
        expect(businessTypeEdit({ type: 'services', vertical: 'health' }, suggested)).toEqual({ canSave: true, showChanges: true });
        // Ya confirmada y sin cambios: nada que guardar.
        expect(businessTypeEdit({ type: 'store', vertical: 'store' }, { ...suggested, confirmed: true })).toEqual({ canSave: false, showChanges: false });
        expect(businessTypeEdit({ type: 'services', vertical: null }, suggested).canSave).toBe(false);
        expect(businessTypeEdit({ type: 'store', vertical: 'store' }, undefined)).toEqual({ canSave: false, showChanges: false });
    });
});

describe('índice y pie de Tu negocio (0.61.0)', () => {
    it('lista las secciones que la persona puede ver, con cerrar el negocio al final solo para el dueño', () => {
        expect(settingsSections({ seeBrand: true, close: true })).toEqual(['tipo', 'datos', 'horario', 'marca', 'contacto', 'cerrar']);
        expect(settingsSections({ seeBrand: false, close: false })).toEqual(['tipo', 'datos', 'horario', 'marca']);
        // Lo de su oficio (0.89.0), debajo de a qué se dedica.
        expect(settingsSections({ seeBrand: false, close: false, kit: true })).toEqual(['tipo', 'oficio', 'datos', 'horario', 'marca']);
    });

    it('arma el pie de los correos como la biblioteca: nombre, dirección y contacto, sin separadores de más', () => {
        expect(footerLine({ name: '', address: 'Calle 10 # 20-30', contact: 'hola@cafe.co' }, 'Café Luna')).toEqual({ name: 'Café Luna', line: 'Café Luna · Calle 10 # 20-30 · hola@cafe.co' });
        expect(footerLine({ name: 'Luna', address: ' ', contact: '' }, 'Café Luna')).toEqual({ name: 'Luna', line: 'Luna' });
    });
});
