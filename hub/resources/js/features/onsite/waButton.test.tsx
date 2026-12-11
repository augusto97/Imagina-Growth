import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { ContentEditor } from './editors/ContentEditor';
import { WaOldPlugin } from './editors/WaButtonEditor';
import { Preview } from './Preview';
import type { OnsiteOptions, WaContent, WidgetDraft } from './types';
import { BRAND_FALLBACK, shortHour, WA_GREEN, waColors, waGreetings, waHours, waOldSites, waProductSample } from './waButton';

/* El botón de WhatsApp con contexto (0.30.0, revisión de módulos W9): color, saludo según el horario y producto de la ficha. */

type WaOptions = NonNullable<OnsiteOptions['wa_button']>;

const waOptions = (patch: Partial<WaOptions> = {}): WaOptions => ({
    hours: null,
    default_hours: { days: [1, 2, 3, 4, 5], start: '08:00', end: '18:00' },
    brand_color: '#E11D48',
    whatsapp_color: WA_GREEN,
    plugin: '0.1.10',
    old_sites: [],
    ...patch,
});

const options = (patch: Partial<WaOptions> = {}): OnsiteOptions => ({ wa_button: waOptions(patch) }) as unknown as OnsiteOptions;

describe('botón de WhatsApp: lógica', () => {
    it('va verde por defecto y con el color de la marca si se elige, con el texto legible', () => {
        expect(waColors(undefined, waOptions())).toEqual({ bg: WA_GREEN, fg: '#FFFFFF' });
        expect(waColors({ number: '', text: '', color: 'brand' }, waOptions())).toEqual({ bg: '#E11D48', fg: '#FFFFFF' });
        // Sin color de marca guardado, el de respaldo de la plataforma.
        expect(waColors({ number: '', text: '', color: 'brand' }, waOptions({ brand_color: null })).bg).toBe(BRAND_FALLBACK);
        // Un color claro lleva el texto oscuro.
        expect(waColors({ number: '', text: '', color: 'brand' }, waOptions({ brand_color: '#FDE68A' })).fg).toBe('#16161D');
    });

    it('usa el horario guardado o, sin guardar, el de fábrica', () => {
        expect(waHours(waOptions())).toEqual({ days: [1, 2, 3, 4, 5], start: '08:00', end: '18:00', saved: false });
        expect(waHours(waOptions({ hours: { days: [1, 2, 3, 4, 5, 6], start: '09:30', end: '19:00' } }))).toMatchObject({ start: '09:30', saved: true });
        expect(shortHour('08:00')).toBe('8:00');
        expect(shortHour('09:30')).toBe('9:30');
    });

    it('arma los saludos y el texto de la ficha; un texto vacío vuelve al de fábrica', () => {
        expect(waGreetings(undefined, 'mañana a las 8:00')).toEqual({ open: 'Te respondemos en minutos', closed: 'Te respondemos mañana a las 8:00' });
        const wa: WaContent = { number: '', text: '', open_text: 'Estamos en línea', closed_text: 'Volvemos {cuando} 👋', product_text: '  ' };
        expect(waGreetings(wa, 'mañana a las 8:00')).toEqual({ open: 'Estamos en línea', closed: 'Volvemos mañana a las 8:00 👋' });
        expect(waProductSample(wa, 'Camisa', 'https://t.co/p')).toBe('Hola, me interesa Camisa: https://t.co/p');
        expect(waProductSample({ ...wa, product_text: '¿Tienen {producto} en otra talla?' }, 'Camisa', 'x')).toBe('¿Tienen Camisa en otra talla?');
    });

    it('avisa solo de los sitios del widget con un plugin anterior', () => {
        const old = [
            { id: 'st_1', name: 'Tienda', plugin_version: '0.1.9' },
            { id: 'st_2', name: 'Blog', plugin_version: null },
        ];
        expect(waOldSites(waOptions({ old_sites: old }), null)).toHaveLength(2);
        expect(waOldSites(waOptions({ old_sites: old }), 'st_2')).toEqual([old[1]]);
        expect(waOldSites(undefined, null)).toEqual([]);
    });
});

