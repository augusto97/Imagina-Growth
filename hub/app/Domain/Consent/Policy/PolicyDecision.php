<?php

declare(strict_types=1);

namespace App\Domain\Consent\Policy;

use Carbon\CarbonImmutable;

/**
 * Allow, Defer(until, reason) o Deny(reason) (hub/CLAUDE.md §8). Un mensaje
 * aplazado nunca se descarta en silencio: quien llamó lo vuelve a intentar en
 * `until` (cumplimiento.md §4.2, regla 1).
 */
final class PolicyDecision
{
    public const ALLOW = 'allow';

    public const DEFER = 'defer';

    public const DENY = 'deny';

    // Motivos (también los usa la revisión de cumplimiento de las campañas).
    public const NO_CONSENT = 'no_consent';

    public const NO_ADDRESS = 'no_address';

    public const SUPPRESSED = 'suppressed';

    public const UNSUBSCRIBED = 'unsubscribed';

    public const EXCLUDED_REGISTRY = 'excluded_registry';

    public const OUTSIDE_HOURS = 'outside_hours';

    public const SUNDAY = 'sunday';

    public const HOLIDAY = 'holiday';

    public const FREQUENCY_DAY = 'frequency_day';

    public const FREQUENCY_WEEK = 'frequency_week';

    public const FREQUENCY_CHANNEL_WEEK = 'frequency_channel_week';

    public const FREQUENCY_PREFERENCE = 'frequency_preference';

    public const CHANNEL_UNAVAILABLE = 'channel_unavailable';

    public const QUALITY_LOW = 'quality_low';

    public const UNOFFICIAL_MARKETING = 'unofficial_marketing';

    /** El contacto es familia o amigos, del equipo o un proveedor (ContactRelationship): sin marketing (lote 0.4.2). */
    public const NOT_CUSTOMER = 'not_customer';

    public const OUTSIDE_24H_WINDOW = 'outside_24h_window';

    /** Messenger e Instagram (Fase 5): Meta no permite marketing por mensaje directo. */
    public const CHANNEL_NO_MARKETING = 'channel_no_marketing';

    /** Messenger e Instagram: pasaron más de 7 días desde el último mensaje del cliente (ni `HUMAN_AGENT` alcanza). */
    public const OUTSIDE_HUMAN_AGENT_WINDOW = 'outside_human_agent_window';

    /** Chat de la web (0.21.0): solo responde la bandeja o el agente a quien escribió en la página; nada más sale por ahí. */
    public const WEB_CHAT_SERVICE_ONLY = 'web_chat_service_only';

    /** Correo que entra (0.96.0): por una dirección que recibe solo se le responde a quien ya escribió. */
    public const EMAIL_CHAT_SERVICE_ONLY = 'email_chat_service_only';

    /** Correo que entra (0.96.0): el negocio recibe correos aquí, pero no conectó con cuál responde. */
    public const EMAIL_NO_SENDER = 'email_no_sender';

    /** «Cerrar este negocio» (0.34.0, A14): un negocio cerrado no envía nada, ni pruebas. */
    public const WORKSPACE_CLOSED = 'workspace_closed';

    /** Meta no entregó un marketing a esta persona hace poco por su tope por usuario (131049, 0.45.0): el próximo espera. */
    public const META_MARKETING_LIMIT = 'meta_marketing_limit';

    /** Tiene una queja en un chat de los últimos 7 días (0.47.0, `frequency.skip_complaints`): no recibe promociones. */
    public const OPEN_COMPLAINT = 'open_complaint';

    /**
     * Tiene un caso abierto por una queja, un reclamo, una devolución o una garantía (0.91.0, `cases.quiet`, `CaseMark`): no recibe promociones hasta
     * que se resuelva. Se niega y no se aplaza: una promoción que esperara saldría semanas después, fuera de contexto.
     */
    public const OPEN_CASE = 'open_case';

    /** Está conversando con el negocio (0.47.0, `frequency.pause_active_chat`): la promoción espera a que pase el chat. */
    public const ACTIVE_CHAT = 'active_chat';

    /**
     * Aviso del navegador (0.57.0) sin una suscripción activa de ese espacio de trabajo, o con el permiso del navegador
     * ya revocado por la persona.
     */
    public const PUSH_NOT_SUBSCRIBED = 'push_not_subscribed';

