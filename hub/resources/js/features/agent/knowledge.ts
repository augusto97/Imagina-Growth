/*
 * «Lo que sabe» el agente (0.5.0, modulos.md M11, inteligencia.md §6.8): tipos y lógica pura de la ficha del negocio,
 * la biblioteca y las preguntas sin responder. La cuenta de palabras es la misma del hub (`KnowledgeText::wordCount`).
 */

import type { HelpBrief, HelpChange } from '@/features/help-page/types';

export const PROFILE_KEYS = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'faq', 'other'] as const;
export type ProfileKey = (typeof PROFILE_KEYS)[number];
export type ProfileSections = Record<ProfileKey, string>;

export interface KnowledgeProfile {
    scope: string | null;
    sections: ProfileSections;
    words: number;
    max_words: number;
}

/** La ficha como se edita y se guarda en el borrador, parte por parte (`draftForm.ts`). */
export interface ProfileForm {
    scope: string | null;
    profile: ProfileSections;
}

export const PROFILE_PARTS = ['profile'] as const;

export const profileForm = (p: KnowledgeProfile): ProfileForm => ({ scope: p.scope, profile: p.sections });

/** Vacío es «sin este dato». */
export const profilePayload = (f: ProfileForm): ProfileForm => ({ scope: f.scope?.trim() || null, profile: f.profile });

export type SourceKind = 'faq' | 'text' | 'file' | 'web';
export type SourceStatus = 'processing' | 'ready' | 'failed';

export interface KnowledgeSource {
    id: string;
    kind: SourceKind;
    title: string;
    status: SourceStatus;
    error: string | null;
    error_message: string | null;
    url: string | null;
    file_name: string | null;
    bytes: number;
    question: string | null;
    body: string | null;
    chunks: number;
    words: number;
    synced_at: string | null;
    updated_at: string | null;
    can_resync: boolean;
    /** Una foto (0.87.0): no se lee sola; `body` es «Qué trae», lo que el agente sabe de ella. */
    photo?: boolean;
    /** Archivos que manda el agente (0.87.0): si se puede marcar, si lo está, cuándo, con qué nombre le llega y cómo lo ve el cliente. */
    can_send?: boolean;
    sendable?: boolean;
    send_when?: string | null;
    send_name?: string | null;
    sent_as?: string | null;
    sent_url?: string | null;
    /** Trae un texto que intenta darle órdenes al agente y nadie lo ha revisado (0.87.0): ese pedazo no se usa. */
    hidden_order?: boolean;
    /** Si está en la página de ayuda (0.91.0); null: no se puede mostrar ahí (un archivo o una página web). */
    help?: HelpBrief | null;
}

export interface KnowledgeResponse {
    profile: KnowledgeProfile;
    sources: KnowledgeSource[];
    usage: { sources: number; words: number; max_sources: number; max_words: number };
    gaps_open: number;
    limits: { file_mb: number; file_types: string[]; web_import_pages: number; profile_words: number; sendable?: number };
    site_url: string | null;
    can_manage: boolean;
    /** Búsqueda por significado (0.7.0): `off`, `ready`, `preparing` (calculando vectores) o `unavailable`. */
    semantic?: { state: 'off' | 'ready' | 'preparing' | 'unavailable'; ready: number; total: number };
    /** La IP con la que un firewall no dejó leer una página, si hay alguna así. */
    seen_from?: string | null;
    /** Las políticas de la ficha que alguien eligió mostrar en la página de ayuda (0.91.0); sin ninguna, una lista vacía. */
    help_profile?: Partial<Record<ProfileKey, HelpBrief>> | [];
}

/** Cómo está una parte de la ficha en la página de ayuda. */
export const policyHelp = (data: Pick<KnowledgeResponse, 'help_profile'>, key: ProfileKey): HelpBrief | undefined => (data.help_profile as Partial<Record<ProfileKey, HelpBrief>> | undefined)?.[key];

/**
 * Lo que se dice de la búsqueda por significado (0.7.0): solo mientras se prepara o si está caída. Que funcione no es noticia, y que la
 * plataforma no la tenga (`off`) se cuenta en el «?» de la biblioteca (0.84.0).
 */
export function semanticLine(semantic: KnowledgeResponse['semantic']): { key: string; ready: number; total: number } | null {
    if (!semantic || semantic.total === 0 || (semantic.state !== 'preparing' && semantic.state !== 'unavailable')) return null;
    return { key: `agent.knowledge.semantic.${semantic.state}`, ready: semantic.ready, total: semantic.total };
}

export interface KnowledgeGap {
    id: string;
    question: string;
    times: number;
    last_asked_at: string;
    status: 'open' | 'answered' | 'dismissed';
    source_id: string | null;
}

export interface WebPage {
    url: string;
    title: string;
    imported: boolean;
}

