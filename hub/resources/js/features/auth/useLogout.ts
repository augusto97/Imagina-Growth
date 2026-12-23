import { useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router';
import { api } from '@/lib/api';
import { dropBrowserPush } from '@/lib/browserPush';
import { forgetTab } from '@/lib/tabMemory';

/** «Cerrar sesión»: este navegador deja de recibir avisos, se olvida lo que guardaba la pestaña y se vuelve al ingreso. */
export function useLogout(): () => Promise<void> {
    const navigate = useNavigate();
    const qc = useQueryClient();
    return async () => {
        try {
            await dropBrowserPush();
            await api.post('/auth/logout');
        } finally {
            qc.clear();
            forgetTab();
            await navigate('/login', { replace: true });
        }
    };
}
