import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/contacts.json';
import { availableColumns, defaultColumns, toggleColumn, visibleColumns } from './columns';

const store = { servicesOnly: false, services: false };
const both = { servicesOnly: false, services: true };
const services = { servicesOnly: true, services: true };

describe('columnas de personas (0.61.0)', () => {
    it('ofrece las de compras en una tienda y las del proceso en servicios, cada una con su nombre', () => {
        expect(availableColumns(store)).toContain('revenue');
        expect(availableColumns(store)).not.toContain('lead');
        expect(availableColumns(both)).toContain('lead');
        expect(availableColumns(services)).not.toContain('revenue');
        const names = (texts as unknown as { contacts: { columns: Record<string, string> } }).contacts.columns;
        for (const key of [...availableColumns(both), ...availableColumns(services)]) {
            expect(names[key]).toBeTruthy();
        }
    });

    it('de fábrica no muestra «Última visita» ni «Etiquetas»; lo guardado se limpia y respeta el orden', () => {
        expect(defaultColumns(store)).not.toContain('lastSeen');
        expect(visibleColumns(store, null)).toEqual(defaultColumns(store));
        expect(visibleColumns(store, ['city', 'tags', 'nextAppointment', 'orders'])).toEqual(['orders', 'tags', 'city']);
        expect(visibleColumns(store, ['inventada'])).toEqual(defaultColumns(store));
    });

    it('prende y apaga columnas sin dejar la tabla vacía', () => {
        expect(toggleColumn(store, ['orders', 'city'], 'tags')).toEqual(['orders', 'tags', 'city']);
        expect(toggleColumn(store, ['orders', 'city'], 'city')).toEqual(['orders']);
        expect(toggleColumn(store, ['orders'], 'orders')).toEqual(['orders']);
    });
});
