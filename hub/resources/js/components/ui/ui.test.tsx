import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { act } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { LockedPage } from '@/components/layout/LockedPage';
import { locate, SECTIONS } from '@/components/layout/nav';
import { PageContext } from '@/components/layout/pageContext';
import { avatarToneIndex, initialsOf } from './avatar';
import { checklistProgress, withCurrentStep } from './checklist';
import { Chip, ChipGroup } from './chip';
import { ChoiceCard } from './choice-card';
import { ConfirmDialog } from './confirm-dialog';
import { CopyFallback, useCopyFallback } from './copy-fallback';
import { CopyButton, CopyField } from './copy-field';
import { DeviceFrame } from './device-frame';
import { EmptyState } from './empty-state';
import { HScroll } from './hscroll';
import { ILLUSTRATION_NAMES } from './illustrations';
import { buttonVariants } from './button';
import { Checkbox, fieldClass, Input, Select, Textarea } from './input';
import { PageHeader } from './page-header';
import { SegmentedControl } from './segmented';
import { changeTone, sparklinePoints, StatCard, StatList, StatRow } from './stat-card';
import { Switch } from './switch';
import { Tabs, TabsList, TabsTrigger } from './tabs';
import { isTruncated, Tooltip, TooltipProvider } from './tooltip';

afterEach(cleanup);

describe('Checklist', () => {
    it('cuenta los pasos listos y dice cuál sigue (un bloqueado cuenta como pendiente)', () => {
        expect(checklistProgress([{ status: 'done' }, { status: 'todo' }, { status: 'blocked' }])).toEqual({ done: 1, total: 3, ratio: 1 / 3, next: 1, complete: false });
        expect(checklistProgress([{ status: 'done' }, { status: 'done' }])).toMatchObject({ next: -1, complete: true, ratio: 1 });
        expect(checklistProgress([{ status: 'todo' }, { status: 'current' }])).toMatchObject({ next: 1 });
        expect(checklistProgress([])).toMatchObject({ total: 0, ratio: 0, complete: false });
    });

    it('marca como actual el primer pendiente cuando nadie lo hizo', () => {
        expect(withCurrentStep([{ status: 'done' }, { status: 'todo' }, { status: 'todo' }]).map((s) => s.status)).toEqual(['done', 'current', 'todo']);
        expect(withCurrentStep([{ status: 'todo' }, { status: 'current' }]).map((s) => s.status)).toEqual(['todo', 'current']);
    });
});

describe('StatCard', () => {
    it('el tono de la variación depende de hacia dónde es bueno moverse', () => {
        expect(changeTone(0.12)).toBe('good');
        expect(changeTone(-0.12)).toBe('bad');
        expect(changeTone(0.12, 'down')).toBe('bad');
        expect(changeTone(0.001)).toBe('flat');
        expect(changeTone(0.3, 'neutral')).toBe('flat');
        expect(changeTone(null)).toBeNull();
        expect(changeTone(Number.NaN)).toBeNull();
    });

    it('la minigráfica cabe en su lienzo y una serie plana queda en el medio', () => {
        const points = sparklinePoints([1, 5, 3], 96, 28);
        expect(points).toHaveLength(3);
        expect(points[0]?.[0]).toBe(2);
        expect(points[2]?.[0]).toBe(94);
        expect(points[1]?.[1]).toBe(2);
        expect(points[0]?.[1]).toBe(26);
        expect(sparklinePoints([4, 4]).every(([, y]) => y === 14)).toBe(true);
        expect(sparklinePoints([null, undefined, 2])).toHaveLength(3);
        expect(sparklinePoints([])).toEqual([]);
    });

    it('el texto de apoyo va en una línea; con hintLines={2} baja a dos antes de cortarse (0.59.0)', () => {
        render(
            <>
                <StatCard label="Chats sin cerrar" value="4" hint="Con intención de compra y sin escribir hace más de 24 horas." />
                <StatCard label="Recuperado" value="$0" hint="Cuando les escribas desde aquí, verás cuántos volvieron a comprar." hintLines={2} />
            </>,
        );
        expect(screen.getByText(/^Con intención de compra/)).toHaveClass('igr:truncate');
        expect(screen.getByText(/^Cuando les escribas/)).toHaveClass('igr:line-clamp-2');
        expect(screen.getByText(/^Cuando les escribas/)).not.toHaveClass('igr:truncate');
    });
});

