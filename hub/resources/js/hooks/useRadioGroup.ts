import { useState, type FocusEvent, type KeyboardEvent } from 'react';

const STEPS: Record<string, number> = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 };

/**
 * Un grupo de opciones hecho con botones (tarjetas, muestras, avatares) que se usa como uno nativo (0.84.0): Tab entra una sola vez,
 * a la elegida o a la primera si no hay ninguna, y las flechas, Inicio y Fin pasan de una a otra. Nadie escribe `role="radio"` a mano
 * (`useRadioGroup.test.tsx` lo revisa): o es esto, o un `<input type="radio">` (`ChoiceCard`), que ya lo trae.
 *
 *     const where = useRadioGroup({ value: form.location, options: PLACES, onChange: (v) => set('location', v) });
 *     <div {...where.group} aria-label={…}>{PLACES.map((p) => <button key={p} {...where.option(p)}>…</button>)}</div>
 *
 * `options` va en el orden en que se ven. Con la flecha también se elige, como en el navegador; `follow: false` cuando elegir hace algo
 * más grande que marcar (pasar de paso, cerrar el cuadro): la flecha solo mueve el foco y se elige con Enter o Espacio.
 */
export function useRadioGroup<T extends string | number | null>({
    value,
    options,
    onChange,
    disabled = false,
    follow = true,
}: {
    value: T | null | undefined;
    options: readonly T[];
    onChange: (value: T) => void;
    disabled?: boolean;
    follow?: boolean;
}) {
    /** La que tiene el foco: mientras la persona está dentro, es la única parada del tabulador. */
    const [focused, setFocused] = useState<{ value: T } | null>(null);
    const chosen = options.find((o) => o === value);
    const stop = focused ? focused.value : chosen === undefined ? options[0] : chosen;

    const onKeyDown = (e: KeyboardEvent<HTMLElement>) => {
        if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || !(e.target instanceof Element)) return;
        const radios = [...e.currentTarget.querySelectorAll<HTMLElement>('[role="radio"]:not([disabled])')];
        const at = radios.findIndex((r) => r.contains(e.target as Element));
        const step = STEPS[e.key];
        const to = e.key === 'Home' ? 0 : e.key === 'End' ? radios.length - 1 : step === undefined ? -1 : (at + step + radios.length) % radios.length;
        const next = radios[to];
        if (at < 0 || !next) return;
        e.preventDefault();
        next.focus();
        if (follow && to !== at) next.click();
    };

    return {
        group: {
            role: 'radiogroup' as const,
            onKeyDown,
            onBlur: (e: FocusEvent<HTMLElement>) => {
                if (!e.currentTarget.contains(e.relatedTarget)) setFocused(null);
            },
        },
        option: (option: T) => ({
            type: 'button' as const,
            role: 'radio' as const,
            'aria-checked': option === value,
            tabIndex: option === stop ? 0 : -1,
            disabled,
            onClick: () => onChange(option),
            onFocus: () => setFocused({ value: option }),
        }),
    };
}

/** Las props de una opción, para pasarlas a la tarjeta que la pinta. */
export type RadioOption = ReturnType<ReturnType<typeof useRadioGroup>['option']>;
