import type { BookingSettings } from './types';

/* Lógica pura de la pestaña «Página de reservas» (0.59.0), con pruebas en `agenda.test.ts`. */

export type EmailMode = 'off' | 'optional' | 'required';

const HEX = /^#[0-9a-fA-F]{6}$/;
const HTTPS = /^https:\/\/\S+\.\S+/;

/** El correo en la página: no se pide, es opcional o es obligatorio (dos banderas en los ajustes). */
export function emailMode(s: Pick<BookingSettings, 'ask_email' | 'require_email'>): EmailMode {
    if (!s.ask_email && !s.require_email) return 'off';
    return s.require_email ? 'required' : 'optional';
}

export function withEmailMode<T extends Pick<BookingSettings, 'ask_email' | 'require_email'>>(s: T, mode: EmailMode): T {
    return { ...s, ask_email: mode !== 'off', require_email: mode === 'required' };
}

const text = (v: string | null | undefined) => (v ?? '').trim() || null;

/**
 * Los ajustes listos para guardar o para la vista previa: textos sin espacios de sobra (vacío = el de fábrica), el color
 * solo si es #RRGGBB, la dirección de después solo si es https y sin las imágenes (esas se suben aparte).
 */
export function pageSettingsPayload(s: BookingSettings): Partial<BookingSettings> {
    const redirect = text(s.redirect_url);
    return {
        enabled: s.enabled,
        page_title: text(s.page_title),
        intro: text(s.intro),
        color: s.color !== null && HEX.test(s.color) ? s.color.toLowerCase() : null,
        show_price: s.show_price,
        show_duration: s.show_duration,
        require_phone: s.require_phone,
        ask_email: s.ask_email,
        require_email: s.require_email,
        ask_notes: s.ask_notes,
        notes_label: text(s.notes_label),
        policy: text(s.policy),
        success_message: text(s.success_message),
        redirect_url: redirect !== null && HTTPS.test(redirect) ? redirect : null,
        consent_channels: [...s.consent_channels].sort(),
        whatsapp_templates: s.whatsapp_templates,
        auto_no_show: s.auto_no_show,
        reminder_hours: s.reminder_hours.filter((h) => Number.isInteger(h) && h >= 1 && h <= 72),
    };
}
