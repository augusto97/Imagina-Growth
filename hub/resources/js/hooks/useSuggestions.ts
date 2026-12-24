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
 * `free` (0.92.0): también vale lo que se escriba aunque no esté en la lista. No se abre con solo llegar al campo, ninguna opción queda
 * resaltada hasta usar las flechas y Enter sin elegir es del campo (`close` la cierra). `first`: la que llega resaltada mientras no se usan
 * las flechas (-1, ninguna); la flecha de arriba vuelve a lo escrito.
 */
export function useSuggestions({
    count,
    onPick,
    stay = false,
    inline = false,
    ready = true,
    free = false,
    first,
}: {
    count: number;
    onPick: (index: number) => void;
    stay?: boolean;
    inline?: boolean;
    ready?: boolean;
    free?: boolean;
    first?: number;
}) {
    const id = useId();
    const least = free ? -1 : 0;
    const [wanted, setOpen] = useState(false);
    // Null: nadie ha usado las flechas; resalta la que llega resaltada.
    const [at, setAt] = useState<number | null>(null);
    const open = wanted && ready;
    const active = open && count > 0 ? Math.min(at ?? first ?? least, count - 1) : -1;

    const show = () => {
        setOpen(true);
        setAt(null);
    };
    const pick = (index: number) => {
        setAt(null);
        if (!stay) setOpen(false);
        onPick(index);
    };
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!open) {
                setOpen(true);
                setAt(0);
                return;
            }
            if (count === 0) return;
            const next = Math.max(least, Math.min(count - 1, active + (e.key === 'ArrowDown' ? 1 : -1)));
            setAt(next);
            const row = document.getElementById(`${id}-${next}`);
            if (typeof row?.scrollIntoView === 'function') row.scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Enter' && open && (!free || active >= 0)) {
            e.preventDefault();
            if (active >= 0) pick(active);
        } else if (e.key === 'Escape' && open) {
            e.stopPropagation();
            setOpen(false);
        }
    };

    return {
        open,
        /** Cuál está resaltada; -1 si ninguna. */
        active,
        close: () => setOpen(false),
        field: {
            role: 'combobox' as const,
            'aria-expanded': open,
            'aria-controls': open ? id : undefined,
            'aria-autocomplete': 'list' as const,
            'aria-activedescendant': active >= 0 ? `${id}-${active}` : undefined,
            autoComplete: 'off',
            // Con la lista abierta, Escape es para ella: el marco de los diálogos lo mira.
            'data-igr-list': open ? 'open' : undefined,
            onFocus: free ? undefined : show,
            onClick: () => (free ? undefined : setOpen(true)),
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