/** Por qué no se encontraron las páginas de una web y qué pasó en cada dirección que se probó. */
export interface WebSearchProblem {
    reason: string;
    message: string;
    tried: { url: string; result: string }[];
    /** Qué firewall no nos dejó entrar, si se sabe. */
    firewall: string | null;
    /** La IP con la que nos vio llegar, para permitirla ahí. */
    seen_from: string | null;
    /** El dominio que nombra su mapa, si es otro. */
    other: string | null;
}

export interface WebPagesResponse {
    site_url: string | null;
    /** Las webs conectadas, para elegir en cuál buscar. */
    sites: { url: string; name: string | null }[];
    pages: WebPage[];
    /** Hay más páginas que las que se muestran. */
    more: boolean;
    problem: WebSearchProblem | null;
}

export interface SourceDetail {
    source: KnowledgeSource;
    chunks: { position: number; heading: string | null; text: string; tokens: number }[];
}

/** Lo que se manda al crear o cambiar una fuente (el archivo va aparte, en multipart). */
export interface SourceInput {
    kind: SourceKind;
    title?: string;
    question?: string;
    body?: string;
    url?: string;
    file?: File | null;
    /** Si el agente lo puede mandar, cuándo y con qué nombre (0.87.0). */
    sendable?: boolean;
    send_when?: string;
    send_name?: string;
    /** Lo que deja de usarse porque esto lo reemplaza (0.14.0). */
    replaces?: string[];
    /** Si se muestra en la página de ayuda (0.91.0); sin ella, queda como está. */
    help?: HelpChange;
}

/** Palabras como las cuenta el hub: letras o números seguidos. */
export function countWords(text: string): number {
    return text.match(/[\p{L}\p{N}]+(?:[.,]\p{N}+)*/gu)?.length ?? 0;
}

export function profileWords(sections: ProfileSections): number {
    return countWords(PROFILE_KEYS.map((k) => sections[k]).join('\n'));
}

/** El medidor de la ficha: porcentaje (tope 100) y si va bien, cerca del tope o pasado. */
export function profileMeter(words: number, max: number): { pct: number; tone: 'ok' | 'warning' | 'over' } {
    const pct = max > 0 ? Math.min(100, Math.round((words / max) * 100)) : 0;
    return { pct, tone: words > max ? 'over' : words >= max * 0.85 ? 'warning' : 'ok' };
}

export function emptyProfile(): ProfileSections {
    return Object.fromEntries(PROFILE_KEYS.map((k) => [k, ''])) as ProfileSections;
}

/** ¿Hay algo leyéndose? Entonces la lista se vuelve a pedir cada pocos segundos. */
export function hasProcessing(sources: readonly KnowledgeSource[]): boolean {
    return sources.some((s) => s.status === 'processing');
}

/** Por qué un archivo no se puede subir, antes de mandarlo: tipo o tamaño (null si está bien). */
export function fileProblem(file: { name: string; size: number }, maxMb: number, types: readonly string[]): 'type' | 'size' | null {
    const ext = file.name.includes('.') ? (file.name.split('.').pop() ?? '').toLowerCase() : '';
    if (!types.includes(ext)) return 'type';
    if (file.size > maxMb * 1024 * 1024) return 'size';
    return null;
}

/** Tamaño corto para la lista («340 KB», «1,2 MB»). */
export function formatBytes(bytes: number, locale = 'es-CO'): string {
    if (bytes < 1024 * 1024) return `${new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(Math.max(1, Math.round(bytes / 1024)))} KB`;
    return `${new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(bytes / 1024 / 1024)} MB`;
}

/** Las fuentes de la respuesta, sin repetir (en la prueba se muestran debajo de cada respuesta). */
export function sourceTitles(sources: readonly { id: string; title: string }[] | undefined): string[] {
    const seen = new Set<string>();
    const out: string[] = [];
    for (const s of sources ?? []) {
        if (!seen.has(s.id)) {
            seen.add(s.id);
            out.push(s.title);
        }
    }
    return out;
}

/** El dominio de una dirección, como lo lee una persona (también sin `https://`). */
export function bareHost(address: string): string {
    return address
        .trim()
        .replace(/^[a-z][a-z0-9+.-]*:\/\//i, '')
        .replace(/[/?#].*$/, '')
        .replace(/^www\./i, '')
        .toLowerCase();
}

/** Las páginas que coinciden con lo escrito, por título o dirección y sin importar las tildes. */
export function findPages(pages: readonly WebPage[], query: string): WebPage[] {
    const words = plain(query).split(/\s+/).filter(Boolean);
    return pages.filter((p) => {
        const text = plain(`${p.title} ${p.url}`);
        return words.every((w) => text.includes(w));
    });
}

function plain(text: string): string {
    return text
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase();
}

/** Elegir páginas para importar: las ya importadas no cuentan y no se pasa del tope por vez. */
export function togglePage(selected: readonly string[], url: string, max: number): string[] {
    if (selected.includes(url)) return selected.filter((u) => u !== url);
    return selected.length >= max ? [...selected] : [...selected, url];
}
