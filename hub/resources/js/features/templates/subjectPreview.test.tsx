import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, renderHook, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { useSubjectPreview } from './api';
import { hasLiquid } from './content';

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrapper({ children }: { children: ReactNode }) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

describe('el asunto con datos de ejemplo (0.59.0)', () => {
    it('sabe si un texto lleva variables', () => {
        expect(hasLiquid('[{{ tienda.nombre }}] Aviso')).toBe(true);
        expect(hasLiquid('{% if carrito %}Tu carrito{% endif %}')).toBe(true);
        expect(hasLiquid('Llegó tu pedido')).toBe(false);
        expect(hasLiquid('Llaves { sueltas }')).toBe(false);
    });

    it('pide al hub el asunto renderizado solo si lleva variables, sin el cuerpo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true, subject: '[Pinturas Demo] Nuevo lead', preheader: 'Laura pidió una cotización' });

        const plain = renderHook(() => useSubjectPreview('ws_1', 'Llegó tu pedido', 'Gracias'), { wrapper });
        await new Promise((r) => setTimeout(r, 20));
        expect(post).not.toHaveBeenCalled();
        plain.unmount();

        const { result } = renderHook(() => useSubjectPreview('ws_1', '[{{ tienda.nombre }}] {{ aviso.titulo }}', '{{ aviso.resumen }}'), { wrapper });
        await waitFor(() => expect(result.current.data?.subject).toBe('[Pinturas Demo] Nuevo lead'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/templates/preview', {
            channel: 'email',
            subject: '[{{ tienda.nombre }}] {{ aviso.titulo }}',
            preheader: '{{ aviso.resumen }}',
            body_html: '',
            inbox: true,
        });
    });
});
