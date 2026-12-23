<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Data;

use App\Domain\Messaging\Models\Conversation;

/** Cómo se pide una cita a `ScheduleAppointment` (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.2). */
final readonly class BookingRequest
{
    /**
     * @param  'chat'|'link'|'team'|'typed'  $identity  de dónde sabemos quién es (`BookingRules`)
     * @param  'page'|'agent'|'manual'|'inbox'|'api'  $channel  por dónde se agenda (`appointments.channel`); `inbox`: una acción que inició un asesor en el chat; `api`: otro sistema (0.80.0)
     * @param  string|null  $staffId  quien atiende (ULID); null: cualquiera que esté libre
     * @param  list<array{id: string, label: string, value: string}>  $answers  respuestas a las preguntas del servicio
     * @param  array<string, mixed>  $source  canal o página de origen, para el lead
     * @param  Conversation|null  $conversation  el chat donde se agenda; null: no fue en un chat
     * @param  string|null  $userId  quién del equipo agenda (ULID); null: la persona o el agente
     * @param  bool  $confirmedInChat  la confirmación ya sale por el chat: solo se manda el correo
     * @param  bool  $teamSlots  los horarios del equipo: sin anticipación mínima ni tope del día (el panel, 0.78.0). No se deduce de `identity`: en una acción del chat responde el equipo por quién es, pero la hora la elige el cliente
     * @param  bool  $otherTime  con `teamSlots`, cualquier hora que no choque, aunque esté fuera del horario de atención (0.78.0)
     * @param  bool  $skipRule  «Agendar de todas formas»: salta la restricción, el máximo por persona y el vencimiento de su paquete (0.83.0). Quien llama ya revisó `manageServices`
     * @param  bool  $waive  «Agendar sin cobrar». Quien llama ya revisó `manageServices`. Tampoco gasta una sesión de su paquete (0.83.0)
     * @param  string|null  $waiveReason  por qué no se cobra (obligatorio con `waive`)
     * @param  bool  $usePackage  false: no gastar una sesión de su paquete (0.83.0); se agenda y se cobra como si no lo tuviera
     * @param  string|null  $submission  el sello del formulario de la página: enviarlo dos veces es la misma cita (0.84.0, `SameBooking`)
     */
    public function __construct(
        public string $identity,
        public string $channel,
        public ?string $staffId = null,
        public ?string $notes = null,
        public array $answers = [],
        public array $source = [],
        public ?string $siteId = null,
        public ?Conversation $conversation = null,
        public ?string $userId = null,
        public bool $confirmedInChat = false,
        public bool $teamSlots = false,
        public bool $otherTime = false,
        public bool $skipRule = false,
        public bool $waive = false,
        public ?string $waiveReason = null,
        public bool $usePackage = true,
        public ?string $submission = null,
    ) {}

    /**
     * Dónde se está agendando, para `BookingRules::decide`.
     *
     * @return 'page'|'link'|'chat'|'panel'
     */
    public function place(): string
    {
        return match (true) {
            $this->identity === 'link' => 'link',
            $this->channel === 'page' => 'page',
            in_array($this->channel, ['agent', 'inbox'], true) => 'chat',
            default => 'panel',
        };
    }
}
