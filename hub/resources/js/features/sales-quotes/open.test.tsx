import { act, cleanup, render } from '@testing-library/react';
import { useEffect } from 'react';
import { createMemoryRouter, RouterProvider, useLocation } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { quoteLink, targetOf, useQuoteSheet } from './open';

/* La hoja de una cotización vive en la dirección (0.92.0): se abre encima de cualquier pantalla y «Atrás» la cierra. */

let sheet: ReturnType<typeof useQuoteSheet>;
let where = '';
function Screen() {
    const now = useQuoteSheet();
    const at = useLocation();
    useEffect(() => {
        sheet = now;
        where = at.pathname + at.search;
    });
    return null;
}

function open(at: string[]) {
    const router = createMemoryRouter([{ path: '*', element: <Screen /> }], { initialEntries: at });
    render(<RouterProvider router={router} />);
    return router;
}

afterEach(cleanup);

describe('abrir y cerrar', () => {
    it('deja la pantalla de atrás como estaba, con sus filtros', async () => {
        const router = open(['/w/ws_1/leads?tab=cotizaciones&estado=all']);
        act(() => sheet.open('sqt_1', 'cobrar'));
        expect(where).toBe('/w/ws_1/leads?tab=cotizaciones&estado=all&cotizacion=sqt_1&hacer=cobrar');
        act(() => sheet.close());
        await act(() => Promise.resolve());
        expect(where).toBe('/w/ws_1/leads?tab=cotizaciones&estado=all');
        // Cerrar fue volver atrás: no queda una hoja escondida en el historial.
        expect(router.state.historyAction).toBe('POP');
    });

    it('empieza una para el chat, el lead o la persona, y cambiar de cotización no suma pasos', async () => {
        open(['/w/ws_1/bandeja/cnv_1']);
        act(() => sheet.start({ chat: 'cnv_1' }));
        expect(where).toBe('/w/ws_1/bandeja/cnv_1?cotizar=cnv_1');
        act(() => sheet.swap('sqt_2'));
        expect(where).toBe('/w/ws_1/bandeja/cnv_1?cotizacion=sqt_2');
        act(() => sheet.close());
        await act(() => Promise.resolve());
        expect(where).toBe('/w/ws_1/bandeja/cnv_1');
    });

    it('sin saber para quién, lo pregunta y sigue en el mismo paso', async () => {
        open(['/w/ws_1/hoy']);
        act(() => sheet.pick());
        expect(where).toBe('/w/ws_1/hoy?cotizar=nueva');
        act(() => sheet.picked('ct_1'));
        expect(where).toBe('/w/ws_1/hoy?cotizar=ct_1');
        act(() => sheet.close());
        await act(() => Promise.resolve());
        expect(where).toBe('/w/ws_1/hoy');
    });

    it('si se llegó con un enlace (un aviso), cerrarla no sale de la aplicación', () => {
        const router = open(['/w/ws_1/leads?tab=cotizaciones&cotizacion=sqt_1']);
        act(() => sheet.close());
        expect(where).toBe('/w/ws_1/leads?tab=cotizaciones');
        expect(router.state.historyAction).toBe('REPLACE');
    });
});

describe('la dirección', () => {
    it('dice para quién es', () => {
        expect(targetOf('cnv_1')).toEqual({ chat: 'cnv_1' });
        expect(targetOf('ld_1')).toEqual({ lead: 'ld_1' });
        expect(targetOf('ct_1')).toEqual({ contact: 'ct_1' });
        expect(targetOf('nueva')).toBeNull();
        expect(targetOf(null)).toBeNull();
    });

    it('un enlace a otra cotización quita la que estaba abierta', () => {
        expect(quoteLink({ pathname: '/w/ws_1/leads', search: '?tab=cotizaciones&cotizacion=sqt_1&hacer=cobrar' }, 'sqt_2')).toEqual({ pathname: '/w/ws_1/leads', search: 'tab=cotizaciones&cotizacion=sqt_2' });
    });
});