describe('StatList', () => {
    it('una fila por cifra con su nombre, la cifra y la variación en texto', () => {
        render(
            <StatList label="Cifras del periodo">
                <StatRow label="Ventas" value="$ 143 M" change={-0.198} changeLabel="-19,8 %" />
                <StatRow label="Pedidos" value="273" />
            </StatList>,
        );
        const list = screen.getByRole('list', { name: 'Cifras del periodo' });
        const rows = within(list).getAllByRole('listitem');
        expect(rows).toHaveLength(2);
        expect(within(rows[0] as HTMLElement).getByText('$ 143 M')).toBeInTheDocument();
        expect(within(rows[0] as HTMLElement).getByText('-19,8 %')).toHaveClass('igr:text-destructive');
        expect(within(rows[1] as HTMLElement).queryByText('-19,8 %')).not.toBeInTheDocument();
    });
});

function withPage(path: string, children: React.ReactNode) {
    const base = '/w/ws_1';
    const loc = locate(SECTIONS, path, base);
    return (
        <MemoryRouter initialEntries={[path]}>
            <PageContext.Provider value={loc ? { ...loc, base } : null}>{children}</PageContext.Provider>
        </MemoryRouter>
    );
}

describe('PageHeader v2', () => {
    it('lleva la miga de la sección y, en un detalle, la de la entrada', () => {
        render(withPage('/w/ws_1/contactos/ct_1', <PageHeader title="Laura Gómez" description="Cliente desde 2024" />));
        const crumbs = screen.getByRole('navigation', { name: 'Ubicación' });
        expect(within(crumbs).getByRole('link', { name: 'Clientes' })).toHaveAttribute('href', '/w/ws_1/clientes');
        expect(within(crumbs).getByRole('link', { name: 'Personas' })).toHaveAttribute('href', '/w/ws_1/contactos');
        expect(screen.getByRole('heading', { level: 1, name: 'Laura Gómez' })).toBeInTheDocument();
    });

    it('sin miga en la página de entrada de la sección, en Inicio y cuando se pide', () => {
        const { unmount } = render(withPage('/w/ws_1/clientes', <PageHeader title="Clientes" />));
        expect(screen.queryByRole('navigation', { name: 'Ubicación' })).not.toBeInTheDocument();
        unmount();
        render(withPage('/w/ws_1/segmentos', <PageHeader title="Grupos" breadcrumb={false} />));
        expect(screen.queryByRole('navigation', { name: 'Ubicación' })).not.toBeInTheDocument();
    });

    it('la descripción se lee completa, también en el celular (0.84.0)', () => {
        render(withPage('/w/ws_1/tableros', <PageHeader title="Tableros" description="Arma tus propios tableros con las columnas que quieras y mueve a cada persona según en qué va." />));
        expect(screen.getByText(/^Arma tus propios tableros/).className).not.toMatch(/line-clamp|truncate/);
    });

    it('en el celular, si las acciones bajan de línea, van después de la descripción, también si faltan décimas de píxel', () => {
        let row = 186.2;
        const wide = vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockImplementation(() => Math.round(row));
        const screenWidth = vi.spyOn(Element.prototype, 'clientWidth', 'get').mockReturnValue(358);
        const box = vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ width: row }) as DOMRect);
        const header = () => withPage('/w/ws_1/ventas-sin-cerrar', <PageHeader title="Ventas sin cerrar" description="Chats en los que alguien quería comprar." actions={<button type="button">30 días</button>} />);
        const place = () => ({
            description: /igr:order-(\d)/.exec(screen.getByText(/^Chats en los que/).className)?.[1],
            actions: /igr:max-sm:order-(\d)/.exec(screen.getByRole('button', { name: '30 días' }).parentElement?.className ?? '')?.[1],
        });
        const { unmount } = render(header());
        // El título pide 160 px y el espacio 12: 186,2 no caben en 358 aunque redondeados sí parecían caber.
        expect(place()).toEqual({ description: '3', actions: '4' });
        unmount();
        row = 120;
        render(header());
        expect(place()).toEqual({ description: '4', actions: '3' });
        for (const spy of [wide, screenWidth, box]) spy.mockRestore();
    });
});

