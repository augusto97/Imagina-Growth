import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect, useReducer } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { useToasts } from '@/stores/toast';
import { blankLine, emptyForm, formReducer, type LineDraft, problems, type QuoteForm, totalsOf } from './form';
import { fakeHub, onPhone, show } from './harness';
import { LinesEditor } from './LinesEditor';
import { TaxFold } from './TermsFields';
import type { FoundItem } from './types';

/* Los renglones de una cotización (0.92.0): con el teclado, pegando de una hoja de cálculo y con el dedo. */

let form: QuoteForm;
/** Los renglones que se volvieron a pintar. */
let painted: string[] = [];
vi.mock('./lineParts', async (original) => {
    const real = await original<typeof import('./lineParts')>();
    return { ...real, useLineFields: (props: Parameters<typeof real.useLineFields>[0]) => { painted.push(props.line.key); return real.useLineFields(props); } };
});

function Editor({ start, currency = 'COP', point = null }: { start: QuoteForm; currency?: string; point?: { key: string; col: string } | null }) {
    const [now, edit] = useReducer(formReducer, formReducer(start, { type: 'set', patch: {} }));
    useEffect(() => {
        form = now;
    }, [now]);
    return <LinesEditor form={now} edit={edit} totals={totalsOf(now, currency)} wrong={problems(now)} server={{ fields: {}, lines: {} }} currency={currency} point={point} />;
}

const of = (lines: Partial<LineDraft>[], more: Partial<QuoteForm> = {}): QuoteForm => ({ ...emptyForm(), lines: lines.map((l) => blankLine(l)), ...more });
const item = (more: Partial<FoundItem> = {}): FoundItem => ({ kind: 'product', id: 'prd_1', name: 'Camiseta básica', option: null, price: '45000.00', was: null, from: null, image: null, in_stock: true, options: false, ...more });
const hub = (found: FoundItem[] = []) => fakeHub({ 'GET sales-quotes/items': () => ({ data: found }) });
const cell = (label: string, n: number) => screen.getByLabelText<HTMLInputElement>(`${label}, renglón ${n}`);
const text = (node: HTMLElement | undefined) => node?.textContent ?? '';
const rows = () => screen.getAllByRole('listitem').filter((li) => li.hasAttribute('data-line'));

