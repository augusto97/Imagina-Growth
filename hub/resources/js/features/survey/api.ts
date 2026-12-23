import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* Encuesta «¿Cómo nos conociste?» (modulos.md M12, adelantada a la Fase 1). */

export interface SurveyOption {
    key: string;
    label: string;
}

export interface SurveyQuestions {
    title: string;
    question: string;
    options: SurveyOption[];
    allow_other: boolean;
    other_label: string;
    thanks: string;
    /** Opciones que ya no están: lo que se respondió con ellas se sigue leyendo con su texto (0.84.0). */
    retired?: SurveyOption[];
}

/** Lo que alguien escribió en «Otro» y cuántas personas dijeron lo mismo (sin correos ni teléfonos). */
export interface OtherAnswer {
    text: string;
    count: number;
    last_at: string | null;
}

export interface HdyhauSurvey {
    id: string;
    status: 'active' | 'paused';
    questions: SurveyQuestions;
    responses: { total: number; by_answer: Record<string, number>; others?: OtherAnswer[] };
}

export interface SurveyUpdate {
    status: 'active' | 'paused';
    title: string;
    question: string;
    options: { key?: string | null; label: string }[];
    allow_other: boolean;
    other_label: string | null;
    thanks: string;
}

/** Clave de la respuesta «Otro» (PublicWidgetsController). */
export const OTHER_KEY = 'otro';

const key = (ws: string) => ['ws', ws, 'survey', 'hdyhau'] as const;

export function useHdyhauSurvey(ws: string, enabled = true) {
    return useQuery({
        queryKey: key(ws),
        queryFn: ({ signal }) => api.get<HdyhauSurvey>(`${wsPath(ws)}/surveys/hdyhau`, signal),
        enabled,
        staleTime: 60_000,
    });
}

export function useUpdateHdyhauSurvey(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: SurveyUpdate) => api.put<HdyhauSurvey>(`${wsPath(ws)}/surveys/hdyhau`, data),
        onSuccess: (survey) => qc.setQueryData(key(ws), survey),
    });
}

/** Una clave sin texto conocido, para leerla: «tienda_fisica» → «Tienda fisica». */
const readable = (key: string) => (key.charAt(0).toLocaleUpperCase() + key.slice(1)).replaceAll('_', ' ');

/** Etiqueta legible de una respuesta guardada (clave de opción u «otro»): nunca la clave interna. */
export function answerLabel(survey: HdyhauSurvey | undefined, answer: string | null | undefined): string | null {
    if (answer === null || answer === undefined || answer === '') {
        return null;
    }
    if (survey === undefined) {
        return readable(answer);
    }
    if (answer === OTHER_KEY) {
        return survey.questions.other_label;
    }
    return [...survey.questions.options, ...(survey.questions.retired ?? [])].find((o) => o.key === answer)?.label ?? readable(answer);
}
