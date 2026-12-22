import type { ChannelAccount, WaButtonType, WaTemplate, WaTemplateComponent, WaTemplateForm } from './api';

/* Reglas del editor de plantillas de WhatsApp: las mismas que valida el hub (WaTemplateBuilder). */

/** Palabras que delatan marketing en una plantilla de utilidad (cumplimiento.md §5.1). Igual que en el hub. */
export const MARKETING_WORDS = ['descuento', 'oferta', 'promo', 'promoción', 'cupón', 'cupon', 'gratis', 'rebaja', 'aprovecha', 'compra ya', 'compra ahora', 'black friday', 'liquidación', '%', 'últimas unidades', '2x1', 'novedades', 'lanzamiento'];

/**
 * Los números con plantillas de WhatsApp: los oficiales (Meta Cloud) y el de demostración de la demo de validación
 * (`provider = demo`, `igr:seed-demo --validacion`), que trae las plantillas de la biblioteca ya aprobadas (E22).
 */
export function templateNumbers(accounts: ChannelAccount[]): ChannelAccount[] {
    return accounts.filter((a) => (a.provider === 'meta_cloud' || a.provider === 'demo') && a.status !== 'disconnected');
}

/** El número de demostración no habla con Meta: no se sincroniza ni se crean, editan o borran plantillas. */
export function talksToMeta(account: Pick<ChannelAccount, 'provider'> | undefined): boolean {
    return account?.provider === 'meta_cloud';
}

/** Variables {{n}} del texto, sin repetir y en orden. */
export function variables(text: string): number[] {
    const found = new Set<number>();
    for (const m of text.matchAll(/\{\{\s*(\d+)\s*\}\}/g)) {
        found.add(Number(m[1]));
    }
    return [...found].sort((a, b) => a - b);
}

/** ¿Las variables van seguidas desde {{1}}? */
export function variablesInOrder(text: string): boolean {
    return variables(text).every((n, i) => n === i + 1);
}

export function marketingWords(category: WaTemplate['category'] | undefined, form: Pick<WaTemplateForm, 'header' | 'body' | 'footer'>): string[] {
    if (category === 'MARKETING' || category === undefined) return [];
    const text = `${form.header.format === 'TEXT' ? form.header.text : ''} ${form.body.text} ${form.footer.text}`.toLocaleLowerCase('es');
    return MARKETING_WORDS.filter((w) => text.includes(w));
}

/** Pone los ejemplos en las variables para la vista previa. */
export function fill(text: string, examples: string[]): string {
    return text.replace(/\{\{\s*(\d+)\s*\}\}/g, (_, n: string) => examples[Number(n) - 1] || `{{${n}}}`);
}

/** Nombre válido para Meta: minúsculas, números y guion bajo. */
export function slugName(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 512);
}

export function emptyForm(account: string): WaTemplateForm {
    return {
        account,
        name: '',
        language: 'es',
        category: 'MARKETING',
        header: { format: 'NONE', text: '', example: '' },
        body: { text: '', examples: [] },
        footer: { text: '' },
        buttons: [],
    };
}

/** Largo del texto del botón «Llamar por WhatsApp» (igual que `WaTemplateBuilder::VOICE_CALL_TEXT_MAX`). */
export const VOICE_CALL_TEXT_MAX = 20;
/** Días que sirve el botón de llamar (`ttl_minutes` de Meta de 1 a 30 días); sin elegir, Meta usa 7. */
export const VOICE_CALL_DAYS = [1, 3, 7, 14, 30] as const;
export const VOICE_CALL_DEFAULT_DAYS = 7;

/** Los tipos de botón que se ofrecen: «Llamar por WhatsApp» solo en un número con las llamadas activas (o si ya lo tenía). */
export function buttonTypes(calls: boolean, current?: WaButtonType): WaButtonType[] {
    const base: WaButtonType[] = ['URL', 'QUICK_REPLY', 'PHONE_NUMBER', 'COPY_CODE', 'FLOW'];
    return calls || current === 'VOICE_CALL' ? [...base, 'VOICE_CALL'] : base;
}

/** Lo que puede abrir un botón de plantilla: agendar no, porque los horarios quedarían fijos desde el envío (0.81.0). */
export const TEMPLATE_FORM_KINDS = ['quote', 'qualify'] as const;

/** Un botón nuevo; el de llamar nace con su texto y los 7 días de Meta. */
export function newButton(type: WaButtonType = 'QUICK_REPLY'): WaTemplateForm['buttons'][number] {
    return { type, text: '', url: '', tracked: false, phone: '', example: '', ...(type === 'VOICE_CALL' ? { ttl_days: VOICE_CALL_DEFAULT_DAYS } : {}) };
}

/**
 * ¿La plantilla trae algo de las llamadas (el botón o el permiso)? Solo se envía con las llamadas activas en el número. La
 * usan Las de Meta y el editor de WhatsApp en una sola pantalla (`wa_compose`).
 */
export function usesCalling(form: { buttons: ReadonlyArray<{ type: string }>; call_permission?: boolean | null }): boolean {
    return Boolean(form.call_permission) || form.buttons.some((b) => b.type === 'VOICE_CALL');
}

