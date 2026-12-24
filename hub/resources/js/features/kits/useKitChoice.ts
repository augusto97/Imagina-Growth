import { useState } from 'react';
import type { BusinessType, Vertical } from '@/features/strategies/types';
import { useKits } from './api';
import { NO_KIT } from './KitPicker';
import { businessFor, kitsFor, suggestedKit } from './logic';

/** El que tocó, con lo que decía entonces de su negocio: si después cambia a qué se dedica, ya no cuenta uno que no es de ahí. */
interface Picked {
    key: string;
    type: BusinessType;
    vertical: Vertical | null;
    /** Lo que cambió arriba al elegirlo. */
    moved: 'vertical' | 'both' | null;
}

export type KitChoice = ReturnType<typeof useKitChoice>;

/**
 * La elección del oficio en el primer paso (0.89.0). Viene marcado el que ya se aplicó o, si no, el que más se parece. Si no se pudieron
 * traer, o su tipo de negocio no tiene ninguno, no se pregunta nada y el paso sigue como siempre. Uno que se buscó y es de otro tipo de
 * negocio lo cambia también (`onBusiness`): una veterinaria es de «Salud y bienestar» aunque haya marcado «Otro».
 */
export function useKitChoice(ws: string, type: BusinessType, vertical: Vertical | null, onBusiness: (to: { type: BusinessType; vertical: Vertical }) => void) {
    const kits = useKits(ws);
    const [picked, setPicked] = useState<Picked | null>(null);
    const [opened, open] = useState<string | null>(null);
    const [missing, setMissing] = useState(false);
    const all = kits.data?.kits ?? [];
    const mine = kitsFor(all, type, vertical);
    const same = picked !== null && picked.type === type && picked.vertical === vertical;
    const sought = same ? all.find((k) => k.key === picked.key && !mine.includes(k)) : undefined;
    const options = sought ? [sought, ...mine] : mine;
    const has = (key: string | null | undefined): key is string => options.some((k) => k.key === key);
    const applied = kits.data?.applied?.kit ?? null;
    const suggested = has(applied) ? null : suggestedKit(mine);
    const value = picked !== null && (picked.key === NO_KIT || has(picked.key)) ? picked.key : has(applied) ? applied : suggested;
    return {
        /** Todos, para buscar. */
        all,
        options,
        value,
        applied,
        suggested,
        opened,
        open,
        missing: missing && value === null,
        /** Al elegirlo cambió también a qué se dedica (y, a quien solo vendía en línea, que hace las dos cosas). */
        moved: same && value === picked.key ? picked.moved : null,
        choose: (key: string) => {
            const kit = all.find((k) => k.key === key);
            const to = kit ? businessFor(kit, type, vertical) : null;
            setPicked({ key, type: to?.type ?? type, vertical: to?.vertical ?? vertical, moved: to === null ? null : to.type === type ? 'vertical' : 'both' });
            setMissing(false);
            if (to) onBusiness(to);
        },
        /** El que se abre al continuar; null: sigue sin abrir ninguno (no hay, dijo «Ninguno de estos» o ya lo aplicó); sin definir: falta elegir. */
        opens: options.length === 0 || value === NO_KIT || (value !== null && value === applied) ? null : (value ?? undefined),
        /** Marca la pregunta y lleva el foco a la primera opción. */
        askChoice: () => {
            setMissing(true);
            document.querySelector<HTMLInputElement>('#wizard-kit input[type="radio"]')?.focus();
        },
    };
}