const workspace = { id: 'ws_1', name: 'Pinturas', abilities: ['manageMarketing'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;

const draft = (wa: WaContent): WidgetDraft =>
    ({
        name: 'WhatsApp',
        site_id: null,
        priority: 0,
        ab_auto_winner: false,
        variants: [
            {
                key: 'a',
                weight: 100,
                design: { position: 'right', theme: { background: '#25D366', text: '#FFFFFF', accent: '#25D366', accent_text: '#FFFFFF' } },
                content: { title: '¿Te ayudamos? Escríbenos', body: '', fields: [], cta: 'Abrir WhatsApp', success: '', footer: '', wa },
            },
        ],
    }) as unknown as WidgetDraft;

function Editor({ start, opts, onDraft }: { start: WaContent; opts: OnsiteOptions; onDraft?: (d: WidgetDraft) => void }) {
    const [value, setValue] = useState(draft(start));
    return (
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <ContentEditor
                    kind="wa_widget"
                    draft={value}
                    variant={0}
                    onVariant={() => undefined}
                    options={opts}
                    onChange={(d) => {
                        setValue(d);
                        onDraft?.(d);
                    }}
                />
            </WorkspaceContext.Provider>
        </MemoryRouter>
    );
}

describe('botón de WhatsApp: editor', () => {
    afterEach(cleanup);

    it('cambiar el número no borra el color ni el saludo', () => {
        let last: WidgetDraft | null = null;
        render(<Editor start={{ number: '573001112233', text: 'Hola', color: 'brand', greeting: true }} opts={options()} onDraft={(d) => (last = d)} />);
        fireEvent.change(screen.getByLabelText('Número de WhatsApp'), { target: { value: '573009998877' } });
        const wa = (last as WidgetDraft | null)?.variants[0]?.content.wa;
        expect(wa).toMatchObject({ number: '573009998877', text: 'Hola', color: 'brand', greeting: true });
        // El botón no usa los cuatro colores del tema: van ocultos.
        expect(screen.queryByLabelText('Fondo')).toBeNull();
    });

    it('muestra el horario que usa el saludo (el de fábrica si no está guardado) y el ejemplo fuera del horario', () => {
        render(<Editor start={{ number: '', text: '', greeting: true }} opts={options()} />);
        expect(screen.getByText(/Aún no guardas tu horario: usamos lunes a viernes, de 08:00 a 18:00/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Cambiar el horario' }).getAttribute('href')).toBe('/w/ws_1/ajustes#horario');
        expect(screen.getByText(/Así se ve: «Te respondemos mañana a las 8:00»/)).toBeTruthy();
    });

    it('elige el color de la marca y, sin color guardado, lleva a Tu negocio', () => {
        render(<Editor start={{ number: '', text: '' }} opts={options({ brand_color: null })} />);
        expect(screen.getByTestId('wa-swatch').getAttribute('style')).toContain('rgb(19, 128, 58)');
        fireEvent.click(screen.getByRole('radio', { name: 'Color de tu marca' }));
        expect(screen.getByRole('link', { name: 'Ponlo en Tu negocio' }).getAttribute('href')).toBe('/w/ws_1/ajustes#marca');
        expect(screen.getByTestId('wa-swatch').getAttribute('style')).toContain('rgb(79, 70, 229)');
    });

    it('enciende el texto de la ficha y muestra cómo llega', () => {
        render(<Editor start={{ number: '', text: '' }} opts={options()} />);
        fireEvent.click(screen.getByLabelText(/En la ficha de un producto/));
        expect(screen.getByText(/Así llega: «Hola, me interesa Camisa de lino azul: https:\/\/tutienda\.com\/producto»/)).toBeTruthy();
    });

    it('la vista previa pinta la píldora con el color elegido y el saludo de ejemplo', () => {
        const d = draft({ number: '573001112233', text: '', color: 'brand', greeting: true });
        const v = d.variants[0];
        if (!v) throw new Error('sin variante');
        render(<Preview kind="wa_widget" design={v.design} content={v.content} channels={[]} coupon={{} as never} quiz={null} options={options()} device="desktop" state="form" />);
        expect(screen.getByText('¿Te ayudamos? Escríbenos')).toBeTruthy();
        expect(screen.getByText('Te respondemos mañana a las 8:00')).toBeTruthy();
    });

    it('avisa de los sitios que todavía muestran el botón de antes', () => {
        render(
            <WaOldPlugin options={options({ old_sites: [{ id: 'st_1', name: 'Tienda', plugin_version: '0.1.9' }] })} siteId={null} />,
            { wrapper: ({ children }) => <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider> },
        );
        expect(screen.getByText('Actualiza el plugin a la 0.1.10 para ver el botón como lo dejas aquí')).toBeTruthy();
        expect(screen.getByText('Tienda (plugin 0.1.9)')).toBeTruthy();
    });
});
