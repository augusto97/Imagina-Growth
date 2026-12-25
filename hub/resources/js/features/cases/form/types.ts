/** Los ajustes del formulario público (`CaseForm` del hub). Sin título, el nombre que se usa en su país. */
export interface CaseFormValues {
    on: boolean;
    title: string | null;
    intro: string | null;
    /** Que salga en Google. */
    index: boolean;
    /** El enlace al final del chat de la web. */
    chat: boolean;
}

/** En qué va el WhatsApp con el que se avisa (`CaseNews::whatsApp` del hub). */
export type CaseWhatsAppStatus = 'none' | 'unofficial' | 'missing' | 'pending' | 'approved' | 'rejected' | 'paused' | 'disabled' | 'other_number';

/** Por dónde le llegan al cliente las novedades de su caso y qué falta. */
export interface CaseNews {
    whatsapp: { status: CaseWhatsAppStatus; number: string | null; template: { id: string; name: string } | null; reason: string | null; advice: string | null };
    email: { status: 'own' | 'platform' | 'none'; from: string | null };
}

/** Respuesta de `GET` y `PATCH cases/form`. */
export interface CaseFormInfo {
    settings: CaseFormValues;
    default_title: string;
    limits: { title: number; intro: number };
    kinds: { value: string; label: string; help: string }[];
    url: string;
    lost_url: string;
    qr: string;
    /** La autoridad que protege a los consumidores en ese país, si la página la enlaza. */
    authority: { name: string; url: string } | null;
    chat: { live: boolean; plugin: string; old_sites: string[] };
    /** La web donde se puede poner con un bloque o un código; null sin una conectada. Con `plugin_site` falso (0.95.0), con un enlace en su menú. */
    site: { url: string; plugin: string | null; plugin_site?: boolean; ready: boolean; needs: string } | null;
    news: CaseNews;
}

/** Respuesta de `POST cases/form/preview`: la página y un caso de ejemplo, por media hora. */
export interface CaseFormPreviewUrls {
    url: string;
    sample_url: string;
}