describe('bloqueos que enseñan', () => {
    const section = SECTIONS.find((s) => s.key === 'strategies');
    const item = section?.items.find((i) => i.key === 'loyalty');

    it('sin la web conectada dice qué hace, qué falta y lleva a conectarla', () => {
        if (!section || !item) {
            throw new Error('nav');
        }
        render(withPage('/w/ws_1/fidelizacion', <LockedPage section={section} item={item} lock={{ kind: 'site', state: 'none' }} base="/w/ws_1" abilities={['manageSites']} />));
        expect(screen.getByRole('heading', { level: 2, name: 'Conecta tu web para usar Puntos y recompensas' })).toBeInTheDocument();
        expect(screen.getByText('Qué hace falta')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Conectar tu web/ })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=web&conectar=1');
    });

    it('fuera del plan nombra el plan; sin permiso, dice a quién pedírselo', () => {
        if (!section || !item) {
            throw new Error('nav');
        }
        render(
            withPage(
                '/w/ws_1/fidelizacion',
                <LockedPage section={section} item={item} lock={{ kind: 'plan', module: 'loyalty', plan: 'Tienda · Crece' }} base="/w/ws_1" abilities={['viewDashboards']} />,
            ),
        );
        expect(screen.getByText('Disponible en el plan Tienda · Crece')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Ver planes/ })).not.toBeInTheDocument();
        expect(screen.getByText('Pídele a quien administra la cuenta que cambie el plan.')).toBeInTheDocument();
    });
});

describe('EmptyState v2', () => {
    it('cada ilustración se dibuja y es decorativa', () => {
        for (const name of ILLUSTRATION_NAMES) {
            const { container, unmount } = render(<EmptyState illustration={name} title={name} />);
            const svg = container.querySelector('svg');
            expect(svg, name).not.toBeNull();
            expect(svg).toHaveAttribute('aria-hidden', 'true');
            expect(svg?.childElementCount, name).toBeGreaterThan(2);
            unmount();
        }
    });

    it('muestra «Cómo funciona» con sus pasos numerados', () => {
        render(<EmptyState illustration="messages" title="Activa tu primera automatización" steps={['Elige una', 'Revisa el mensaje', 'Actívala']} />);
        expect(screen.getByText('Cómo funciona')).toBeInTheDocument();
        expect(screen.getAllByRole('listitem')).toHaveLength(3);
    });
});

describe('CopyField y CopyButton', () => {
    it('copia el valor y lo confirma para el lector de pantalla', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
        render(<CopyField label="Enlace" value="https://growth.imagina.cloud/p/sonrisa" />);
        expect(screen.getByLabelText('Enlace')).toHaveValue('https://growth.imagina.cloud/p/sonrisa');
        fireEvent.click(screen.getByRole('button', { name: 'Copiar enlace' }));
        expect(writeText).toHaveBeenCalledWith('https://growth.imagina.cloud/p/sonrisa');
        expect(await screen.findByText('Copiado')).toBeInTheDocument();
    });

    it('si el navegador no deja copiar, no dice «Copiado»: muestra el texto seleccionado y cómo copiarlo (0.81.0)', async () => {
        for (const clipboard of [undefined, { writeText: vi.fn().mockRejectedValue(new Error('NotAllowedError')) }]) {
            Object.defineProperty(navigator, 'clipboard', { value: clipboard, configurable: true });
            const onCopied = vi.fn();
            render(
                <>
                    <CopyButton value="igr_clave_123" onCopied={onCopied}>
                        Copiar la clave
                    </CopyButton>
                    <CopyFallback />
                </>,
            );
            fireEvent.click(screen.getByRole('button', { name: /Copiar la clave/ }));
            const dialog = await screen.findByRole('dialog', { name: 'Cópialo a mano' });
            const box = within(dialog).getByLabelText<HTMLTextAreaElement>('Texto para copiar');
            expect(box.value).toBe('igr_clave_123');
            await waitFor(() => expect([box.selectionStart, box.selectionEnd]).toEqual([0, 13]));
            expect(within(dialog).getByText(/Tu navegador no dejó copiarlo/)).toBeInTheDocument();
            expect(screen.queryByText('Copiado')).toBeNull();
            expect(onCopied).not.toHaveBeenCalled();
            useCopyFallback.getState().close();
            cleanup();
        }
    });

    it('con texto, el botón dice lo que copia', () => {
        render(<CopyButton value="ABC">Copiar el código</CopyButton>);
        expect(screen.getByRole('button', { name: /Copiar el código/ })).toBeInTheDocument();
    });
});

