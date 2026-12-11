<?php

declare(strict_types=1);

namespace App\Domain\Capture\Support;

use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * La pregunta «¿Quieres recibir ofertas y novedades por aquí?» de los chats con atribución (un QR, el botón de una
 * página o «Recíbelo por WhatsApp» de un widget) y su respuesta (cumplimiento.md §3.1): la persona inició la
 * conversación y acepta con el botón «Sí, quiero» (o respondiendo «1» en un WhatsApp sin botones), con el texto legal
 * vigente en la pregunta. El mensaje prellenado por sí solo nunca es consentimiento.
 *
 * Los botones llevan `igr_optin:` y una referencia propia de cada origen (`y:123` en un enlace, `y:c123` en un widget);
 * el agente de IA no contesta encima de ellos (`isButton`). Desde la 0.32.0 (K12) el equipo también la hace desde el
 * perfil y la bandeja (`TeamOptIn`, `t{conversación}`).
 */
final class WhatsAppOptIn
{
    public const PREFIX = 'igr_optin:';

    public function __construct(
        private readonly ConsentTexts $texts,
        private readonly RecordConsent $consents,
        private readonly DriverRegistry $drivers,
    ) {}

    public static function isButton(mixed $payload): bool
    {
        return is_string($payload) && str_starts_with($payload, self::PREFIX);
    }

    /** ¿Ya aceptó, o se dio de baja hace poco? En los dos casos no se le vuelve a preguntar. */
    public static function settled(string $contactId): bool
    {
        $consent = ContactConsent::query()->where('contact_id', $contactId)->where('channel', 'whatsapp')->where('purpose', 'marketing')->first();
        if ($consent === null) {
            return false;
        }

        return $consent->status === 'granted' || ($consent->revoked_at !== null && $consent->revoked_at->greaterThan(now()->subDays(90)));
    }

    /** La respuesta al «Sí, quiero» (mensaje de servicio). */
    public static function acceptedText(): string
    {
        return __('¡Listo! Te enviaremos novedades por aquí. Para dejar de recibirlas, responde «baja» cuando quieras.');
    }

    /** La respuesta al «No, gracias» (mensaje de servicio). */
    public static function declinedText(): string
    {
        return __('Entendido. Solo te escribiremos para responder lo que nos preguntes.');
    }

    /**
     * La pregunta con sus dos botones, con `$lead` antes (p. ej. el cupón) en el mismo mensaje. Sin botones (WhatsApp
     * no oficial) las opciones salen numeradas y el texto dice cómo aceptar.
     *
     * @return array{text: string, interactive: array<string, mixed>}
     */
    public function question(Workspace $workspace, ?ChannelAccount $account, string $ref, string $lead = ''): array
    {
        $this->texts->current($workspace); // crea la v1 del texto si el espacio de trabajo no tenía
        $label = (string) $this->texts->latest($workspace, 'whatsapp')?->body;
        $business = BusinessProfile::for($workspace)['name'] ?: $workspace->name;
        $buttons = $account !== null && $this->drivers->capabilitiesOf($account)->buttons;
        $ask = $buttons
            ? __('¿Quieres recibir ofertas y novedades de :business por aquí? Al tocar «Sí, quiero» aceptas: «:text»', ['business' => $business, 'text' => $label])
            : __('¿Quieres recibir ofertas y novedades de :business por aquí? Al responder «1» o «Sí, quiero» aceptas: «:text»', ['business' => $business, 'text' => $label]);
        $interactive = WhatsAppInteractive::buttons(trim($lead."\n\n".$ask), [
            ['id' => self::PREFIX.'y:'.$ref, 'title' => __('Sí, quiero')],
            ['id' => self::PREFIX.'n:'.$ref, 'title' => __('No, gracias')],
        ]);

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
    }

    /**
     * Registra el «Sí, quiero» con su prueba: el mensaje, el botón (o la respuesta escrita), el texto legal y su versión,
     * y de dónde vino la pregunta (`$evidence`).
     *
     * @param  array<string, mixed>  $evidence
     */
    public function grant(Workspace $workspace, string $contactId, Message $message, string $payload, array $evidence): CarbonImmutable
    {
        $legal = $this->texts->latest($workspace, 'whatsapp');
        $at = CarbonImmutable::instance($message->created_at ?? now());
        // Con botones, el toque; sin botones, la respuesta escrita («1», «Sí, quiero»), que queda como tal en la evidencia.
        $written = (bool) (((array) $message->payload)['option_reply'] ?? false);
        $this->consents->handle($workspace, $contactId, 'whatsapp', 'marketing', 'granted', $written ? 'whatsapp_reply' : 'whatsapp_button', $legal?->version, $at, array_filter([
            'message_id' => $message->publicId(),
            'button_payload' => mb_substr($payload, 0, 64),
            'reply' => $written ? 'numbered_option' : null,
            ...$evidence,
            'legal_text' => $legal?->body,
        ], fn ($v) => $v !== null), authoritative: true);

        return $at;
    }
}
