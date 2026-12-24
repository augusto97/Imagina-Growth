import { useState } from 'react';
import type { BusinessType, Vertical } from '@/features/strategies/types';
import { useKits } from './api';
import { NO_KIT } from './KitPicker';
import { kitsFor, suggestedKit } from './logic';

/**
 * La elección del oficio en el primer paso (0.89.0). Viene marcado el que ya se aplicó o, si no, el que más se parece. Si no se pudieron
 * traer, o su tipo de negocio no tiene ninguno, no se pregunta nada y el paso sigue como siempre.
 */
export function useKitChoice(ws: string, type: BusinessType, vertical: Vertical | null) {
    const kits = useKits(ws);
    const [picked, setPicked] = useState<string | null>(null);
    const [opened, open] = useState<string | null>(null);
    const [missing, setMissing] = useState(false);
    const options = kitsFor(kits.data?.kits ?? [], type, vertical);
    const has = (key: string | null | undefined): key is string => options.some((k) => k.key === key);
    const last = kits.data?.applied?.kit;
    const applied = has(last) ? last : null;
    const value = picked === NO_KIT || has(picked) ? picked : (applied ?? suggestedKit(options));
    return {
        options,
        value,
        applied,
        opened,
        open,
        missing: missing && value === null,
        choose: (key: string) => {
            setPicked(key);
            setMissing(false);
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
