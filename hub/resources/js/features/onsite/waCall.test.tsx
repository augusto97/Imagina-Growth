import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { CallOption } from './editors/WaButtonEditor';
import type { OnsiteOptions } from './types';
import { callOldSites, callsOffered } from './waButton';

/* «Llamar por WhatsApp» en el botón flotante y en el chat de la web (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2). */

const options = (available: boolean, old: { id: string; name: string; plugin_version: string | null }[] = []): OnsiteOptions =>
    ({ calls: { available, plugin: '0.1.13', old_sites: old } }) as unknown as OnsiteOptions;

afterEach(() => cleanup());

describe('lógica', () => {
    it('se ofrece si algún número tiene las llamadas activas, o si ya estaba encendida para poder apagarla', () => {
        expect(callsOffered(options(true), false)).toBe(true);
        expect(callsOffered(options(false), false)).toBe(false);
        expect(callsOffered(options(false), true)).toBe(true);
        expect(callsOffered(undefined, undefined)).toBe(false);
    });

    it('los sitios con un plugin anterior, todos o el del widget', () => {
        const old = [
            { id: 'sit_1', name: 'Tienda', plugin_version: '0.1.12' },
            { id: 'sit_2', name: 'Blog', plugin_version: null },
        ];
        expect(callOldSites(options(true, old), null)).toHaveLength(2);
        expect(callOldSites(options(true, old), 'sit_2').map((s) => s.name)).toEqual(['Blog']);
    });
});

describe('la casilla', () => {
    it('se enciende y avisa de los sitios con un plugin anterior y si ningún número tiene las llamadas', () => {
        const onChange = vi.fn();
        const { rerender } = render(<CallOption on={false} options={options(true)} onChange={onChange} help="Ayuda" />);
        fireEvent.click(screen.getByRole('checkbox', { name: /Agregar «Llamar por WhatsApp»/ }));
        expect(onChange).toHaveBeenCalledWith(true);

        rerender(<CallOption on options={options(true, [{ id: 'sit_1', name: 'Tienda', plugin_version: '0.1.12' }])} onChange={onChange} help="Ayuda" />);
        expect(screen.getByText('Un sitio tiene un plugin anterior al 0.1.13: ahí no aparece hasta que lo actualices.')).toBeInTheDocument();

        rerender(<CallOption on options={options(false)} onChange={onChange} help="Ayuda" />);
        expect(screen.getByText(/Ninguno de tus números tiene las llamadas de WhatsApp activas/)).toBeInTheDocument();
    });
});