afterEach(() => {
    cleanup();
    useToasts.setState({ toasts: [] });
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('con cincuenta renglones', () => {
    it('la lista que se abre en el último se trae a la vista, sin esconder lo que se está escribiendo', async () => {
        hub([item(), item({ id: 'prd_2', name: 'Camiseta polo' })]);
        const seen: Element[] = [];
        Element.prototype.scrollIntoView = function (this: Element) { seen.push(this); };
        try {
            const user = userEvent.setup();
            show(<Editor start={of([{ name: 'Visita', price: '1000' }, {}])} />);
            await user.type(cell('Qué es', 2), 'cami');
            const list = await screen.findByRole('listbox');
            await waitFor(() => expect(seen.some((el) => el.contains(list))).toBe(true));
            expect(seen.at(-1)).toBe(cell('Qué es', 2));
        } finally {
            Reflect.deleteProperty(Element.prototype, 'scrollIntoView');
        }
    });
    const fifty = () => of(Array.from({ length: 50 }, (_, i) => ({ key: `r${i + 1}`, name: `Renglón ${i + 1}`, price: '1000' })));

    it.each([['en el computador', false], ['en el celular', true]])('escribir en uno no vuelve a pintar los demás, %s', async (_, phone) => {
        if (phone) onPhone();
        hub();
        const user = userEvent.setup();
        show(<Editor start={fifty()} />);
        if (phone) await user.click(within(rows()[1] as HTMLElement).getByRole('button', { name: /Renglón 2/ }));
        await user.click(await screen.findByLabelText(phone ? 'Precio' : 'Precio, renglón 2'));
        painted = [];
        await user.keyboard('57');
        expect(form.lines[1]?.price).toBe('57');
        expect(new Set(painted)).toEqual(new Set(['r2']));
    });
});

describe('con el teclado', () => {
    it('se llenan dos renglones sin tocar el mouse: Enter agrega el siguiente', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(cell('Qué es', 1));
        await user.keyboard('Visita técnica');
        await user.tab();
        expect(cell('Cantidad', 1)).toHaveFocus();
        await user.clear(cell('Cantidad', 1));
        await user.keyboard('2,5');
        await user.tab();
        await user.keyboard('hora');
        await user.tab();
        await user.keyboard('$ 1.250.000{Enter}');
        await waitFor(() => expect(cell('Qué es', 2)).toHaveFocus());
        expect(form.lines[0]).toMatchObject({ name: 'Visita técnica', quantity: '2.5', unit: 'hora', price: '1250000' });
        // Al salir, cada número con el formato del país y lo que suma.
        expect(cell('Cantidad', 1)).toHaveValue('2,5');
        expect(cell('Precio', 1)).toHaveValue('1.250.000');
        expect(text(rows()[0])).toContain('$3.125.000');
        // En el último vacío, Enter no deja una fila de renglones en blanco.
        await user.keyboard('{Enter}{Enter}');
        expect(rows()).toHaveLength(2);
    });

    it('quien escribe rápido no pierde el foco cuando el renglón nuevo termina de salir', async () => {
        hub();
        const user = userEvent.setup({ delay: null });
        show(<Editor start={of([{ name: 'Uno', price: '1000' }, { name: 'Dos', price: '2000' }])} />);
        await user.click(cell('Precio', 1));
        // De un renglón a otro que ya está, lo que se escribe enseguida cae en el siguiente.
        await user.keyboard('{Enter} más');
        expect(form.lines[1]?.name).toBe('Dos más');
        await user.click(cell('Precio', 2));
        await user.keyboard('{Enter}Tres');
        await user.tab();
        expect(cell('Cantidad', 3)).toHaveFocus();
        await new Promise((r) => setTimeout(r, 60));
        expect(cell('Cantidad', 3)).toHaveFocus();
    });

    it('las flechas suben y bajan por la misma columna y con Alt mueven el renglón', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno', price: '1000' }, { name: 'Dos', price: '2000' }, { name: 'Tres', price: '3000' }])} />);
        await user.click(cell('Precio', 1));
        await user.keyboard('{ArrowDown}');
        await waitFor(() => expect(cell('Precio', 2)).toHaveFocus());
        await user.keyboard('{Alt>}{ArrowUp}{/Alt}');
        expect(form.lines.map((l) => l.name)).toEqual(['Dos', 'Uno', 'Tres']);
        expect(screen.getByText('Quedó en el lugar 1 de 3')).toBeInTheDocument();
        await waitFor(() => expect(cell('Precio', 1)).toHaveFocus());
        expect(cell('Precio', 1)).toHaveValue('2000');
    });

    it('borrar en uno vacío lo quita y sigue en el de arriba; quitar uno escrito se puede deshacer', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno', price: '1000' }, {}])} />);
        await user.click(cell('Qué es', 2));
        await user.keyboard('{Backspace}');
        await waitFor(() => expect(cell('Qué es', 1)).toHaveFocus());
        expect(rows()).toHaveLength(1);
        await user.click(screen.getByRole('button', { name: 'Más del renglón 1' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Quitar' }));
        // Siempre queda uno donde escribir.
        expect(form.lines).toHaveLength(1);
        expect(form.lines[0]?.name).toBe('');
        const undo = useToasts.getState().toasts.at(-1);
        expect(undo?.title).toBe('Quitaste «Uno»');
        undo?.action?.onClick();
        await waitFor(() => expect(form.lines.map((l) => l.name)).toEqual(['Uno']));
    });
});

describe('pegar de una hoja de cálculo', () => {
    it('cada fila es un renglón, con los precios como los escribe el país', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(cell('Qué es', 1));
        await user.paste('Camisa\t2\t$ 45.000\nPantalón\t1,5\t80.000,50\n');
        expect(form.lines.map((l) => [l.name, l.quantity, l.price])).toEqual([['Camisa', '2', '45000'], ['Pantalón', '1.5', '80000.5']]);
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('2 renglones agregados');
    });

    it('lo pegado se quita de una vez con «Deshacer»', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno', price: '1000' }, {}])} />);
        await user.click(cell('Qué es', 2));
        await user.paste('Camisa\t2\t45.000\nPantalón\t1\t80.000\nCorrea\t1\t30.000');
        expect(form.lines.map((l) => l.name)).toEqual(['Uno', 'Camisa', 'Pantalón', 'Correa']);
        useToasts.getState().toasts.at(-1)?.action?.onClick();
        await waitFor(() => expect(form.lines.map((l) => l.name)).toEqual(['Uno']));
    });

    it('cincuenta de una vez, y desde el cien avisa que no caben', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(cell('Qué es', 1));
        const many = (n: number) => Array.from({ length: n }, (_, i) => `Pieza ${i + 1}\t2\t1.000`).join('\n');
        await user.paste(many(50));
        expect(rows()).toHaveLength(50);
        expect(totalsOf(form, 'COP').total).toBe('100000.00');
        await user.click(cell('Qué es', 50));
        await user.paste(many(60));
        expect(form.lines).toHaveLength(100);
        expect(useToasts.getState().toasts.at(-1)).toMatchObject({ title: '50 renglones agregados', description: 'Una cotización lleva hasta 100 renglones.' });
    });

    it('un texto normal se pega como siempre, y uno con precio se reparte', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(cell('Qué es', 1));
        await user.paste('Mantenimiento general');
        expect(form.lines[0]).toMatchObject({ name: 'Mantenimiento general', price: '' });
        await user.clear(cell('Qué es', 1));
        await user.paste('2 x Camiseta - $45.000');
        expect(form.lines[0]).toMatchObject({ name: 'Camiseta', quantity: '2', price: '45000' });
    });
});

