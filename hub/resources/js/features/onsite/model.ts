import type {
    ChatContactMode,
    ChatLauncher,
    ChatMode,
    ChatProactive,
    ConsentChannel,
    CouponConfig,
    Gift,
    OnsiteOptions,
    Prize,
    ProductRule,
    Quiz,
    QuizQuestion,
    WidgetContent,
    WidgetDesign,
    WidgetDetail,
    WidgetDraft,
    WidgetField,
    WidgetVariant,
} from './types';

/* Lógica pura del constructor de widgets (probada en onsite.test.ts). */

export const VARIANT_KEYS = ['a', 'b', 'c', 'd'] as const;

export function draftFrom(w: WidgetDetail): WidgetDraft {
    return {
        name: w.name,
        site_id: w.site_id,
        priority: w.priority,
        targeting: structuredClone(w.targeting),
        variants: structuredClone(w.variants),
        consent_config: structuredClone(w.consent_config),
        coupon_config: structuredClone(w.coupon_config),
        quiz: w.quiz ? normalizeQuiz(structuredClone(w.quiz)) : null,
        starts_at: w.starts_at,
        ends_at: w.ends_at,
        ab_auto_winner: w.ab.auto_winner,
    };
}

/** Completa las reglas de productos guardadas con una forma anterior (campos que faltan → vacíos). */
export function productRule(rule: Partial<ProductRule> | undefined): ProductRule {
    return { product_ids: rule?.product_ids ?? [], category_ids: rule?.category_ids ?? [], brands: rule?.brands ?? [], max_price: rule?.max_price ?? null, kind: rule?.kind ?? null };
}

function normalizeQuiz(quiz: Quiz): Quiz {
    return {
        ...quiz,
        outcomes: {
            ...quiz.outcomes,
            rules: quiz.outcomes.rules.map((r) => ({ ...r, products: productRule(r.products) })),
            fallback: { ...quiz.outcomes.fallback, products: productRule(quiz.outcomes.fallback.products) },
        },
    };
}

export function isPrizes(c: CouponConfig): c is { prizes: Prize[] } {
    return 'prizes' in c;
}

export function isGift(c: CouponConfig): c is Gift {
    return !('prizes' in c);
}

/** Reparte el 100 % en partes iguales (el resto va a la primera). */
export function evenWeights(count: number): number[] {
    const each = Math.floor(100 / Math.max(1, count));
    return Array.from({ length: count }, (_, i) => (i === 0 ? 100 - each * (count - 1) : each));
}

/** Nueva variante: copia de la A con los pesos repartidos por igual. */
export function addVariant(variants: WidgetVariant[]): WidgetVariant[] {
    if (variants.length >= VARIANT_KEYS.length || variants.length === 0) return variants;
    const first = variants[0] as WidgetVariant;
    const next = [...variants, { ...structuredClone(first), key: VARIANT_KEYS[variants.length] ?? 'd' }];
    const weights = evenWeights(next.length);
    return next.map((v, i) => ({ ...v, key: VARIANT_KEYS[i] ?? v.key, weight: weights[i] ?? 0 }));
}

export function removeVariant(variants: WidgetVariant[], index: number): WidgetVariant[] {
    if (variants.length <= 1) return variants;
    const rest = variants.filter((_, i) => i !== index);
    const weights = evenWeights(rest.length);
    return rest.map((v, i) => ({ ...v, key: VARIANT_KEYS[i] ?? v.key, weight: weights[i] ?? 0 }));
}

/** Probabilidad de cada premio de la ruleta (0–1). */
export function prizeOdds(prizes: Prize[]): number[] {
    const total = prizes.reduce((sum, p) => sum + Math.max(0, p.weight), 0);
    return prizes.map((p) => (total > 0 ? Math.max(0, p.weight) / total : 0));
}

/** El texto de éxito como lo verá la persona (con un código de ejemplo). */
export function fillPlaceholders(text: string, vars: { codigo?: string; premio?: string }): string {
    return text.replace(/\{\{\s*(codigo|premio)\s*\}\}/g, (_, k: 'codigo' | 'premio') => vars[k] ?? '');
}

export function linesToList(text: string): string[] {
    return text
        .split(/[\n,]/)
        .map((s) => s.trim())
        .filter((s) => s !== '');
}

