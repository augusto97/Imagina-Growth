import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { syncManifest, syncSystemBars } from '@/lib/systemBars';

export type ThemePreference = 'light' | 'dark' | 'system';

interface UiState {
    theme: ThemePreference;
    lastWorkspaceId: string | null;
    commandOpen: boolean;
    /** Barra lateral del escritorio contraída a una columna de íconos (se recuerda entre visitas). */
    sidebarCollapsed: boolean;
    /** Espacios de trabajo donde la persona ocultó «Primeros pasos» con todo listo. */
    guideHidden: string[];
    /**
     * El menú del celular, abierto en esta ruta (null, cerrado): lo abren la barra de arriba y «Menú» de la barra de
     * abajo (0.25.1) y se cierra solo al navegar. No se guarda.
     */
    mobileMenuAt: string | null;
    setTheme: (theme: ThemePreference) => void;
    setLastWorkspace: (id: string | null) => void;
    setCommandOpen: (open: boolean) => void;
    setSidebarCollapsed: (collapsed: boolean) => void;
    setGuideHidden: (workspaceId: string, hidden: boolean) => void;
    setMobileMenuAt: (path: string | null) => void;
}

const toggleIn = (list: string[], key: string, on: boolean): string[] => (on ? (list.includes(key) ? list : [...list, key]) : list.filter((k) => k !== key));

export const useUi = create<UiState>()(
    persist(
        (set) => ({
            theme: 'system',
            lastWorkspaceId: null,
            commandOpen: false,
            sidebarCollapsed: false,
            guideHidden: [],
            mobileMenuAt: null,
            setTheme: (theme) => set({ theme }),
            setLastWorkspace: (lastWorkspaceId) => set({ lastWorkspaceId }),
            setCommandOpen: (commandOpen) => set({ commandOpen }),
            setSidebarCollapsed: (sidebarCollapsed) => set({ sidebarCollapsed }),
            setGuideHidden: (workspaceId, hidden) => set((s) => ({ guideHidden: toggleIn(s.guideHidden, workspaceId, hidden) })),
            setMobileMenuAt: (mobileMenuAt) => set({ mobileMenuAt }),
        }),
        {
            name: 'igr-ui',
            partialize: (s) => ({
                theme: s.theme,
                lastWorkspaceId: s.lastWorkspaceId,
                sidebarCollapsed: s.sidebarCollapsed,
                guideHidden: s.guideHidden,
            }),
        },
    ),
);

/**
 * Aplica la clase .dark a <html> según la preferencia y el sistema, el mismo fondo a las barras del celular y el
 * manifiesto de ese tema (la barra de gestos de la app instalada, lib/systemBars.ts).
 */
export function applyTheme(theme: ThemePreference): void {
    const dark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
    syncSystemBars(dark);
    syncManifest(theme);
}
