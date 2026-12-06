import type { LucideIcon } from 'lucide-react';
import { useEffect } from 'react';
import { create } from 'zustand';

/*
 * Acciones de la pantalla en ⌘K (0.19.0, competencia-experiencia.md §3 #18): una pantalla (hoy, el chat abierto) deja
 * sus acciones mientras está montada y la paleta las muestra primero, con su atajo; después, las de siempre.
 */

export interface ContextCommand {
    id: string;
    label: string;
    icon?: LucideIcon;
    /** Teclas como en `shortcutText` (`mod` = ⌘ o Ctrl). */
    keys?: readonly string[];
    /** Palabras extra para encontrarla (sin mostrarse). */
    keywords?: string;
    run: () => void;
}

export interface CommandContextGroup {
    owner: string;
    title: string;
    commands: readonly ContextCommand[];
}

interface CommandContextStore {
    group: CommandContextGroup | null;
    set: (group: CommandContextGroup) => void;
    clear: (owner: string) => void;
}

export const useCommandContext = create<CommandContextStore>()((set, get) => ({
    group: null,
    set: (group) => set({ group }),
    // Solo quien la dejó la quita: al cambiar de chat, el nuevo ya pudo haber puesto la suya.
    clear: (owner) => {
        if (get().group?.owner === owner) set({ group: null });
    },
}));

/** Deja las acciones de la pantalla en ⌘K mientras el componente está montado (y las actualiza en cada pintada). */
export function useScreenCommands(group: CommandContextGroup | null): void {
    useEffect(() => {
        if (group) useCommandContext.getState().set(group);
    });
    const owner = group?.owner ?? null;
    useEffect(() => {
        if (owner === null) return undefined;
        return () => useCommandContext.getState().clear(owner);
    }, [owner]);
}
