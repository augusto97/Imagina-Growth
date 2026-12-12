import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { runtimeBrand } from '@/lib/runtime';
import { syncManifest, syncSystemBars } from '@/lib/systemBars';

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
            themeChosen: false,
            lastWorkspaceId: null,
            commandOpen: false,
            sidebarCollapsed: false,
            guideHidden: [],
            mobileMenuAt: null,
            setTheme: (theme) => set({ theme, themeChosen: true }),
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
                themeChosen: s.themeChosen,
                lastWorkspaceId: s.lastWorkspaceId,
                sidebarCollapsed: s.sidebarCollapsed,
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
 * Aplica la clase .dark a <html> según la preferencia y el sistema, el mismo fondo a las barras del celular y el
 * manifiesto de ese modo, claro u oscuro (la barra de gestos de la app instalada, lib/systemBars.ts).
 */
export function applyTheme(theme: ThemePreference): void {
    const dark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
    syncSystemBars(dark);
    syncManifest(dark);
}