describe('SegmentedControl', () => {
    const options = [
        { value: 'desktop', label: 'Escritorio' },
        { value: 'mobile', label: 'Celular' },
    ] as const;

    it('es un grupo de radio: la opción elegida es la única que recibe el foco con Tab', () => {
        const onChange = vi.fn();
        render(<SegmentedControl label="Vista previa en" value="desktop" onChange={onChange} options={options} />);
        const group = screen.getByRole('radiogroup', { name: 'Vista previa en' });
        const [desk, mobile] = within(group).getAllByRole('radio');
        expect(desk).toHaveAttribute('aria-checked', 'true');
        expect(desk).toHaveAttribute('tabindex', '0');
        expect(mobile).toHaveAttribute('tabindex', '-1');
        if (mobile) fireEvent.click(mobile);
        expect(onChange).toHaveBeenCalledWith('mobile');
    });

    it('las flechas cambian de opción y dan la vuelta', () => {
        const onChange = vi.fn();
        render(<SegmentedControl label="Vista previa en" value="desktop" onChange={onChange} options={options} />);
        const desk = screen.getByRole('radio', { name: 'Escritorio' });
        fireEvent.keyDown(desk, { key: 'ArrowLeft' });
        expect(onChange).toHaveBeenLastCalledWith('mobile');
        expect(screen.getByRole('radio', { name: 'Celular' })).toHaveFocus();
        onChange.mockClear();
        fireEvent.keyDown(desk, { key: 'Enter' });
        expect(onChange).not.toHaveBeenCalled();
    });
});

describe('DeviceFrame', () => {
    it('la vista previa es una región con nombre que se recorre con el teclado', () => {
        render(
            <DeviceFrame device="mobile" label="Vista previa de la página">
                <p>Hola</p>
            </DeviceFrame>,
        );
        const region = screen.getByRole('region', { name: 'Vista previa de la página' });
        expect(region).toHaveAttribute('tabindex', '0');
        expect(within(region).getByText('Hola')).toBeInTheDocument();
    });
});

describe('ConfirmDialog', () => {
    it('pregunta por la acción, el foco empieza en Cancelar y el botón repite la acción', () => {
        const onConfirm = vi.fn();
        render(<ConfirmDialog open onOpenChange={() => undefined} title="¿Archivar la página?" description="El enlace deja de funcionar." confirmLabel="Archivar" tone="danger" onConfirm={onConfirm} />);
        const dialog = screen.getByRole('alertdialog', { name: '¿Archivar la página?' });
        expect(within(dialog).getByRole('button', { name: 'Cancelar' })).toHaveFocus();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Archivar' }));
        expect(onConfirm).toHaveBeenCalledOnce();
    });
});

