import { keepPreviousData, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { agendaKeys } from '@/features/agenda/api';
import { chargesKey } from '@/features/charges/charges';
import { api } from '@/lib/api';
import { clientIdFor, settleAttempt } from '@/lib/attempts';
import type { ContactPackages, PackageAction, PackageInput, PackagePreview, PackagesData, PurchaseDetail, PurchaseFilters, PurchasesPage, RegisterInput, SellResult, SessionPackage } from './types';

/*
 * Paquetes de sesiones (0.83.0): las rutas de `bookings/packages` y `bookings/package-purchases`. Las claves cuelgan de las de la
 * agenda: agendar, cancelar o marcar una cita vuelve a pedir cuántas sesiones quedan.
 */

export const packageKeys = {
    list: (ws: string) => [...agendaKeys.all(ws), 'packages'] as const,
    /** Aparte de la agenda: la cuenta de lo escrito no cambia con lo que pase en ella. */
    preview: (ws: string, body: unknown) => ['ws', ws, 'package-preview', body] as const,
    contact: (ws: string, contact: string) => [...agendaKeys.all(ws), 'packages-for', contact] as const,
    purchases: (ws: string, filters: PurchaseFilters) => [...agendaKeys.all(ws), 'package-purchases', filters] as const,
    purchase: (ws: string, id: string) => [...agendaKeys.all(ws), 'package-purchase', id] as const,
};

const base = (ws: string) => `${wsPath(ws)}/bookings`;
const enc = encodeURIComponent;

export function usePackages(ws: string, enabled = true) {
    return useQuery({ queryKey: packageKeys.list(ws), queryFn: ({ signal }) => api.get<PackagesData>(`${base(ws)}/packages`, signal), enabled });
}

/** La cuenta del editor, que hace el servidor; null mientras falte algo por llenar. */
export function usePackagePreview(ws: string, body: { service_ids: string[]; sessions: number; price: string } | null) {
    return useQuery({
        queryKey: packageKeys.preview(ws, body),
        queryFn: () => api.post<PackagePreview>(`${base(ws)}/packages/preview`, body),
        enabled: body !== null,
        staleTime: 60_000,
        retry: false,
    });
}

export function useContactPackages(ws: string, contact: string, enabled: boolean) {
    return useQuery({ queryKey: packageKeys.contact(ws, contact), queryFn: ({ signal }) => api.get<ContactPackages>(`${base(ws)}/packages/for/${enc(contact)}`, signal), enabled, staleTime: 30_000 });
}

function purchaseQuery(f: PurchaseFilters): URLSearchParams {
    const p = new URLSearchParams({ state: f.state });
    if (f.package !== '') p.set('package', f.package);
    if (f.q.trim() !== '') p.set('q', f.q.trim());
    return p;
}

/** GET package-purchases/export: el archivo con los mismos filtros de la pantalla. */
export function purchasesExportUrl(ws: string, filters: PurchaseFilters): string {
    return `${base(ws)}/package-purchases/export?${purchaseQuery(filters).toString()}`;
}

export function usePurchases(ws: string, filters: PurchaseFilters) {
    return useInfiniteQuery({
        queryKey: packageKeys.purchases(ws, filters),
        initialPageParam: '',
        queryFn: ({ pageParam, signal }) => {
            const p = purchaseQuery(filters);
            if (pageParam !== '') p.set('cursor', pageParam);
            return api.get<PurchasesPage>(`${base(ws)}/package-purchases?${p.toString()}`, signal);
        },
        getNextPageParam: (last) => last.next_cursor,
        placeholderData: keepPreviousData,
    });
}

export function usePurchase(ws: string, id: string) {
    return useQuery({
        queryKey: packageKeys.purchase(ws, id),
        queryFn: async ({ signal }) => (await api.get<{ data: PurchaseDetail }>(`${base(ws)}/package-purchases/${enc(id)}`, signal)).data,
    });
}

/** Lo que cambia un paquete o una compra refresca la agenda y Cobros, también si falló: casi siempre es que algo cambió. */
function useRefresh(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: agendaKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: chargesKey(ws) });
    };
}

