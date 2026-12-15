import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { runtimeBrand } from '@/lib/runtime';
import { syncSystemBars } from '@/lib/systemBars';

export type ThemePreference = 'light' | 'dark' | 'system';

interface UiState {
    theme: ThemePreference;
    /**
     * Si la persona eligió el tema (en su menú o en ⌘K). Mientras no elija, manda el tema por defecto de la plataforma
     * (Plataforma → Marca): `effectiveTheme`.
     */
    themeChosen: boolean;
    lastWorkspaceId: string | null;
    commandOpen: boolean;
    /** Barra lateral del escritorio contraída a una columna de íconos (se recuerda entre visitas). */
    sidebarCollapsed: boolean;
    /**
     * La barra lateral en las pantallas que llenan el alto (la bandeja, 0.59.0): null mientras la persona no la cambie
     * ahí (se contrae sola por debajo de 1536 px, `effectiveSidebarCollapsed`); al cambiarla, se recuerda aparte.
     */
    fillSidebarCollapsed: boolean | null;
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
    setFillSidebarCollapsed: (collapsed: boolean | null) => void;
    setGuideHidden: (workspaceId: string, hidden: boolean) => void;
    setMobileMenuAt: (path: string | null) => void;
}

const toggleIn = (list: string[], key: string, on: boolean): string[] => (on ? (list.includes(key) ? list : [...list, key]) : list.filter((k) => k !== key));

export const useUi = create<UiState>()(
    persist(
        (set) => ({
            theme: 'system',
            themeChosen: false,
            lastWorkspaceId: null,
            commandOpen: false,
            sidebarCollapsed: false,
            fillSidebarCollapsed: null,
            guideHidden: [],
            mobileMenuAt: null,
            setTheme: (theme) => set({ theme, themeChosen: true }),
            setLastWorkspace: (lastWorkspaceId) => set({ lastWorkspaceId }),
            setCommandOpen: (commandOpen) => set({ commandOpen }),
            setSidebarCollapsed: (sidebarCollapsed) => set({ sidebarCollapsed }),
            setFillSidebarCollapsed: (fillSidebarCollapsed) => set({ fillSidebarCollapsed }),
            setGuideHidden: (workspaceId, hidden) => set((s) => ({ guideHidden: toggleIn(s.guideHidden, workspaceId, hidden) })),
            setMobileMenuAt: (mobileMenuAt) => set({ mobileMenuAt }),
        }),
        {
            name: 'igr-ui',
            partialize: (s) => ({
                theme: s.theme,
                themeChosen: s.themeChosen,
                lastWorkspaceId: s.lastWorkspaceId,
                sidebarCollapsed: s.sidebarCollapsed,
                fillSidebarCollapsed: s.fillSidebarCollapsed,
                guideHidden: s.guideHidden,
            }),
        },
    ),
);

/**
 * El tema que manda: el que eligió la persona o, si nunca eligió, el de la plataforma (Plataforma → Marca). Quien eligió
 * algo distinto de «Sistema» antes de que existiera `themeChosen` ya había elegido. El script del HTML hace lo mismo
 * antes del primer pintado (app.blade.php).
 */
export function effectiveTheme(s: Pick<UiState, 'theme' | 'themeChosen'>): ThemePreference {
    if (s.themeChosen || s.theme !== 'system') return s.theme;
    return runtimeBrand().default_theme;
}

export function useEffectiveTheme(): ThemePreference {
    return useUi((s) => effectiveTheme(s));
}

/**
 * Aplica la clase .dark a <html> según la preferencia y el sistema y el mismo fondo a la barra de arriba del celular
 * (lib/systemBars.ts). La barra de gestos de la app instalada sigue el modo del celular, no este (0.39.0).
 */
export function applyTheme(theme: ThemePreference): void {
    const dark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
    syncSystemBars(dark);
}