/** Canales de consentimiento que van con los campos del paso: correo con el correo, WhatsApp y SMS con el teléfono. */
export function consentsForFields(channels: ConsentChannel[], fields: WidgetField[]): ConsentChannel[] {
    const keys = new Set(fields.map((f) => f.key));
    return channels.filter((c) => (c === 'email' ? keys.has('email') : keys.has('phone')));
}

export function consentText(options: OnsiteOptions | undefined, channel: string): { label: string; version: string } | null {
    const text = options?.consent_texts.find((c) => c.channel === channel);
    return text ? { label: text.label, version: text.version } : null;
}

/** La pregunta a la que lleva una opción (o null si el quiz termina). */
export function nextQuestion(quiz: Quiz, current: QuizQuestion, optionKey: string): QuizQuestion | null {
    const option = current.options.find((o) => o.key === optionKey);
    const index = quiz.questions.findIndex((q) => q.id === current.id);
    const next = option?.next;
    if (next === 'end') return null;
    if (next) return quiz.questions.find((q) => q.id === next) ?? null;
    return quiz.questions[index + 1] ?? null;
}

/** Un id libre para una pregunta nueva (q1, q2…). */
export function newQuestionId(quiz: Quiz): string {
    const used = new Set(quiz.questions.map((q) => q.id));
    let n = quiz.questions.length + 1;
    while (used.has(`q${n}`)) n++;
    return `q${n}`;
}

/** Clave legible para una opción a partir de su texto («Piel seca» → piel_seca). */
export function slugKey(label: string, fallback: string): string {
    const slug = label
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 30);
    return slug !== '' ? slug : fallback;
}

/**
 * Quita lo que el hub no acepta antes de guardar (p. ej. el tipo de campo, que pone el hub). El chat de la web no tiene
 * campos; sus preguntas sugeridas van sin vacías ni repetidas (`cleanSuggestions`, lo mismo que hace el hub).
 */
export function payload(draft: WidgetDraft): WidgetDraft {
    return {
        ...draft,
        variants: draft.variants.map((v) => {
            let content = v.content;
            if (Array.isArray(content.fields)) content = { ...content, fields: content.fields.map(({ key, required, label }) => ({ key, required, label })) };
            if (Array.isArray(content.suggestions)) content = { ...content, suggestions: cleanSuggestions(content.suggestions) };
            return content === v.content ? v : { ...v, content };
        }),
    };
}

/** Color de la marca del chat de la web (#rrggbb); uno que no es válido vuelve al índigo de siempre, como en el navegador. */
export const CHAT_COLOR = '#4F46E5';

export function chatColor(design: { color?: string }): string {
    return typeof design.color === 'string' && /^#[0-9a-f]{6}$/i.test(design.color) ? design.color : CHAT_COLOR;
}

/** Texto blanco sobre el color del chat si contrasta 4,5:1 (WCAG AA); si no, casi negro. Igual que `tracker/widgets/chat.ts`. */
export function chatTextColor(hex: string): '#ffffff' | '#111827' {
    const channel = (i: number) => {
        const c = parseInt(hex.slice(i, i + 2), 16) / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    };
    const lum = 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5);
    return 1.05 / (lum + 0.05) >= 4.5 ? '#ffffff' : '#111827';
}

/** La apertura cuando duda con los valores de siempre (30 s en la ficha de producto y el carrito). */
export function chatProactive(content: WidgetContent): ChatProactive {
    const p = content.proactive;
    return { enabled: p?.enabled ?? false, delay: p?.delay ?? 30, page_types: p?.page_types ?? ['product', 'cart'], text: p?.text ?? '' };
}

/** Separación de la burbuja con el borde de la pantalla (px), como `WidgetSchema::WEB_CHAT_OFFSET` del hub. */
export const CHAT_OFFSET = { min: 8, max: 160, default: 20 } as const;
/** Preguntas sugeridas del inicio: hasta 4, de hasta 60 caracteres (`WidgetSchema::WEB_CHAT_SUGGESTIONS`). */
export const CHAT_SUGGESTIONS = { max: 4, length: 60 } as const;
/** Colores para elegir con un toque (el primero es el de siempre). */
export const CHAT_SWATCHES = ['#4f46e5', '#2563eb', '#0d9488', '#16a34a', '#ea580c', '#e11d48', '#9333ea', '#111827'] as const;