export function usePackageMutations(ws: string) {
    const done = useRefresh(ws);
    return {
        save: useMutation({
            mutationFn: ({ id, data }: { id: string | null; data: PackageInput }) =>
                id === null ? api.post<{ data: SessionPackage }>(`${base(ws)}/packages`, data) : api.patch<{ data: SessionPackage }>(`${base(ws)}/packages/${enc(id)}`, data),
            onSuccess: done,
        }),
        state: useMutation({
            mutationFn: ({ id, state }: { id: string; state: PackageAction }) => api.post<{ data: SessionPackage }>(`${base(ws)}/packages/${enc(id)}/state`, { state }),
            onSettled: done,
        }),
        remove: useMutation({
            mutationFn: (id: string) => api.delete<{ deleted: boolean; message?: string }>(`${base(ws)}/packages/${enc(id)}`),
            onSettled: done,
        }),
    };
}

/** Si la respuesta no llegó, repetir lo mismo usa el mismo identificador: no se vende ni se registra dos veces. */
async function attempt<T>(url: string, body: Record<string, unknown>): Promise<T> {
    const client_id = clientIdFor(url, body);
    try {
        const result = await api.post<T>(url, { ...body, client_id });
        settleAttempt(url, body, client_id, null);
        return result;
    } catch (error) {
        settleAttempt(url, body, client_id, error);
        throw error;
    }
}

export function useSellPackage(ws: string) {
    const done = useRefresh(ws);
    const url = (id: string, path: string) => `${base(ws)}/packages/${enc(id)}/${path}`;
    return {
        /** El enlace vigente o uno nuevo, para copiarlo. */
        link: useMutation({ mutationFn: ({ id, contact }: { id: string; contact: string }) => api.post<SellResult>(url(id, 'sell'), { contact }), onSettled: done }),
        /** El mismo enlace, por el chat de la persona: el más reciente o el que diga `conversation`. */
        send: useMutation({
            mutationFn: ({ id, ...data }: { id: string; contact: string; conversation?: string }) => attempt<SellResult>(url(id, 'sell'), { ...data, send: true }),
            onSettled: done,
        }),
        register: useMutation({ mutationFn: ({ id, ...data }: RegisterInput & { id: string }) => attempt<{ data: SellResult['data'] }>(url(id, 'register'), { ...data }), onSettled: done }),
    };
}

/** Lo que hace quien administra la agenda con una compra. Cada respuesta trae el detalle nuevo. */
export function usePurchaseActions(ws: string, id: string) {
    const qc = useQueryClient();
    const done = useRefresh(ws);
    const url = `${base(ws)}/package-purchases/${enc(id)}`;
    const options = {
        onSuccess: ({ data }: { data: PurchaseDetail }) => qc.setQueryData(packageKeys.purchase(ws, id), data),
        onSettled: done,
    };
    return {
        adjust: useMutation({ mutationFn: (data: { amount: number; reason: string; expected: number }) => api.post<{ data: PurchaseDetail }>(`${url}/adjust`, data), ...options }),
        expiry: useMutation({ mutationFn: (data: { until: string | null; reason: string }) => api.post<{ data: PurchaseDetail }>(`${url}/expiry`, data), ...options }),
        refund: useMutation({ mutationFn: (data: { amount: string; reason: string | null }) => api.post<{ data: PurchaseDetail }>(`${url}/refund`, data), ...options }),
    };
}

/** La sesión de una cita que no asistió o canceló tarde vuelve a su paquete. */
export function useGiveBack(ws: string) {
    const done = useRefresh(ws);
    return useMutation({
        mutationFn: ({ appointment, reason }: { appointment: string; reason: string }) => api.post<{ data: PurchaseDetail }>(`${base(ws)}/appointments/${enc(appointment)}/package-return`, { reason }),
        onSettled: done,
    });
}
