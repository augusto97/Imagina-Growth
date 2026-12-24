import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { CaseFormInfo, CaseFormPreviewUrls, CaseFormValues, CaseNews } from './types';

/* El formulario público de peticiones, quejas y reclamos (0.91.0). Rutas en hub/routes/api/cases-form.php. */

const key = (ws: string) => ['ws', ws, 'cases', 'form'] as const;
const path = (ws: string) => `${wsPath(ws)}/cases/form`;

export function useCaseForm(ws: string) {
    return useQuery({ queryKey: key(ws), queryFn: ({ signal }) => api.get<CaseFormInfo>(path(ws), signal) });
}

export function useCaseFormActions(ws: string) {
    const qc = useQueryClient();
    const save = useMutation({
        mutationFn: (values: CaseFormValues) => api.patch<CaseFormInfo>(path(ws), values),
        onSuccess: (info) => qc.setQueryData(key(ws), info),
    });
    const preview = useMutation({ mutationFn: (values: CaseFormValues) => api.post<CaseFormPreviewUrls>(`${path(ws)}/preview`, values) });
    /** Manda «Novedad de tu caso» a que Meta la apruebe y la deja elegida. */
    const ask = useMutation({
        mutationFn: () => api.post<{ news: CaseNews }>(`${path(ws)}/template`, {}),
        onSuccess: ({ news }) => {
            qc.setQueryData<CaseFormInfo>(key(ws), (info) => (info ? { ...info, news } : info));
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates'] });
        },
    });
    return { save, preview, ask };
}
