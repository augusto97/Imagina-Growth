/** Un formulario que llenó la persona (0.75.0): el del sitio, el de un anuncio o una página de captura. */
export interface FormAnswer {
    source: 'site' | 'landing' | 'meta' | 'google' | 'linkedin';
    form: string | null;
    at: string;
    answers: { question: string; answer: string }[];
}