    // Motivos con los que se cierra un mensaje que ya estaba en la fila (0.75.0, `StopQueuedMessage`).

    /** Recordatorio de carrito o de pago: la persona ya compró mientras el mensaje esperaba. */
    public const ALREADY_BOUGHT = 'already_bought';

    /** El pedido por el que empezó la automatización se canceló, se reembolsó o se borró (0.78.0, `TriggerOrder`). */
    public const ORDER_CLOSED = 'order_closed';

    /** La cotización por la que empezó la automatización ya tuvo respuesta, venció o la retiraron (0.92.0, `TriggerQuote`). */
    public const QUOTE_CLOSED = 'quote_closed';

    /** Ya pasó lo que no pasaba cuando empezó la automatización: le contestaron, confirmó la cita (0.93.0, `WatchedRun`). */
    public const NOT_NEEDED = 'not_needed';

    /** Ya se le recordó hoy ese pago, a mano o con otra automatización (0.93.0): espera a mañana. */
    public const REMINDED_TODAY = 'already_today';

    /** Esperó más de lo que vale (un aviso del navegador, o un día entero en la fila). */
    public const EXPIRED = 'expired';

    /** Su campaña se canceló. */
    public const CANCELLED = 'cancelled';

    /** Su campaña está en pausa: el mensaje espera sin fecha hasta que se reanude. */
    public const CAMPAIGN_PAUSED = 'campaign_paused';

    /** Meta está reconectando el número tras un cambio de celular: el mensaje espera (0.75.0, `SendMessageJob`). */
    public const CHANNEL_RECONNECTING = 'channel_reconnecting';

    /** La plantilla de WhatsApp es de otra cuenta de Meta que la del número que envía (0.77.0, `WhatsAppSender`). */
    public const TEMPLATE_OTHER_NUMBER = 'template_other_number';

    /** El canal no envía por culpa de la cuenta: el mensaje espera (0.77.0, `ChannelHealth`). */
    public const CHANNEL_PROBLEM = 'channel_problem';

    /** Meta pausó, rechazó o revisa la plantilla de WhatsApp: el mensaje espera (0.84.0, `SendHandler`, `HoldMessage`). */
    public const TEMPLATE_PROBLEM = 'template_problem';

    /** Meta restringió la cuenta de WhatsApp: espera lo que esa restricción impide (0.77.0, `WhatsAppRestriction`). */
    public const CHANNEL_RESTRICTED = 'channel_restricted';

    /** Se pasó el «No enviar después de…» de su campaña (0.78.0). */
    public const TOO_LATE = 'too_late';

    /** El equipo bloqueó a esa persona en esa cuenta (0.80.0, `ChatBlock`). */
    public const CONTACT_BLOCKED = 'contact_blocked';

    /** Lo escribió la IA y alguien del equipo se encargó del chat antes de que saliera de la fila (0.84.0, `TeamStepsIn`). */
    public const TEAM_FIRST = 'team_first';

    /** Otro asistente conectado al número tiene ese chat en Meta: ni la IA ni las automatizaciones lo contestan (0.87.0, `OtherAssistant`). */
    public const OTHER_ASSISTANT = 'other_assistant';

    private function __construct(
        public readonly string $decision,
        public readonly ?string $reason = null,
        public readonly ?CarbonImmutable $until = null,
    ) {}

    public static function allow(): self
    {
        return new self(self::ALLOW);
    }

    public static function defer(CarbonImmutable $until, string $reason): self
    {
        return new self(self::DEFER, $reason, $until->utc());
    }

    public static function deny(string $reason): self
    {
        return new self(self::DENY, $reason);
    }

    public function allowed(): bool
    {
        return $this->decision === self::ALLOW;
    }

    public function deferred(): bool
    {
        return $this->decision === self::DEFER;
    }

    public function denied(): bool
    {
        return $this->decision === self::DENY;
    }