describe('lo que hay que mirar', () => {
    it('un descuento mayor que el precio deja el renglón en cero y lo dice', () => {
        hub();
        show(<Editor start={of([{ name: 'Uno', price: '10000', discount: '15000', discount_type: 'amount' }])} />);
        expect(text(rows()[0])).toContain('El descuento es mayor que el precio: este renglón queda en cero.');
        expect(text(rows()[0])).toContain('$0');
    });

    it('un producto que cambió de precio ofrece el de hoy; uno que ya no está, lo dice', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Lámpara', price: '100000', now: '120000', moved: true, product_id: 'prd_1' }, { name: 'Mesa', price: '50000', gone: true, product_id: 'prd_2' }])} />);
        expect(text(rows()[0])).toContain('Hoy cuesta $120.000.');
        expect(text(rows()[1])).toContain('Ya no está en tu catálogo. Revisa si todavía lo vendes.');
        await user.click(screen.getByRole('button', { name: 'Usar ese precio' }));
        expect(form.lines[0]?.price).toBe('120000');
        expect(screen.queryByText(/Hoy cuesta/)).toBeNull();
    });

    it('sin precio no se señala mientras se escribe; al quererla mandar sí, y el campo recibe el foco', async () => {
        hub();
        const start = of([{ name: 'Uno', price: '1000' }, { name: 'Dos' }]);
        const first = show(<Editor start={start} />);
        expect(screen.queryByText('Falta el precio.')).toBeNull();
        first.unmount();
        show(<Editor start={start} point={{ key: start.lines[1]?.key ?? '', col: 'price' }} />);
        expect(screen.getByText('Falta el precio.')).toBeInTheDocument();
        await waitFor(() => expect(cell('Precio', 2)).toHaveFocus());
    });

    it('un renglón puede no llevar impuesto', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno', price: '100000' }, { name: 'Dos', price: '100000' }], { taxes: 'added', tax_rate: '19' })} />);
        expect(totalsOf(form, 'COP').total).toBe('238000.00');
        await user.click(screen.getByRole('button', { name: 'Más del renglón 2' }));
        expect(await screen.findByRole('menuitem', { name: 'El de la cotización (19 %)' })).toBeInTheDocument();
        await user.click(screen.getByRole('menuitem', { name: 'No lleva' }));
        expect(totalsOf(form, 'COP')).toMatchObject({ total: '219000.00', tax: '19000.00' });
        expect(text(rows()[1])).toContain('Sin impuesto');
        // Y otro porcentaje se escribe ahí mismo.
        await user.click(screen.getByRole('button', { name: 'Más del renglón 2' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Otro porcentaje' }));
        await waitFor(() => expect(cell('Impuesto', 2)).toHaveFocus());
        await user.keyboard('5');
        expect(totalsOf(form, 'COP').tax).toBe('24000.00');
    });

    it('un número que no se entiende se queda como se escribió, con su error', async () => {
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno', price: '1000' }])} />);
        await user.clear(cell('Precio', 1));
        await user.type(cell('Precio', 1), 'por definir');
        await user.tab();
        expect(cell('Precio', 1)).toHaveValue('por definir');
        expect(cell('Precio', 1)).toBeInvalid();
        expect(screen.getByText('Escribe el precio en números.')).toBeInTheDocument();
    });
});

describe('los impuestos', () => {
    function Taxes({ start }: { start: QuoteForm }) {
        const [now, edit] = useReducer(formReducer, start);
        useEffect(() => {
            form = now;
        }, [now]);
        return <TaxFold form={now} edit={edit} wrong={problems(now)} server={{ fields: {}, lines: {} }} />;
    }

    it('se abren si falta el porcentaje y no se cierran solos al escribirlo', async () => {
        const user = userEvent.setup();
        show(<Taxes start={of([{ name: 'Uno', price: '1000' }], { taxes: 'none', tax_rate: '' })} />);
        const fold = screen.getByText('Impuestos').closest('details');
        expect(fold).not.toHaveAttribute('open');
        fireEvent.click(within(fold as HTMLElement).getByLabelText(/Se suman aparte/));
        expect(fold).toHaveAttribute('open');
        await user.type(screen.getByLabelText('Porcentaje'), '19');
        expect(form.tax_rate).toBe('19');
        expect(fold).toHaveAttribute('open');
    });
});

describe('del catálogo', () => {
    it('se busca al escribir y se elige con las flechas; lo que sigue es la cantidad', async () => {
        const api = hub([item(), item({ id: 'svc_1', kind: 'service', name: 'Camino guiado', price: '80000.00' })]);
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(cell('Qué es', 1));
        await user.keyboard('cam');
        const list = await screen.findByRole('listbox', { name: 'Productos y servicios' });
        await waitFor(() => expect(list).not.toHaveAttribute('aria-busy'));
        expect(api.calls.at(-1)?.query.get('q')).toBe('cam');
        expect(screen.getAllByRole('option')).toHaveLength(2);
        await user.keyboard('{ArrowDown}{Enter}');
        await waitFor(() => expect(cell('Cantidad', 1)).toHaveFocus());
        expect(form.lines[0]).toMatchObject({ name: 'Camino guiado', price: '80000', source: 'service', service_id: 'svc_1', product_id: null });
        expect(rows()).toHaveLength(1);
    });

    it('Enter sin elegir nada se queda con lo escrito', async () => {
        hub([item()]);
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(cell('Qué es', 1));
        await user.keyboard('Cambio de aceite');
        await screen.findAllByRole('option');
        await user.keyboard('{Enter}');
        expect(form.lines[0]).toMatchObject({ name: 'Cambio de aceite', source: 'hand', product_id: null });
        await waitFor(() => expect(cell('Qué es', 2)).toHaveFocus());
    });

    it('lo que empieza como lo escrito llega resaltado: Enter lo elige y con Tab se queda lo escrito', async () => {
        hub([item({ name: 'Cámara de seguridad' }), item({ id: 'prd_9', name: 'Soporte para cámara' })]);
        const user = userEvent.setup();
        show(<Editor start={of([{}, {}])} />);
        await user.click(cell('Qué es', 1));
        await user.keyboard('camara de');
        expect(await screen.findByRole('option', { selected: true })).toHaveTextContent('Cámara de seguridad');
        await user.tab();
        expect(form.lines[0]).toMatchObject({ name: 'camara de', product_id: null });
        await user.click(cell('Qué es', 2));
        await user.keyboard('camara de');
        await screen.findByRole('option', { selected: true });
        await user.keyboard('{Enter}');
        expect(form.lines[1]).toMatchObject({ name: 'Cámara de seguridad', product_id: 'prd_1' });
        await waitFor(() => expect(cell('Cantidad', 2)).toHaveFocus());
    });

    it('la cantidad y el precio llegan elegidos: escribir enseguida los reemplaza, no los alarga', async () => {
        hub([item()]);
        const user = userEvent.setup({ delay: null });
        show(<Editor start={of([{}, { name: 'Dos', price: '20000' }])} />);
        await user.click(cell('Qué es', 1));
        await user.keyboard('camiseta');
        await screen.findByRole('option', { selected: true });
        await user.keyboard('{Enter}12');
        expect(form.lines[0]).toMatchObject({ name: 'Camiseta básica', quantity: '12' });
        await user.click(cell('Precio', 1));
        await user.keyboard('{ArrowDown}35000');
        expect(form.lines[1]?.price).toBe('35000');
    });

    it('con variaciones pregunta cuál en la misma lista', async () => {
        const api = fakeHub({
            'GET sales-quotes/items': () => ({ data: [item({ options: true, price: null, from: '45000.00' })] }),
            'GET sales-quotes/items/prd_1/options': () => ({ data: [item({ id: 'prd_2', option: 'Roja, M', price: '47000.00' }), item({ id: 'prd_3', option: 'Azul, L', price: '49000.00', in_stock: false })] }),
        });
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(cell('Qué es', 1));
        await user.keyboard('cami');
        const [found] = await screen.findAllByRole('option');
        expect(text(found)).toContain('Desde $45.000');
        await user.click(found as HTMLElement);
        expect(await screen.findByRole('listbox', { name: '¿Cuál Camiseta básica?' })).toBeInTheDocument();
        const blue = await screen.findByRole('option', { name: /Azul, L/ });
        expect(text(blue)).toContain('Sin existencias');
        // Ya se preguntó cuál: la primera llega resaltada.
        expect(screen.getByRole('option', { selected: true })).toHaveTextContent('Roja, M');
        await user.click(blue);
        expect(form.lines[0]).toMatchObject({ name: 'Camiseta básica - Azul, L', price: '49000', product_id: 'prd_3' });
        expect(api.of('GET sales-quotes/items/prd_1/options')).toHaveLength(1);
    });
});

describe('en el celular', () => {
    it('cada renglón se abre abajo; «Otro renglón» sigue sin cerrar y uno que no se escribió no queda', async () => {
        onPhone();
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([])} />);
        await user.click(screen.getByRole('button', { name: 'Agregar renglón' }));
        const sheet = () => within(screen.getByRole('dialog'));
        expect(await screen.findByRole('dialog', { name: 'Renglón 1 de 1' })).toBeInTheDocument();
        await waitFor(() => expect(sheet().getByLabelText('Qué es')).toHaveFocus());
        await user.keyboard('Pintura blanca');
        await user.type(sheet().getByLabelText('Precio'), '85.500');
        await user.click(sheet().getByRole('button', { name: 'Uno más' }));
        expect(text(screen.getByRole('dialog'))).toContain('$171.000');
        await user.click(sheet().getByRole('button', { name: 'Otro renglón' }));
        expect(await screen.findByRole('dialog', { name: 'Renglón 2 de 2' })).toBeInTheDocument();
        await user.click(sheet().getByRole('button', { name: 'Listo' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(form.lines.map((l) => [l.name, l.quantity, l.price])).toEqual([['Pintura blanca', '2', '85500']]);
        // De un vistazo: cuánto, a cómo y cuánto suma.
        expect(text(screen.getByRole('button', { name: /Pintura blanca/ }))).toContain('2 × $85.500');
    });

    it('encima de la hoja de la cotización, el foco también llega al nombre del renglón nuevo', async () => {
        onPhone();
        hub();
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(
            <Sheet open>
                <SheetContent aria-describedby={undefined}>
                    <SheetTitle>Cotización</SheetTitle>
                    <Editor start={of([{ name: 'Uno', price: '1000' }])} />
                </SheetContent>
            </Sheet>,
        );
        await user.click(screen.getByRole('button', { name: 'Agregar renglón' }));
        const sheet = await screen.findByRole('dialog', { name: 'Renglón 2 de 2' });
        await waitFor(() => expect(within(sheet).getByLabelText('Qué es')).toHaveFocus());
        // Uno que ya está escrito se mira primero: el teclado del celular no tapa nada hasta tocar un campo.
        await user.click(within(sheet).getByRole('button', { name: 'Listo' }));
        await user.click(await screen.findByRole('button', { name: /Uno/ }));
        const other = await screen.findByRole('dialog', { name: 'Renglón 1 de 1' });
        await waitFor(() => expect(other.contains(document.activeElement)).toBe(true));
        expect(within(other).getByLabelText('Qué es')).not.toHaveFocus();
    });

    it('lo que falta se ve en la tarjeta y al quererla mandar se abre ese renglón', async () => {
        onPhone();
        hub();
        const start = of([{ name: 'Uno', price: '1000' }, { name: 'Dos', hint: 'missing' }]);
        const first = show(<Editor start={start} />);
        expect(screen.getByRole('button', { name: /Dos/ })).toHaveAccessibleDescription('No está en tu catálogo: escribe su precio.');
        first.unmount();
        show(<Editor start={start} point={{ key: start.lines[1]?.key ?? '', col: 'price' }} />);
        expect(await screen.findByRole('dialog', { name: 'Renglón 2 de 2' })).toBeInTheDocument();
    });

    it('lo que hay que mirar en un número se dice junto a los números, y lo del producto junto a su nombre', async () => {
        onPhone();
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno', price: '99999999999' }, { name: 'Dos', price: '1000', product_id: 'prd_1', gone: true }])} />);
        await user.click(within(rows()[0] as HTMLElement).getByRole('button', { name: /Uno/ }));
        expect(await screen.findByLabelText('Precio')).toHaveAccessibleDescription('Es un número demasiado grande.');
        expect(screen.getByLabelText('Qué es')).not.toHaveAccessibleDescription();
        await user.click(screen.getByRole('button', { name: 'Listo' }));
        await user.click(within(rows()[1] as HTMLElement).getByRole('button', { name: /Dos/ }));
        await waitFor(() => expect(screen.getByLabelText('Qué es')).toHaveAccessibleDescription('Ya no está en tu catálogo. Revisa si todavía lo vendes.'));
        expect(screen.getByLabelText('Precio')).not.toHaveAccessibleDescription();
    });

    it('al quererla mandar se completan los precios que faltan uno tras otro, sin volver a la lista', async () => {
        onPhone();
        hub();
        const user = userEvent.setup();
        const start = of([{ name: 'Uno' }, { name: 'Dos', price: '1000' }, { name: 'Tres', hint: 'missing' }]);
        show(<Editor start={start} point={{ key: start.lines[0]?.key ?? '', col: 'price' }} />);
        const sheet = () => within(screen.getByRole('dialog'));
        expect(await screen.findByRole('dialog', { name: 'Renglón 1 de 3' })).toBeInTheDocument();
        await waitFor(() => expect(sheet().getByLabelText('Precio')).toHaveFocus());
        await user.keyboard('5000');
        expect(sheet().queryByRole('button', { name: 'Listo' })).toBeNull();
        await user.click(sheet().getByRole('button', { name: 'Siguiente' }));
        expect(await screen.findByRole('dialog', { name: 'Renglón 3 de 3' })).toBeInTheDocument();
        await waitFor(() => expect(sheet().getByLabelText('Precio')).toHaveFocus());
        expect(sheet().getByRole('button', { name: 'Listo' })).toBeInTheDocument();
        // La tecla de abajo a la derecha hace lo mismo que el botón.
        await user.keyboard('7000{Enter}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(form.lines.map((l) => l.price)).toEqual(['5000', '1000', '7000']);
    });

    it('tocar uno sin precio llega a su precio, y la tecla «Siguiente» del nombre también', async () => {
        onPhone();
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno' }, { name: 'Dos' }])} />);
        const sheet = () => within(screen.getByRole('dialog'));
        await user.click(screen.getByRole('button', { name: /Uno/ }));
        await waitFor(() => expect(sheet().getByLabelText('Precio')).toHaveFocus());
        // Se abrió para mirar ese: «Listo» la cierra aunque a otro también le falte.
        await user.click(sheet().getByRole('button', { name: 'Otro renglón' }));
        await waitFor(() => expect(sheet().getByLabelText('Qué es')).toHaveFocus());
        await user.keyboard('Tres{Enter}');
        expect(sheet().getByLabelText('Precio')).toHaveFocus();
        await user.keyboard('900{Enter}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(form.lines.map((l) => [l.name, l.price])).toEqual([['Uno', ''], ['Tres', '900'], ['Dos', '']]);
    });

    it('se sube, se baja o se quita sin arrastrar', async () => {
        onPhone();
        hub();
        const user = userEvent.setup();
        show(<Editor start={of([{ name: 'Uno', price: '1000' }, { name: 'Dos', price: '2000' }])} />);
        await user.click(screen.getByRole('button', { name: /Dos/ }));
        await user.click(await screen.findByRole('button', { name: 'Más del renglón 2' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Subir' }));
        expect(form.lines.map((l) => l.name)).toEqual(['Dos', 'Uno']);
        fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });
});