/** De los componentes de Meta al formulario (para editar una plantilla existente). */
export function formFromTemplate(t: WaTemplate, linksBase: string): WaTemplateForm {
    const by = (type: string) => t.components.find((c) => c.type.toUpperCase() === type);
    const header = by('HEADER');
    const body = by('BODY');
    const bodyExamples = (body?.example?.['body_text'] as string[][] | undefined)?.[0] ?? [];
    return {
        header: {
            format: header?.format ?? 'NONE',
            text: header?.format === 'TEXT' ? (header.text ?? '') : '',
            example: header?.format === 'TEXT' ? ((header.example?.['header_text'] as string[] | undefined)?.[0] ?? '') : ((header?.example?.['header_handle'] as string[] | undefined)?.[0] ?? ''),
        },
        body: { text: body?.text ?? '', examples: bodyExamples.map(String) },
        footer: { text: by('FOOTER')?.text ?? '' },
        buttons: (by('BUTTONS')?.buttons ?? []).map((b) => {
            const type = b.type.toUpperCase() as WaButtonType;
            return {
                type,
                text: b.text ?? '',
                url: type === 'URL' && !(b.url ?? '').startsWith(`${linksBase}/c/`) ? (b.url ?? '') : '',
                tracked: type === 'URL' && (b.url ?? '').startsWith(`${linksBase}/c/`),
                phone: b.phone_number ?? '',
                example: typeof b.example === 'string' ? b.example : '',
                ...(type === 'VOICE_CALL' && typeof b.ttl_minutes === 'number' ? { ttl_days: Math.round(b.ttl_minutes / 1440) } : {}),
                ...(type === 'FLOW' ? { form: t.form ?? null } : {}),
            };
        }),
        call_permission: by('CALL_PERMISSION_REQUEST') !== undefined,
    };
}

/** El componente de Meta en la lista de una plantilla (para marcarla en Las de Meta). */
export function asksCallPermission(t: Pick<WaTemplate, 'components'>): boolean {
    return t.components.some((c: WaTemplateComponent) => c.type.toUpperCase() === 'CALL_PERMISSION_REQUEST');
}

/** Encabezados de archivo: Meta revisa un ejemplo (el hub lo sube con la carga reanudable al enviarla). */
export const MEDIA_HEADERS: ReadonlyArray<WaTemplateForm['header']['format']> = ['IMAGE', 'VIDEO', 'DOCUMENT'];

/** Errores del formulario antes de enviarlo a Meta (claves de i18n). */
export function formErrors(form: WaTemplateForm, creating: boolean): Record<string, string> {
    const errors: Record<string, string> = {};
    if (creating && !/^[a-z0-9_]+$/.test(form.name ?? '')) errors['name'] = 'channels.wa.errors.name';
    if (form.body.text.trim() === '') errors['body.text'] = 'channels.wa.errors.bodyRequired';
    else if (!variablesInOrder(form.body.text)) errors['body.text'] = 'channels.wa.errors.order';
    const missing = variables(form.body.text).some((n) => (form.body.examples[n - 1] ?? '').trim() === '');
    if (missing) errors['body.examples'] = 'channels.wa.errors.examples';
    if (form.header.format === 'TEXT' && form.header.text.length > 60) errors['header.text'] = 'channels.wa.errors.headerLong';
    if (MEDIA_HEADERS.includes(form.header.format) && !/^https?:\/\//i.test(form.header.example.trim())) errors['header.example'] = 'channels.wa.errors.headerExample';
    if (form.footer.text.length > 60) errors['footer.text'] = 'channels.wa.errors.footerLong';
    if (form.buttons.filter((b) => b.type === 'URL').length > 2) errors['buttons'] = 'channels.wa.errors.tooManyUrls';
    if (form.buttons.filter((b) => b.type === 'VOICE_CALL').length > 1) errors['buttons'] = 'channels.wa.errors.oneVoiceCall';
    if (form.buttons.filter((b) => b.type === 'FLOW').length > 1) errors['buttons'] = 'channels.wa.errors.oneForm';
    if (form.call_permission && form.buttons.length > 0) errors['buttons'] = 'channels.wa.errors.permissionNoButtons';
    if (form.call_permission && form.category === 'AUTHENTICATION') errors['call_permission'] = 'channels.wa.errors.permissionCategory';
    form.buttons.forEach((b, i) => {
        if (b.type !== 'COPY_CODE' && b.text.trim() === '') errors[`buttons.${i}.text`] = 'channels.wa.errors.buttonText';
        else if (b.type === 'VOICE_CALL' && b.text.trim().length > VOICE_CALL_TEXT_MAX) errors[`buttons.${i}.text`] = 'channels.wa.errors.voiceCallLong';
        if (b.type === 'FLOW' && !b.form) errors[`buttons.${i}.form`] = 'channels.wa.errors.formRequired';
        if (b.type === 'URL' && !b.tracked && !/^https?:\/\//.test(b.url)) errors[`buttons.${i}.url`] = 'channels.wa.errors.buttonUrl';
    });
    return errors;
}
