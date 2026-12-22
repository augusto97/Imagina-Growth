import '@fontsource-variable/inter';
import '@/lib/i18n';
import { QueryClientProvider } from '@tanstack/react-query';
import { StrictMode, useEffect } from 'react';
import { createRoot } from 'react-dom/client';
import { RouterProvider } from 'react-router';
import { queryClient } from '@/app/queryClient';
import { router } from '@/app/router';
import { CopyFallback } from '@/components/ui/copy-fallback';
import { Toaster } from '@/components/ui/toaster';
import { installDeployRecovery } from '@/lib/deployRecovery';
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

// Pestañas abiertas durante una actualización: recargar una vez si falta un archivo de la versión anterior.
installDeployRecovery();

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
                    <Toaster />
                    <CopyFallback />
                </TooltipProvider>
            </QueryClientProvider>
        </StrictMode>,
    );
}