describe('Avatar, Chip, SegmentedControl y Checkbox (frente de Clientes)', () => {
    it('las iniciales toman la primera y la última palabra; el tono es estable', () => {
        expect(initialsOf('Ana María Ruiz')).toBe('AR');
        expect(initialsOf('  óscar ')).toBe('Ó');
        expect(initialsOf('')).toBe('·');
        expect(initialsOf(null)).toBe('·');
        expect(avatarToneIndex('ct_01')).toBe(avatarToneIndex('ct_01'));
        expect(avatarToneIndex('')).toBe(0);
    });

    it('el chip dice si está prendido y muestra su conteo', () => {
        render(
            <ChipGroup label="Filtrar">
                <Chip pressed count={3}>
                    Citas
                </Chip>
                <Chip pressed={false}>Pedidos</Chip>
            </ChipGroup>,
        );
        expect(screen.getByRole('group', { name: 'Filtrar' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Citas/ })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Pedidos' })).toHaveAttribute('aria-pressed', 'false');
        expect(screen.getByText('3')).toBeInTheDocument();
    });

    it('el control segmentado marca la opción elegida', () => {
        render(
            <SegmentedControl
                label="Vista"
                value="week"
                onChange={() => undefined}
                options={[
                    { value: 'day', label: 'Día' },
                    { value: 'week', label: 'Semana' },
                ]}
            />,
        );
        expect(screen.getByRole('radiogroup', { name: 'Vista' })).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: 'Semana' })).toHaveAttribute('aria-checked', 'true');
        expect(screen.getByRole('radio', { name: 'Día' })).toHaveAttribute('tabindex', '-1');
    });

    it('la casilla «algunas» queda indeterminada', () => {
        render(<Checkbox aria-label="Elegir todas" indeterminate checked={false} onChange={() => undefined} />);
        const box = screen.getByRole('checkbox', { name: 'Elegir todas' });
        expect((box as HTMLInputElement).indeterminate).toBe(true);
    });
});

describe('Switch y ChoiceCard', () => {
    it('el interruptor se anuncia como switch con su estado y cambia al hacer clic', () => {
        const changes: boolean[] = [];
        render(<Switch aria-label="Prender carritos" checked={false} onCheckedChange={(v) => changes.push(v)} />);
        const sw = screen.getByRole('switch', { name: 'Prender carritos' });
        expect(sw.getAttribute('aria-checked')).toBe('false');
        sw.click();
        expect(changes).toEqual([true]);
    });

    it('la tarjeta para elegir es un radio nativo con su nombre', () => {
        const picked: string[] = [];
        render(
            <fieldset>
                <legend>Tipo</legend>
                <ChoiceCard name="tipo" value="store" checked onChange={(v) => picked.push(v)} title="Tienda" description="Vendes productos" />
                <ChoiceCard name="tipo" value="services" checked={false} onChange={(v) => picked.push(v)} title="Servicios" />
            </fieldset>,
        );
        const radios = screen.getAllByRole('radio');
        expect(radios).toHaveLength(2);
        expect(screen.getByRole<HTMLInputElement>('radio', { name: /Tienda/ }).checked).toBe(true);
        screen.getByRole('radio', { name: /Servicios/ }).click();
        expect(picked).toEqual(['services']);
    });
});

describe('Switch', () => {
    it('es un interruptor con nombre, descripción y estado, y cambia al hacer clic', () => {
        const changes: boolean[] = [];
        render(<Switch checked={false} onCheckedChange={(v) => changes.push(v)} label="Prender el agente" description="Responde por ti" />);
        const control = screen.getByRole('switch', { name: 'Prender el agente' });
        expect(control).toHaveAttribute('aria-checked', 'false');
        expect(control).toHaveAccessibleDescription('Responde por ti');
        fireEvent.click(control);
        expect(changes).toEqual([true]);
    });

    it('sin texto al lado usa aria-label y respeta disabled', () => {
        render(<Switch checked onCheckedChange={() => undefined} aria-label="Clics que valen" disabled />);
        const control = screen.getByRole('switch', { name: 'Clics que valen' });
        expect(control).toHaveAttribute('aria-checked', 'true');
        expect(control).toBeDisabled();
    });
});

