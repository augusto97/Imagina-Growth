<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Support;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Library\TemplateLibrary;
use Throwable;

/**
 * Por qué canal sale la campaña sugerida del calendario comercial (0.28.0, revisión de módulos M7). Es **la** regla:
 * la usan el calendario (`CalendarController`), «la campaña lista» (`CreateCalendarCampaign`) y el aviso en
 * Recomendaciones (`CommercialMomentDetector`).
 *
 * - **WhatsApp** si hay un número activo que manda marketing y puede tener sus textos: el oficial (Meta Cloud) con la
 *   conexión con Meta completa, o uno sin plantillas de Meta que sí manda marketing (la demostración). La plantilla es
 *   la que nombra la fecha (`wa_date_*`, 0.85.0) si Meta ya la aprobó para ese negocio o su WhatsApp no pasa por Meta
 *   (`CalendarWhatsApp`); si no, la de la galería del mismo objetivo (`gal_promotion` → `wa_gal_promotion`).
 * - **Correo** si no, y solo si hay una cuenta de correo activa.
 * - **Ninguno** si tampoco: el calendario lo dice con la acción para conectar uno y no crea la campaña.
 *
 * Un WhatsApp no oficial (Imagina Whats, Zender) no cuenta: no manda campañas (cumplimiento.md §5.2, `SendPolicy`
 * niega el marketing con `unofficial_marketing`); el aviso `unofficial` explica por qué.
 */
final class CalendarChannel
{
    /**
     * Motivo del aviso cuando no sale por WhatsApp: `official_incomplete` (el número oficial no tiene completa la conexión
     * con Meta), `unofficial` (solo hay un WhatsApp no oficial) o `no_whatsapp` (no hay WhatsApp).
     */
    public const NOTICES = ['official_incomplete', 'unofficial', 'no_whatsapp'];

    /**
     * El canal del espacio de trabajo actual (consulta dentro de su contexto) y, por WhatsApp, en qué van los propios de cada
     * fecha (`whatsapp`, solo para el hub: no va en la respuesta de la API).
     *
     * @return array{channel: 'whatsapp'|'email'|null, notice: string|null, whatsapp: CalendarWhatsApp|null}
     */
    public static function for(string $workspaceId): array
    {
        $accounts = ChannelAccount::query()->sends()->where('workspace_id', $workspaceId)->whereIn('status', ChannelAccount::CONNECTED)
            ->whereIn('channel', ['whatsapp', 'email'])->orderByDesc('is_default')->orderBy('created_at')->get();
        $whatsapp = $accounts->where('channel', 'whatsapp');
        $marketing = $whatsapp->filter(fn (ChannelAccount $a): bool => self::sendsMarketing($a));
        $official = $marketing->where('provider', 'meta_cloud');
        $account = $official->first(fn (ChannelAccount $a): bool => $a->credential('waba_id') !== null && $a->credential('access_token') !== null);
        if ($account !== null || $marketing->count() > $official->count()) {
            // Con el oficial a medias y otro que no usa plantillas de Meta, la fecha sale con la de siempre: no hay por dónde aprobarla.
            $dates = $account === null && $official->isNotEmpty() ? null : new CalendarWhatsApp($workspaceId, $official->toBase()->values(), $account);

            return ['channel' => 'whatsapp', 'notice' => null, 'whatsapp' => $dates];
        }
        $email = $accounts->where('channel', 'email')->contains(fn (ChannelAccount $a): bool => self::sendsMarketing($a));

        return [
            'channel' => $email ? 'email' : null,
            'notice' => match (true) {
                $marketing->isNotEmpty() => 'official_incomplete',
                $whatsapp->isNotEmpty() => 'unofficial',
                default => 'no_whatsapp',
            },
            'whatsapp' => null,
        ];
    }

    /**
     * La campaña sugerida de un momento (`CommercialCalendar::upcoming`) por el canal elegido: con WhatsApp, la plantilla
     * que nombra la fecha si ya se puede enviar y, si no, la de la galería del mismo objetivo (si la biblioteca no la tiene,
     * se queda en correo).
     *
     * @param  array{for: string, template: string, channel: string, segment: string|null, copy: array<string, string>, whatsapp?: string|null}  $campaign
     * @param  array{channel: string|null, notice: string|null, whatsapp?: CalendarWhatsApp|null}  $choice
     * @return array{for: string, template: string, channel: string, segment: string|null, copy: array<string, string>, whatsapp?: string|null}
     */
    public static function apply(array $campaign, array $choice): array
    {
        if ($choice['channel'] !== 'whatsapp') {
            return $campaign;
        }
        $own = $campaign['whatsapp'] ?? null;
        $key = $own !== null && ($choice['whatsapp'] ?? null)?->ready($own) === true ? $own : 'wa_'.$campaign['template'];
        if (TemplateLibrary::entry($key) === null) {
            return $campaign;
        }
        $campaign['channel'] = 'whatsapp';
        $campaign['template'] = $key;

        return $campaign;
    }

    /** Lo que dice el hub cuando no hay canal para enviarla (la SPA lo dice con `campaigns.calendarWa.*`). */
    public static function missingMessage(?string $notice): string
    {
        return $notice === 'unofficial'
            ? __('Tu WhatsApp conectado no envía campañas (WhatsApp puede bloquear el número) y no tienes un correo conectado: conecta un número oficial de WhatsApp o un correo en Conexiones.')
            : __('Para enviar esta campaña conecta WhatsApp o un correo en Conexiones.');
    }

    private static function sendsMarketing(ChannelAccount $account): bool
    {
        try {
            return app(DriverRegistry::class)->capabilitiesOf($account)->marketing;
        } catch (Throwable) {
            return false;
        }
    }
}
