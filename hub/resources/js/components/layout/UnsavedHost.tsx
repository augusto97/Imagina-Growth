import { useQueryClient } from '@tanstack/react-query';
import { useRef, useState, useSyncExternalStore } from 'react';
import { useBlocker } from 'react-router';
import { LeaveDialog } from '@/components/ui/leave-dialog';
import { askedToLeave, forgetAsked, hasUnsaved, lostBy, saveUnsaved, watchUnsaved, type Unsaved } from '@/lib/unsaved';

/**
 * La pregunta al salir con cambios sin guardar, una sola para toda la app (0.84.0). Va en la raíz del enrutador y solo se monta
 * mientras hay algo sin guardar (`useUnsaved`): así no compite con las pantallas que tienen su propio `useBlocker`.
 */
export function UnsavedHost() {
    const pending = useSyncExternalStore(watchUnsaved, hasUnsaved);
    const [saving, setSaving] = useState(false);
    return pending || saving ? <LeaveQuestion saving={saving} onSaving={setSaving} /> : null;
}

function LeaveQuestion({ saving, onSaving }: { saving: boolean; onSaving: (saving: boolean) => void }) {
    const client = useQueryClient();
    const [lost, setLost] = useState<Unsaved[]>([]);
    // Lo pidió la pantalla (`leaveFor`), sin cambiar de dirección.
    const asked = useSyncExternalStore(watchUnsaved, askedToLeave);
    // Cada «Guardar y salir» es un intento: si la persona elige seguir editando, lo que termine después no la saca de aquí.
    const attempt = useRef(0);
    const busy = useRef(false);
    const blocker = useBlocker(({ currentLocation, nextLocation }) => {
        // Mientras guarda, la pantalla no puede llevar a otra parte (hay quien abre el detalle de lo que creó).
        if (busy.current) return true;
        const entries = lostBy(currentLocation, nextLocation);
        setLost(entries);
        return entries.length > 0;
    });
    const entries = asked?.lost ?? lost;
    const go = asked?.go ?? blocker.proceed;
    const settle = (then: (() => void) | undefined) => {
        attempt.current += 1;
        busy.current = false;
        onSaving(false);
        forgetAsked();
        then?.();
    };
    const save = async () => {
        const mine = ++attempt.current;
        busy.current = true;
        onSaving(true);
        let ok = true;
        for (const entry of entries) ok = ok && (await saveUnsaved(entry, client));
        if (mine === attempt.current) settle(ok ? go : blocker.reset);
    };
    return (
        <LeaveDialog
            open={asked !== null || blocker.state === 'blocked'}
            saving={saving}
            onSave={entries.every((entry) => entry.save) ? () => void save() : undefined}
            onLeave={() => settle(go)}
            onStay={() => settle(blocker.reset)}
        />
    );
}
