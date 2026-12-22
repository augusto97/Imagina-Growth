<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Agency\Models\CustomDomain;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\Rule;

/**
 * Ajustes de la agenda en `workspaces.settings.bookings` (M18).
 */
final class BookingSettings
{
    /** El recordatorio más anticipado que se puede elegir: hasta dónde miran los recordatorios y «Confirmo». */
    public const MAX_REMINDER_HOURS = 72;

    /** El evento dice con quién es la cita y quién atiende, e invita a los dos. */
    public const EVENT_INVITE = 'invite';

    /** Lo mismo, sin invitar a nadie. */
    public const EVENT_DETAILS = 'details';

    /** Solo el servicio: nada del cliente. */
    public const EVENT_SERVICE = 'service';

    public const CALENDAR_EVENTS = [self::EVENT_INVITE, self::EVENT_DETAILS, self::EVENT_SERVICE];

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'enabled' => true,
            'page_title' => null,              // por defecto, «Agenda tu cita con {negocio}»
            'intro' => null,
            'color' => null,                   // #RRGGBB de la página de reservas; sin él, el de la marca
            // 0.59.0: la página como Calendly. Imágenes subidas (BookingImages); sin logo, el de Tu negocio.
            'logo' => null,
            'cover' => null,
            'show_price' => true,
            'show_duration' => true,
            'require_phone' => false,          // sin él: WhatsApp o correo, alguno de los dos
            'ask_notes' => true,
            'notes_label' => null,             // por defecto, «¿Algo que debamos saber?»
            'policy' => null,                  // política de cancelación o lo que deba saber antes de agendar
            'success_message' => null,         // por defecto, «¡Listo! Tu cita quedó agendada.»
            'redirect_url' => null,            // https: a dónde va después de agendar (con «Continuar»)
            'ask_email' => true,
            'require_email' => false,
            'consent_channels' => ['email', 'whatsapp'],
            'whatsapp_templates' => [],        // {confirmation|reminder|rescheduled|cancelled: tpl_…} plantillas de utilidad aprobadas
            'auto_no_show' => true,            // sin marcar como cumplida 30 min después del final → no asistió
            'reminder_hours' => [24, 2],
            'calendar_event' => self::EVENT_INVITE, // qué lleva el evento de la cita en Google Calendar u Outlook (0.80.0, `EventContent`)
        ];
    }

    /** @return array<string, mixed> */
    public static function for(Workspace $workspace): array
    {
        $saved = (array) (($workspace->settings ?? [])['bookings'] ?? []);

        return array_replace(self::defaults(), array_intersect_key($saved, self::defaults()));
    }

    /**
     * Reglas de los ajustes que se pueden cambiar desde el panel (los guarda `PUT bookings/settings` y los prueba la vista
     * previa `POST bookings/page-preview`). Las imágenes (`logo`, `cover`) se suben aparte.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'], 'page_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'intro' => ['sometimes', 'nullable', 'string', 'max:600'], 'ask_email' => ['sometimes', 'boolean'], 'require_email' => ['sometimes', 'boolean'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'show_price' => ['sometimes', 'boolean'], 'show_duration' => ['sometimes', 'boolean'], 'require_phone' => ['sometimes', 'boolean'],
            'ask_notes' => ['sometimes', 'boolean'], 'notes_label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'policy' => ['sometimes', 'nullable', 'string', 'max:1000'], 'success_message' => ['sometimes', 'nullable', 'string', 'max:300'],
            'redirect_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https'],
            'consent_channels' => ['sometimes', 'array'], 'consent_channels.*' => ['in:email,whatsapp,sms'],
            'whatsapp_templates' => ['sometimes', 'array'], 'whatsapp_templates.*' => ['nullable', 'string', 'max:40'],
            'calendar_event' => ['sometimes', Rule::in(self::CALENDAR_EVENTS)],
            'auto_no_show' => ['sometimes', 'boolean'], 'reminder_hours' => ['sometimes', 'array', 'max:3'], 'reminder_hours.*' => ['integer', 'min:1', 'max:'.self::MAX_REMINDER_HOURS],
        ];
    }

    /** Cuánto dice el evento de la cita en el calendario de quien atiende: `invite`, `details` o `service`. */
    public static function calendarEvent(Workspace $workspace): string
    {
        $value = self::for($workspace)['calendar_event'];

        return in_array($value, self::CALENDAR_EVENTS, true) ? $value : self::EVENT_INVITE;
    }

    /**
     * A cuántas horas de la cita sale cada recordatorio, de la más cercana a la más lejana y sin repetir.
     *
     * @return list<int>
     */
    public static function reminderHours(Workspace $workspace): array
    {
        $hours = array_filter(array_map('intval', (array) self::for($workspace)['reminder_hours']), fn (int $h) => $h >= 1 && $h <= self::MAX_REMINDER_HOURS);
        sort($hours);

        return array_values(array_unique($hours));
    }

    /** @param array<string, mixed> $values */
    public static function save(Workspace $workspace, array $values): void
    {
        $settings = (array) ($workspace->settings ?? []);
        $settings['bookings'] = array_replace(self::for($workspace), array_intersect_key($values, self::defaults()));
        $workspace->forceFill(['settings' => $settings])->save();
    }

    /** El sitio con el que se registran los contactos de la agenda (el primero conectado). */
    public static function site(Workspace $workspace): ?Site
    {
        return Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])
            ->orderBy('created_at')->first();
    }

    /** Clave pública con la que se arman los enlaces públicos (sitio, o el espacio de trabajo si no hay sitio). */
    public static function publicKey(Workspace $workspace): string
    {
        return (string) (self::site($workspace)?->getAttribute('public_key') ?? $workspace->publicId());
    }

    public static function pageUrl(Workspace $workspace, ?string $slug = null): string
    {
        return self::origin($workspace).'/p/'.self::publicKey($workspace).'/reservar'.($slug !== null ? '/'.$slug : '');
    }

    public static function manageUrl(Workspace $workspace, string $token): string
    {
        return self::origin($workspace).'/p/'.self::publicKey($workspace).'/cita/'.$token;
    }

    /**
     * Dónde viven las páginas públicas de la agenda: el dominio propio verificado para
     * reservas (M22, `custom_domains.purpose = booking`; el del espacio de trabajo antes
     * que el de toda la cuenta) o, si no hay, el del hub. Caddy emite su certificado
     * porque está verificado (CaddyAskController) y lleva `/p/*` al mismo hub.
     */
    public static function origin(Workspace $workspace): string
    {
        $host = CustomDomain::query()->where('purpose', 'booking')->where('status', 'verified')
            ->where('account_id', (string) $workspace->account_id)
            ->where(fn ($q) => $q->where('workspace_id', $workspace->id)->orWhereNull('workspace_id'))
            ->orderByRaw('workspace_id IS NULL')->orderBy('verified_at')->value('host');

        return is_string($host) && $host !== '' ? 'https://'.$host : rtrim((string) config('app.url'), '/');
    }
}
