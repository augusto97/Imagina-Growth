// Inter con el eje de tamaño óptico: los títulos usan su corte de título (Inter Display) sin otra descarga.
import '@fontsource-variable/inter/opsz.css';
import '@/lib/i18n';
import { QueryClientProvider } from '@tanstack/react-query';
import { StrictMode, useEffect } from 'react';
import { createRoot } from 'react-dom/client';
import { RouterProvider } from 'react-router';
import { AppNotice } from '@/app/AppNotice';
import { queryClient } from '@/app/queryClient';
import { router } from '@/app/router';
import { CopyFallback } from '@/components/ui/copy-fallback';
import { Toaster } from '@/components/ui/toaster';
import { watchNetwork } from '@/lib/connection';
import { setDestination } from '@/lib/deployRecovery';
import { watchInstall } from '@/lib/installApp';
import { listenNoticeClicks } from '@/lib/noticeClicks';
import { TooltipProvider } from '@/components/ui/tooltip';
import { applyTheme, effectiveTheme, useEffectiveTheme, useUi } from '@/stores/ui';

function ThemeSync() {
    const theme = useEffectiveTheme();
    useEffect(() => {
        applyTheme(theme);
        if (theme !== 'system') {
            return;
        }
        const media = window.matchMedia('(prefers-color-scheme: dark)');
        const onChange = () => applyTheme('system');
        media.addEventListener('change', onChange);
        return () => media.removeEventListener('change', onChange);
    }, [theme]);
    return null;
}

// El navegador avisa una sola vez, al cargar, que la app se puede instalar: se guarda para «App en el celular».
watchInstall();

// Sin conexión se espera y se avisa; si falta un archivo porque hay otra versión, se recarga yendo a donde la persona iba.
watchNetwork();
setDestination(() => {
    const { location } = router.state.navigation;
    return location ? `${location.pathname}${location.search}${location.hash}` : null;
});

// Tocar un aviso con la app abierta lleva al chat sin recargar.
listenNoticeClicks((path) => void router.navigate(path));

// El tema se aplica antes del primer render para no mostrar un destello claro en modo oscuro.
applyTheme(effectiveTheme(useUi.getState()));

const root = document.getElementById('root');
if (root) {
    createRoot(root).render(
        <StrictMode>
            <QueryClientProvider client={queryClient}>
                <TooltipProvider>
                    <ThemeSync />
                    <RouterProvider router={router} />
                    <AppNotice />
                    <Toaster />
                    <CopyFallback />
                </TooltipProvider>
            </QueryClientProvider>
        </StrictMode>,
    );
}