describe('HScroll (filas que se desplazan de lado)', () => {
    /** jsdom no mide: la fila dice que mide 200 px y su contenido 600, y recuerda su desplazamiento. */
    function overflowing(row: HTMLElement) {
        let left = 0;
        Object.defineProperty(row, 'scrollWidth', { configurable: true, get: () => 600 });
        Object.defineProperty(row, 'clientWidth', { configurable: true, get: () => 200 });
        Object.defineProperty(row, 'scrollLeft', { configurable: true, get: () => left, set: (v: number) => (left = v) });
        act(() => {
            fireEvent.scroll(row);
        });
    }

    function wheel(row: HTMLElement, deltaY: number) {
        const event = new WheelEvent('wheel', { deltaY, cancelable: true, bubbles: true });
        act(() => {
            row.dispatchEvent(event);
        });
        return event;
    }

    it('con la rueda del mouse se mueve de lado y, en el borde, deja seguir a la página', () => {
        render(
            <ChipGroup label="Filtros" scroll>
                <Chip pressed={false}>Uno</Chip>
            </ChipGroup>,
        );
        const row = screen.getByRole('group', { name: 'Filtros' });
        overflowing(row);
        expect(screen.queryByTitle('Ver lo anterior')).not.toBeInTheDocument();
        expect(screen.getByTitle('Ver más')).toBeInTheDocument();

        expect(wheel(row, 120).defaultPrevented).toBe(true);
        expect(row.scrollLeft).toBe(120);
        act(() => {
            fireEvent.scroll(row);
        });
        expect(screen.getByTitle('Ver lo anterior')).toBeInTheDocument();

        expect(wheel(row, 1000).defaultPrevented).toBe(true);
        expect(row.scrollLeft).toBe(400);
        act(() => {
            fireEvent.scroll(row);
        });
        expect(screen.queryByTitle('Ver más')).not.toBeInTheDocument();
        // Ya al final: la rueda no se queda con el desplazamiento de la página.
        expect(wheel(row, 120).defaultPrevented).toBe(false);
    });

    it('se arrastra con el mouse y el clic que termina el arrastre no elige nada', () => {
        const pick = vi.fn();
        render(
            <HScroll aria-label="Vistas" className="igr:flex">
                <button type="button" onClick={pick}>
                    Todas
                </button>
            </HScroll>,
        );
        const row = screen.getByLabelText('Vistas');
        overflowing(row);
        const chip = screen.getByRole('button', { name: 'Todas' });

        act(() => {
            fireEvent.pointerDown(chip, { pointerType: 'mouse', button: 0, clientX: 300 });
            fireEvent.pointerMove(window, { pointerType: 'mouse', clientX: 220 });
            fireEvent.pointerUp(window, { pointerType: 'mouse' });
        });
        expect(row.scrollLeft).toBe(80);
        fireEvent.click(chip);
        expect(pick).not.toHaveBeenCalled();

        // Un clic sin arrastre sí elige.
        act(() => {
            fireEvent.pointerDown(chip, { pointerType: 'mouse', button: 0, clientX: 300 });
            fireEvent.pointerUp(window, { pointerType: 'mouse' });
        });
        fireEvent.click(chip);
        expect(pick).toHaveBeenCalledTimes(1);
    });

    it('la flecha avanza casi un ancho y no entra en el orden del teclado', () => {
        render(
            <HScroll aria-label="Plantillas">
                <span>Bienvenida</span>
            </HScroll>,
        );
        const row = screen.getByLabelText('Plantillas');
        overflowing(row);
        const scrollBy = vi.fn();
        Object.defineProperty(row, 'scrollBy', { configurable: true, value: scrollBy });
        const next = screen.getByTitle('Ver más');
        expect(next).toHaveAttribute('tabindex', '-1');
        fireEvent.click(next);
        expect(scrollBy).toHaveBeenCalledWith({ left: 160, behavior: 'smooth' });
    });
});

describe('sistema v4: campos y botones', () => {
    it('Input, Select y Textarea comparten el mismo campo: borde suave, hover marcado y foco con halo', () => {
        render(
            <>
                <Input aria-label="nombre" />
                <Select aria-label="pais">
                    <option>Colombia</option>
                </Select>
                <Textarea aria-label="nota" />
            </>,
        );
        for (const el of [screen.getByLabelText('nombre'), screen.getByLabelText('pais'), screen.getByLabelText('nota')]) {
            expect(el.className).toContain('igr:border-input');
            expect(el.className).toContain('igr:hover:border-input-strong');
            expect(el.className).toContain('igr:focus-visible:ring-4');
            // 16 px en el celular: iOS no acerca la pantalla al tocar el campo.
            expect(el.className).toContain('igr:max-sm:text-base');
        }
        expect(fieldClass).toContain('igr:aria-invalid:border-destructive');
    });

    it('el Select lleva su propio chevrón (sin la flecha del sistema) y espacio para él', () => {
        render(
            <Select aria-label="moneda">
                <option>COP</option>
            </Select>,
        );
        const select = screen.getByLabelText('moneda');
        expect(select.className).toContain('igr:select-chevron');
        expect(select.className).toContain('igr:pr-9');
    });

    it('la clase del campo de quien llama gana (alto, relleno) sin perder el resto', () => {
        render(<Input aria-label="corto" className="igr:h-7 igr:text-xs" />);
        const el = screen.getByLabelText('corto');
        expect(el.className).toContain('igr:h-7');
        expect(el.className).not.toContain('igr:h-9');
        expect(el.className).toContain('igr:border-input');
    });

    it('los botones llenos llevan relieve; outline y soft no', () => {
        expect(buttonVariants({ variant: 'default' })).toContain('igr:raised');
        expect(buttonVariants({ variant: 'destructive' })).toContain('igr:raised');
        expect(buttonVariants({ variant: 'outline' })).not.toContain('igr:raised');
        expect(buttonVariants({ variant: 'soft' })).toContain('igr:bg-brand-soft');
        expect(buttonVariants({ variant: 'soft' })).not.toContain('igr:raised');
    });
});