/** Lo que pinta el chat de la web, con los valores de fábrica de un widget guardado antes de la 0.26.0 (`WidgetSchema::webChatExtras`). */
export interface ChatSettings {
    color: string;
    /** El texto sobre el color de la marca (blanco o casi negro, AA). */
    fg: '#ffffff' | '#111827';
    /** El segundo tono del degradado del inicio. */
    shade: string;
    position: 'left' | 'right';
    mode: ChatMode;
    launcher: ChatLauncher;
    launcherText: string;
    avatar: string | null;
    offsetBottom: number;
    offsetSide: number;
    suggestions: string[];
    contact: ChatContactMode;
    rating: boolean;
    sound: boolean;
    whatsapp: boolean;
}

/** `defaults`: los textos de fábrica traducidos (el del botón y las preguntas sugeridas), los mismos del hub. */
export function chatSettings(content: WidgetContent, design: WidgetDesign, defaults: { launcherText: string; suggestions: string[] }): ChatSettings {
    const color = chatColor(design);
    const fg = chatTextColor(color);
    return {
        color,
        fg,
        shade: chatShade(color, fg === '#ffffff' ? -0.25 : 0.25),
        position: design.position === 'left' ? 'left' : 'right',
        mode: design.mode === 'dark' || design.mode === 'auto' ? design.mode : 'light',
        launcher: design.launcher === 'label' || design.launcher === 'rounded' ? design.launcher : 'icon',
        launcherText: content.launcher_text ?? defaults.launcherText,
        avatar: chatAvatar(design.avatar_url),
        offsetBottom: chatOffset(design.offset_bottom),
        offsetSide: chatOffset(design.offset_side),
        // Una lista vacía guardada a propósito se respeta; sin la llave, las de fábrica.
        suggestions: Array.isArray(content.suggestions) ? content.suggestions : defaults.suggestions,
        contact: content.contact === 'early' || content.contact === 'off' ? content.contact : 'handoff',
        rating: content.rating ?? true,
        sound: content.sound ?? true,
        whatsapp: content.whatsapp ?? false,
    };
}

/** Separación válida (8 a 160 px); vacía o no numérica, 20. Igual que `off()` en `tracker/widgets/chat.ts`. */
export function chatOffset(value: unknown): number {
    const n = Number(value);
    return Number.isFinite(n) && n !== 0 ? Math.min(CHAT_OFFSET.max, Math.max(CHAT_OFFSET.min, Math.round(n))) : CHAT_OFFSET.default;
}

/** La foto del agente solo si es https (el hub y el navegador no aceptan otra). */
export function chatAvatar(url: string | null | undefined): string | null {
    const v = (url ?? '').trim();
    return /^https:\/\/\S+$/i.test(v) ? v : null;
}

/** El color hacia el negro (a < 0) o hacia el blanco (a > 0), como `shade()` del navegador: el segundo tono del degradado. */
export function chatShade(hex: string, a: number): string {
    const n = parseInt(hex.slice(1), 16);
    return (
        '#' +
        [16, 8, 0]
            .map((s) => {
                const v = (n >> s) & 255;
                return Math.round(a < 0 ? v * (1 + a) : v + (255 - v) * a)
                    .toString(16)
                    .padStart(2, '0');
            })
            .join('')
    );
}

/** La inicial del nombre para el avatar sin foto («Sofía» → «S»). */
export function chatInitial(name: string): string {
    return (name.trim()[0] ?? '?').toUpperCase();
}

/** Las preguntas sugeridas para guardar: sin vacías ni repetidas (sin importar mayúsculas), recortadas y hasta 4. */
export function cleanSuggestions(list: string[]): string[] {
    const out: string[] = [];
    for (const raw of list) {
        const q = raw.trim().slice(0, CHAT_SUGGESTIONS.length);
        if (q !== '' && !out.some((o) => o.toLowerCase() === q.toLowerCase())) out.push(q);
    }
    return out.slice(0, CHAT_SUGGESTIONS.max);
}
