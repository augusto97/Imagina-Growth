import { useId, useState, type KeyboardEvent, type MouseEvent } from 'react';

/**
 * Un campo de búsqueda con sus opciones debajo (0.84.0). El foco nunca sale del campo: las flechas pasan de una opción a otra, Enter
 * elige la resaltada, Escape cierra la lista (y no el diálogo donde está) y el lector de pantalla dice cuál es. Con el mouse o el dedo
 * se toca la opción.
 *
 *     const list = useSuggestions({ count: found.length, onPick: (i) => … });
 *     <Input {...list.field} aria-label={…} />
 *     {list.open ? <ul {...list.list} aria-label={…}>{found.map((f, i) => <li key={f.id} {...list.option(i)}>…</li>)}</ul> : null}
 *
 * Una opción no lleva botones adentro. `stay`: se eligen varias y la lista sigue abierta. `inline`: la lista va en la página, debajo del
 * campo, y no encima de lo demás: sigue a la vista al salir de él («Listo» cierra el teclado del celular). `ready`: si hay algo que
 * mostrar (sin nada, Escape no tiene qué cerrar). Si el campo necesita su propio `onKeyDown`, que llame a `list.field.onKeyDown(e)`.
 */
export function useSuggestions({ count, onPick, stay = false, inline = false, ready = true }: { count: number; onPick: (index: number) => void; stay?: boolean; inline?: boolean; ready?: boolean }) {
    const id = useId();
    const [wanted, setOpen] = useState(false);
    const [at, setAt] = useState(0);
    const open = wanted && ready;
    const active = open && count > 0 ? Math.min(at, count - 1) : -1;

    const show = () => {
        setOpen(true);
        setAt(0);
    };
    const pick = (index: number) => {
        setAt(0);
        if (!stay) setOpen(false);
        onPick(index);
    };
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!open) {
                show();
                return;
            }
            const next = Math.max(0, Math.min(count - 1, active + (e.key === 'ArrowDown' ? 1 : -1)));
            setAt(next);
            const row = document.getElementById(`${id}-${next}`);
            if (typeof row?.scrollIntoView === 'function') row.scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Enter' && open) {
            e.preventDefault();
            if (active >= 0) pick(active);
        } else if (e.key === 'Escape' && open) {
            e.stopPropagation();
            setOpen(false);
        }
    };

    return {
        open,
        field: {
            role: 'combobox' as const,
            'aria-expanded': open,
            'aria-controls': open ? id : undefined,
            'aria-autocomplete': 'list' as const,
            'aria-activedescendant': active >= 0 ? `${id}-${active}` : undefined,
            autoComplete: 'off',
            // Con la lista abierta, Escape es para ella: el marco de los diálogos lo mira.
            'data-igr-list': open ? 'open' : undefined,
            onFocus: show,
            onClick: () => setOpen(true),
            onInput: show,
            onBlur: () => {
                if (!inline) setOpen(false);
            },
            onKeyDown,
        },
        list: { id, role: 'listbox' as const },
        option: (index: number) => ({
            id: `${id}-${index}`,
            role: 'option' as const,
            'aria-selected': index === active,
            // El campo no pierde el foco al tocar una opción: la lista se cerraría antes de elegirla.
            onMouseDown: (e: MouseEvent) => e.preventDefault(),
            onMouseMove: () => setAt(index),
            onClick: () => pick(index),
        }),
    };
}