    /** Explicación en español para el panel (revisión de cumplimiento, detalle del mensaje). */
    public static function label(string $reason): string
    {
        return match ($reason) {
            self::NO_CONSENT => __('No ha dado su consentimiento para recibir promociones por este canal'),
            self::NO_ADDRESS => __('No tiene el correo o el teléfono para escribirle por este canal'),
            self::SUPPRESSED => __('No se le puede escribir: su mensaje rebotó, se quejó o te bloqueó'),
            self::NOT_CUSTOMER => __('Es familia, amigo, del equipo o proveedor: no recibe marketing'),
            self::UNSUBSCRIBED => __('Se dio de baja'),
            self::EXCLUDED_REGISTRY => __('En el registro de exclusión (RNE o REPEP)'),
            self::OUTSIDE_HOURS => __('Fuera del horario legal'),
            self::SUNDAY => __('Domingo: no se envían mensajes comerciales'),
            self::HOLIDAY => __('Festivo: no se envían mensajes comerciales'),
            self::FREQUENCY_DAY => __('Ya recibió un mensaje comercial hoy'),
            self::FREQUENCY_WEEK => __('Llegó al tope semanal de mensajes comerciales'),
            self::FREQUENCY_CHANNEL_WEEK => __('Esta semana ya se le escribió por otro canal'),
            self::FREQUENCY_PREFERENCE => __('Pidió recibir menos mensajes'),
            self::CHANNEL_UNAVAILABLE => __('El canal no está conectado'),
            self::QUALITY_LOW => __('La calidad del número de WhatsApp bajó: se frenan las campañas de marketing'),
            self::UNOFFICIAL_MARKETING => __('La conexión no oficial de WhatsApp no permite marketing'),
            self::OUTSIDE_24H_WINDOW => __('Fuera de la ventana de 24 horas de WhatsApp'),
            self::OUTSIDE_HUMAN_AGENT_WINDOW => __('Pasaron más de 7 días desde su último mensaje: Meta ya no deja responderle'),
            self::CHANNEL_NO_MARKETING => __('Meta no permite promociones por Messenger ni Instagram'),
            self::WEB_CHAT_SERVICE_ONLY => __('Por el chat de la web solo se responde a quien escribió'),
            self::EMAIL_CHAT_SERVICE_ONLY => __('Por ahí solo se le responde a quien ya escribió'),
            self::EMAIL_NO_SENDER => __('Falta conectar el correo con el que se responde'),
            self::OPEN_COMPLAINT => __('Tiene una queja sin resolver en un chat'),
            self::OPEN_CASE => __('Tiene un reclamo abierto: no recibe promociones hasta que se resuelva'),
            self::ACTIVE_CHAT => __('Está conversando ahora: le sale 12 horas después de su último mensaje'),
            self::META_MARKETING_LIMIT => __('Meta no le entregó una promoción hace poco: espera un día'),
            self::WORKSPACE_CLOSED => __('El negocio está cerrado'),
            self::PUSH_NOT_SUBSCRIBED => __('No tiene los avisos del navegador activos'),
            self::ALREADY_BOUGHT => __('Ya compró'),
            self::ORDER_CLOSED => __('El pedido se canceló o se borró'),
            self::QUOTE_CLOSED => __('La cotización ya tuvo respuesta o venció'),
            self::NOT_NEEDED => __('Ya no hacía falta'),
            self::REMINDED_TODAY => __('Hoy ya se le recordó ese pago: sale mañana'),
            self::EXPIRED => __('Venció antes de poder salir'),
            self::CANCELLED => __('Se canceló la campaña'),
            self::TOO_LATE => __('No alcanzó a salir antes de la hora límite que pusiste'),
            self::CAMPAIGN_PAUSED => __('La campaña está en pausa'),
            self::CHANNEL_RECONNECTING => __('Meta está reconectando tu número: sale solo cuando vuelva'),
            self::TEMPLATE_OTHER_NUMBER => __('La plantilla no está aprobada en el número que envía'),
            self::CHANNEL_PROBLEM => __('El canal tiene un problema: sale solo cuando se arregle'),
            self::TEMPLATE_PROBLEM => __('Meta no deja enviar la plantilla por ahora: sale sola cuando se pueda'),
            self::TEAM_FIRST => __('Alguien del equipo se encargó del chat antes'),
            self::CONTACT_BLOCKED => __('Bloqueaste a esta persona en ese canal'),
            self::OTHER_ASSISTANT => __('Otro asistente está atendiendo ese chat'),
            self::CHANNEL_RESTRICTED => __('Meta restringió la cuenta de WhatsApp: sale solo cuando la levante'),
            default => $reason,
        };
    }
}