describe('nombres de un renglón y foco de las pestañas (0.59.0)', () => {
    const overflow = (el: HTMLElement, scroll: number, client: number) => {
        Object.defineProperty(el, 'scrollWidth', { configurable: true, value: scroll });
        Object.defineProperty(el, 'clientWidth', { configurable: true, value: client });
    };

    it('isTruncated mide el texto marcado con data-truncate (o el elemento mismo)', () => {
        render(
            <a href="#x" data-testid="link">
                <span data-truncate>Privacidad y consentimiento</span>
            </a>,
        );
        const link = screen.getByTestId('link');
        const label = link.querySelector<HTMLElement>('[data-truncate]');
        if (!label) throw new Error('sin etiqueta');
        overflow(label, 120, 120);
        expect(isTruncated(link)).toBe(false);
        overflow(label, 180, 120);
        expect(isTruncated(link)).toBe(true);
        expect(isTruncated(null)).toBe(false);
    });

    it('con onlyIfTruncated el tooltip solo se abre si el nombre no cabe; sin la opción, siempre', () => {
        // jsdom no trae ResizeObserver y el tooltip (floating-ui) lo usa para ubicarse.
        if (!('ResizeObserver' in globalThis)) {
            vi.stubGlobal(
                'ResizeObserver',
                class {
                    observe() {}
                    unobserve() {}
                    disconnect() {}
                },
            );
        }
        render(
            <TooltipProvider>
                <Tooltip content="Privacidad y consentimiento" onlyIfTruncated>
                    <a href="#a">
                        <span data-truncate>Privacidad y consentimiento</span>
                    </a>
                </Tooltip>
                <Tooltip content="Siempre">
                    <button type="button">Botón</button>
                </Tooltip>
            </TooltipProvider>,
        );
        const link = screen.getByRole('link');
        const label = link.querySelector<HTMLElement>('[data-truncate]');
        if (!label) throw new Error('sin etiqueta');
        overflow(label, 100, 100);
        act(() => link.focus());
        expect(screen.queryByRole('tooltip')).not.toBeInTheDocument();
        act(() => link.blur());
        overflow(label, 200, 100);
        act(() => link.focus());
        expect(screen.getByRole('tooltip')).toHaveTextContent('Privacidad y consentimiento');
        act(() => link.blur());
        act(() => screen.getByRole('button', { name: 'Botón' }).focus());
        expect(screen.getByRole('tooltip')).toHaveTextContent('Siempre');
    });

    it('el anillo de foco de las pestañas va por dentro: la lista que se desplaza ya no lo recorta', () => {
        render(
            <Tabs defaultValue="a">
                <TabsList>
                    <TabsTrigger value="a">Uno</TabsTrigger>
                    <TabsTrigger value="b">Dos</TabsTrigger>
                </TabsList>
            </Tabs>,
        );
        const tab = screen.getByRole('tab', { name: 'Uno' });
        expect(tab.className).toContain('igr:focus-visible:-outline-offset-2');
        expect(tab.className).toContain('igr:rounded-t-md');
        // Lo demás sigue igual: la línea de la activa y el texto en un renglón.
        expect(tab.className).toContain('igr:data-[state=active]:border-primary');
        expect(tab.className).toContain('igr:whitespace-nowrap');
    });
});
